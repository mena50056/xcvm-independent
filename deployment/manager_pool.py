"""Fixed root-only GUI pool provisioning; no customer MAIN or media operations."""
import argparse,json,os,pathlib,pwd,re,ssl,subprocess,sys,time,urllib.request,urllib.error
from setup_full_ui import configuration
from setup_hosted_panel import install

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,req,fp,code,msg,headers,newurl):return None

def verify_ready(origin,panel):
    client=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect(),urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    for attempt in range(10):
        try:
            with client.open(origin+'/'+panel+'/control/api/session',timeout=3) as r:
                raw=r.read(65537)
                if r.status!=200 or len(raw)>65536:raise ValueError('TENANT_READINESS_FAILED')
                data=json.loads(raw)
                if not isinstance(data,dict) or not data.get('ok') or not isinstance(data.get('data'),dict) or data['data'].get('panel')!=panel:raise ValueError('TENANT_READINESS_FAILED')
                return
        except (OSError,urllib.error.URLError,ValueError):
            if attempt==9:raise ValueError('TENANT_READINESS_FAILED') from None
            time.sleep(.3)

def load(path):
    path=pathlib.Path(path);info=path.lstat()
    if os.geteuid()!=0 or path.is_symlink() or info.st_uid!=0 or info.st_mode&0o077:raise ValueError('ROOT_CONFIG_REQUIRED')
    return json.loads(path.read_text())

def apply(config,panel,mode):
    if not re.fullmatch(r'[A-Z][A-Z0-9_]{0,23}',panel):raise ValueError('INVALID_PANEL_ID')
    c=configuration(panel,config['app_root'],config['snapshots'],fpm_binary=config['fpm_binary'])
    state=pathlib.Path(c['state'])
    for p in [state,*[state/n for n in ['sessions','tmp','logs']]]:
        if p.is_symlink() or (p.exists() and not p.is_dir()):raise ValueError('PRESERVE_EXISTING_POOL_STATE')
    try:
        account=pwd.getpwnam(c['user'])
        if account.pw_uid==0 or account.pw_dir!=c['state'] or account.pw_shell not in ['/usr/sbin/nologin','/sbin/nologin']:raise ValueError('PRESERVE_EXISTING_SYSTEM_ACCOUNT')
    except KeyError:pass
    paths={pathlib.Path('/etc/horus-ui/fpm.conf'):c['fpm_master'],pathlib.Path('/etc/systemd/system/horus-ui-fpm.service'):c['service_unit'],pathlib.Path('/etc/horus-ui/fpm/pools')/(panel+'.conf'):c['pool'],pathlib.Path('/etc/nginx/horus-ui-panels')/(panel+'.conf'):c['nginx_location']}
    # Check shared and target files before creating an account or changing a file.
    for p,body in paths.items():
        if p.is_symlink() or (p.exists() and p.read_text()!=body):raise ValueError('PRESERVE_EXISTING_POOL_CONFIGURATION')
    if mode=='prepare':
        install(c,config['app_root'],panel,'/etc/nginx/horus-ui-panels')
    elif mode=='activate':
        if any(not p.is_file() or p.read_text()!=body for p,body in paths.items()):raise ValueError('POOL_CONFIGURATION_REQUIRED')
        subprocess.run([config['fpm_binary'],'-t','--fpm-config','/etc/horus-ui/fpm.conf'],check=True,capture_output=True,timeout=15)
        checked=subprocess.run(['/usr/sbin/nginx','-T'],check=True,capture_output=True,text=True,timeout=15)
        if 'include /etc/nginx/horus-ui-panels/*.conf;' not in checked.stdout:raise ValueError('TENANT_NGINX_INCLUDE_REQUIRED')
        # Graceful GUI reloads only. A client stream never uses either service.
        subprocess.run(['systemctl','reload','horus-ui-fpm'],check=True,capture_output=True,timeout=30)
        subprocess.run(['systemctl','reload','nginx'],check=True,capture_output=True,timeout=30)
        verify_ready(config['origin'],panel)
    else:raise ValueError('INVALID_OPERATION')

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--config',required=True);p.add_argument('--panel',required=True);p.add_argument('--mode',choices=['prepare','activate'],required=True);a=p.parse_args();apply(load(a.config),a.panel,a.mode)
