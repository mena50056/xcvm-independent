"""Verified public-IP TLS and renewal for the graphical UI host only."""
import argparse,datetime,hashlib,ipaddress,os,pathlib,re,shlex,subprocess,uuid
CERTBOT='certbot==5.10.0'

def atomic(path,text,mode=0o600):
    path=pathlib.Path(path);path.parent.mkdir(parents=True,exist_ok=True);temp=path.with_name(path.name+'.'+uuid.uuid4().hex)
    with temp.open('x') as f:os.chmod(temp,mode);f.write(text);f.flush();os.fsync(f.fileno())
    os.replace(temp,path)

class UiIPTLS:
    def __init__(self,root,ip,config='/etc/nginx/sites-available/horus-ui'):
        self.root=pathlib.Path(root);address=ipaddress.IPv4Address(ip)
        if not address.is_global or not self.root.is_absolute() or self.root==pathlib.Path('/') or '..' in self.root.parts or not re.fullmatch(r'/[A-Za-z0-9_./-]+',str(self.root)):raise ValueError('Public IPv4 and a private UI installation root are required')
        self.ip=str(address);self.config=pathlib.Path(config);self.acme=self.root/'acme/ui-ip';self.webroot=self.root/'acme-www';self.client=self.acme/'venv/bin/certbot';self.live=self.acme/'production/config/live/horus-ui-ip'
    def run(self,args):return subprocess.run([str(a) for a in args],check=True,capture_output=True,timeout=900).stdout
    def args(self,staging=False):
        base=self.acme/('staging' if staging else 'production');return ['--config-dir',str(base/'config'),'--work-dir',str(base/'work'),'--logs-dir',str(base/'logs')]
    def issue_args(self,staging=False):
        return [str(self.client),'certonly',*self.args(staging),'--non-interactive','--agree-tos','--register-unsafely-without-email','--required-profile','shortlived','--webroot','--webroot-path',str(self.webroot),'--ip-address',self.ip,'--cert-name','horus-ui-ip']+(['--staging'] if staging else [])
    def deploy(self):
        self.run(['openssl','verify','-CApath','/etc/ssl/certs','-untrusted',self.live/'chain.pem','-purpose','sslserver','-verify_ip',self.ip,self.live/'cert.pem']);self.run(['openssl','x509','-in',self.live/'cert.pem','-noout','-checkend','86400'])
        if self.run(['openssl','x509','-in',self.live/'cert.pem','-pubkey','-noout'])!=self.run(['openssl','pkey','-in',self.live/'privkey.pem','-pubout']):raise ValueError('Certificate/key mismatch')
        chain=(self.live/'fullchain.pem').read_text();key=(self.live/'privkey.pem').read_text();folder=self.root/'tls'/hashlib.sha256(chain.encode()).hexdigest();folder.mkdir(mode=0o700,parents=True,exist_ok=True);atomic(folder/'fullchain.pem',chain,0o644);atomic(folder/'privkey.pem',key)
        old=self.config.read_text();new=old
        for directive,filename,bootstrap in [('ssl_certificate','fullchain.pem','bootstrap.crt'),('ssl_certificate_key','privkey.pem','bootstrap.key')]:
            pattern=r'(?m)^(\s*'+directive+r'\s+)([^;]+);';matches=list(re.finditer(pattern,new))
            if len(matches)!=1:raise ValueError('Unexpected UI TLS configuration')
            previous=matches[0][2]
            if previous!=str(self.root/'tls'/bootstrap) and not re.fullmatch(re.escape(str(self.root/'tls'))+r'/[a-f0-9]{64}/'+filename,previous):raise ValueError('Unrecognized UI certificate path')
            new=re.sub(pattern,lambda m:m[1]+str(folder/filename)+';',new)
        if new!=old:
            atomic(self.acme/('nginx-'+datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%S%fZ')+'.conf'),old)
            atomic(self.config,new,0o644)
            try:self.run(['nginx','-t']);self.run(['systemctl','reload','nginx'])
            except Exception:atomic(self.config,old,0o644);self.run(['nginx','-t']);self.run(['systemctl','reload','nginx']);raise
        print('Verified UI IP certificate activated; graphical web server only.',flush=True)
    def setup(self):
        self.acme.mkdir(mode=0o700,parents=True,exist_ok=True);self.acme.chmod(0o700);self.webroot.mkdir(mode=0o755,parents=True,exist_ok=True);self.webroot.chmod(0o755)
        if not self.client.is_file():self.run(['/usr/bin/python3','-m','venv',self.acme/'venv']);self.run([self.acme/'venv/bin/python','-m','pip','install',CERTBOT])
        if not (self.live/'cert.pem').exists():
            print('Validating UI IP issuance against ACME staging.',flush=True);self.run(self.issue_args(True));print('Issuing the trusted UI IP certificate.',flush=True);self.run(self.issue_args(False))
        self.deploy();hook=shlex.join(['/usr/bin/python3',str(self.root/'app/deployment/ui_ip_tls.py'),'deploy','--root',str(self.root),'--ip',self.ip,'--config',str(self.config)])
        renew=shlex.join([str(self.client),'renew',*self.args(),'--quiet','--deploy-hook',hook])
        unit='[Unit]\nDescription=Renew Horus graphical UI IP certificate\nAfter=network-online.target nginx.service\n[Service]\nType=oneshot\nExecStart='+renew+'\nUMask=0077\nPrivateTmp=true\nNoNewPrivileges=true\nTimeoutStartSec=900\n'
        timer='[Unit]\nDescription=Check Horus graphical UI certificate renewal\n[Timer]\nOnCalendar=*-*-* 00,04,08,12,16,20:00:00 UTC\nRandomizedDelaySec=10m\nPersistent=true\n[Install]\nWantedBy=timers.target\n'
        atomic('/etc/systemd/system/horus-ui-ip-tls.service',unit,0o644);atomic('/etc/systemd/system/horus-ui-ip-tls.timer',timer,0o644);self.run(['systemctl','daemon-reload']);self.run(['systemctl','enable','--now','horus-ui-ip-tls.timer'])

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('action',choices=['setup','deploy']);p.add_argument('--root',default='/opt/horus-ui');p.add_argument('--ip',required=True);p.add_argument('--config',default='/etc/nginx/sites-available/horus-ui');a=p.parse_args()
    if os.geteuid()!=0:raise SystemExit('Root is required for UI certificate deployment')
    getattr(UiIPTLS(a.root,a.ip,a.config),a.action)()
