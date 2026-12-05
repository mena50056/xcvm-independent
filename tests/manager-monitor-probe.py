"""Real TLS/signature/frame checks against a disposable MAIN protocol fixture."""
import contextlib,hashlib,hmac,http.server,json,os,pathlib,pwd,secrets,shutil,socket,ssl,struct,subprocess,sys,tempfile,threading,time,unittest,sqlite3
ROOT=pathlib.Path(__file__).resolve().parents[1]

class Backend(http.server.BaseHTTPRequestHandler):
    protocol_version='HTTP/1.1'
    def log_message(self,*args):pass
    def do_HEAD(self):
        code=self.server.gui_codes.get(self.path.split('/')[1],200);self.send_response(code);self.send_header('Content-Length','0');self.end_headers()
    def do_GET(self):
        key=self.headers.get('X-Horus-Key');grant=self.server.grants.get(key);mode=self.server.modes.get(key,'normal')
        fields=['HORUS-UI-CORE-V1','GET','/horus-connect/v2/runtime',key or '',self.headers.get('X-Horus-Time',''),self.headers.get('X-Horus-Nonce',''),self.headers.get('X-Horus-Client',''),self.headers.get('X-Horus-Session',''),self.headers.get('X-Horus-Origin','')]
        signature=hmac.new((grant or {}).get('secret','').encode(),'\n'.join(fields).encode(),hashlib.sha256).hexdigest()
        if not grant or not hmac.compare_digest(signature,self.headers.get('X-Horus-Signature','')) or mode=='denied':self.send_response(403);self.send_header('Content-Length','0');self.end_headers();return
        self.send_response(101);self.send_header('Upgrade','horus-ui-core-v1');self.send_header('Connection','Upgrade');self.end_headers();self.close_connection=True
        try:
            while True:
                header=self.rfile.read(4)
                if len(header)!=4:return
                length=struct.unpack('>I',header)[0];frame=json.loads(self.rfile.read(length));op=frame['operation'];params=frame['params'];self.server.calls.append((key,op,params))
                if op=='health':
                    if mode=='slow':time.sleep(6)
                    if mode=='oversize':self.connection.sendall(struct.pack('>I',65537));time.sleep(3);return
                    value={'role':'wrong' if mode=='wrong_role' else 'main-data-worker','databases_local':True,'php':'8.3.37','volumes':{'panel':{'total':1000,'free':500}}}
                else:
                    assert op=='service.call' and params.get('args')==[]
                    if params['class']=='XcVm\\Core\\Backup\\BackupService' and params['method']=='newestBackup':value=None if mode=='no_backups' else {'timestamp':int(time.time())-60,'filename':'private-customer.sql','secret':'never-copy-backup-contents'}
                    elif params['class']=='XcVm\\Core\\Backup\\BackupIntegrity' and params['method']=='status':value={} if mode=='no_backups' else {'state':'failed' if mode=='backup_failed' else 'success','time':int(time.time())-30,'file':'private-customer.sql','password':'never-export-this'}
                    else:raise AssertionError('Unexpected non-read-only probe')
                    if mode!='malformed_service':value={'result':value,'out':[]}
                reply={'id':frame['id'],'ok':True,'value':value}
                if mode=='pdo_failure' and op=='health':reply={'id':frame['id'],'ok':False,'error':{'type':'pdo','message':'never-export-this-database-error'}}
                raw=json.dumps(reply).encode();self.connection.sendall(struct.pack('>I',len(raw))+raw)
        except (OSError,ValueError):pass

@unittest.skipUnless(hasattr(os,'geteuid') and os.geteuid()==0,'Run as root in isolated QA/CI')
class Probes(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.cert_temp=tempfile.TemporaryDirectory(prefix='horus-monitor-tls-');certdir=pathlib.Path(cls.cert_temp.name);cls.cert=certdir/'ca.crt';cls.key=certdir/'server.key'
        subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',str(cls.key),'-out',str(cls.cert),'-days','1','-subj','/CN=localhost','-addext','subjectAltName=IP:127.0.0.1'],check=True,capture_output=True)
        cls.server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Backend);cls.server.daemon_threads=True;cls.server.grants={};cls.server.modes={};cls.server.gui_codes={};cls.server.calls=[];context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);context.load_cert_chain(cls.cert,cls.key);cls.server.socket=context.wrap_socket(cls.server.socket,server_side=True);cls.thread=threading.Thread(target=cls.server.serve_forever,daemon=True);cls.thread.start();cls.origin='https://127.0.0.1:'+str(cls.server.server_port)
    @classmethod
    def tearDownClass(cls):cls.server.shutdown();cls.server.server_close();cls.cert_temp.cleanup()
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='horus-monitor-fixture-');self.work=pathlib.Path(self.temp.name);self.app=self.work/'app';self.app.mkdir(mode=0o755)
        for name in ['hosted-ui/manager/Configuration.php','hosted-ui/manager/Common.php','hosted-ui/manager/MonitorStore.php','hosted-ui/manager/MonitorProbe.php','hosted-ui/manager/monitor-probe.php','hosted-ui/manager/monitor-worker.php','hosted-ui/server/RegistryStore.php','hosted-ui/server/PanelPath.php','hosted-ui/full/Transport.php','runtime/ui-shared/Wire.php','runtime/ConnectProtocol.php']:
            p=self.app/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes((ROOT/name).read_bytes());p.chmod(0o644)
        for name in ['registry','worker','web','snapshots','lifecycle']:(self.work/name).mkdir(mode=0o700)
        owner=pwd.getpwnam('nobody');os.chown(self.work/'web',owner.pw_uid,owner.pw_gid)
        self.cfg=dict(app_root=str(self.app),state=str(self.work/'worker'),web_state=str(self.work/'web'),registry=str(self.work/'registry'),snapshots=str(self.work/'snapshots'),lifecycle_state=str(self.work/'lifecycle'),php=str(pathlib.Path(shutil.which('php')).resolve()),fpm_binary=str(pathlib.Path(shutil.which('php')).resolve()),python=str(pathlib.Path(sys.executable).resolve()),origin=self.origin,base_path='/manager',request_key=secrets.token_hex(32),monitor_ui_ca=str(self.cert));self.config=self.work/'worker/config.json';self.config.write_text(json.dumps(self.cfg));self.config.chmod(0o600)
        self.grants={panel:dict(protocol='horus-ui-core-v1',origin=self.origin,base_path='/'+panel,key_id=secrets.token_hex(12),secret=secrets.token_hex(32),main_code_id=1) for panel in ['TEST1','TEST2']};self.server.modes.clear();self.server.gui_codes.clear();self.server.calls.clear();self.server.grants.update({g['key_id']:g for g in self.grants.values()})
        seed=self.work/'seed.json';seed.write_text(json.dumps({'config':self.cfg,'grants':self.grants,'ca':self.cert.read_text()}));seed.chmod(0o600)
        code="require $argv[1].'/hosted-ui/server/RegistryStore.php';require $argv[1].'/hosted-ui/manager/MonitorStore.php';$s=json_decode(file_get_contents($argv[2]),true);$r=new HorusUiRegistry($s['config']['registry']);foreach($s['grants'] as $id=>$grant){$r->create($id,$s['config']['origin']);$r->pairRuntime($id,$s['config']['origin'],$grant,$s['ca']);}$m=new \\Horus\\Manager\\MonitorStore($s['config']['state']);$p=$m->policy();$p['timeout_seconds']=2;$p['concurrency']=2;$m->action(bin2hex(random_bytes(16)),'monitor_policy',$p,'owner');"
        self.php(code,str(seed))
    def tearDown(self):self.temp.cleanup()
    def php(self,code,*args):
        r=subprocess.run([self.cfg['php'],'-r',code,str(self.app),*args],capture_output=True,text=True,timeout=15)
        self.assertEqual(r.returncode,0,r.stderr);return r.stdout
    def probe(self,panel='TEST1'):
        r=subprocess.run([self.cfg['php'],str(self.app/'hosted-ui/manager/monitor-probe.php'),'--config',str(self.config),'--panel',panel,'--peer','127.0.0.1'],capture_output=True,text=True,timeout=12);self.assertEqual(r.returncode,0,r.stderr);return json.loads(r.stdout.strip().splitlines()[-1])
    def test_signed_tls_probe_reads_only_metadata(self):
        result=self.probe();self.assertEqual(result['main']['status'],'online');self.assertEqual(result['gui']['status'],'online');self.assertEqual(result['backup']['state'],'success');self.assertEqual(len(self.server.calls),3)
        for secret in ['private-customer.sql','never-copy-backup-contents','never-export-this']:self.assertNotIn(secret,json.dumps(result))
    def test_native_service_envelopes_distinguish_failures_absence_and_unavailable(self):
        key=self.grants['TEST1']['key_id']
        for mode,expected in [('backup_failed','failed'),('no_backups','none'),('malformed_service','unknown')]:
            with self.subTest(mode=mode):
                self.server.modes[key]=mode;result=self.probe();self.assertEqual(result['main']['status'],'online');self.assertEqual(result['backup']['state'],expected)
                if mode=='backup_failed':self.assertIsInstance(result['backup']['timestamp'],int);self.assertIsInstance(result['backup']['last_run_at'],int)
    def test_backend_failure_is_distinct_from_interface_failure(self):
        self.server.modes[self.grants['TEST1']['key_id']]='wrong_role';r=self.probe();self.assertEqual(r['main']['reason'],'backend');self.assertEqual(r['gui']['status'],'online');self.server.modes.clear();self.server.gui_codes['TEST1']=502;r=self.probe();self.assertEqual(r['main']['status'],'online');self.assertEqual(r['gui']['reason'],'http')
    def test_database_errors_are_classified_without_exporting_messages(self):
        self.server.modes[self.grants['TEST1']['key_id']]='pdo_failure';r=self.probe();self.assertEqual(r['main']['reason'],'backend');self.assertNotIn('never-export-this-database-error',json.dumps(r))
    def test_denied_and_oversized_responses_are_not_healthy(self):
        key=self.grants['TEST1']['key_id'];self.server.modes[key]='denied';self.assertEqual(self.probe()['main']['reason'],'denied');self.server.modes[key]='oversize';start=time.monotonic();self.assertEqual(self.probe()['main']['reason'],'protocol');self.assertLess(time.monotonic()-start,2)
    def test_untrusted_main_certificate_is_rejected(self):
        other=self.work/'other.crt';key=self.work/'other.key';subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',str(key),'-out',str(other),'-days','1','-subj','/CN=other'],check=True,capture_output=True)
        replacement=self.work/'replacement.json';replacement.write_text(json.dumps({'grant':self.grants['TEST1'],'ca':other.read_text(),'config':self.cfg}));replacement.chmod(0o600)
        self.php("require $argv[1].'/hosted-ui/server/RegistryStore.php';$s=json_decode(file_get_contents($argv[2]),true);$r=new HorusUiRegistry($s['config']['registry']);$r->pairRuntime('TEST1',$s['config']['origin'],$s['grant'],$s['ca']);",str(replacement));r=self.probe();self.assertEqual(r['main']['reason'],'tls');self.assertEqual(r['gui']['status'],'online')
    @contextlib.contextmanager
    def chained_main(self,san='IP:127.0.0.1'):
        directory=self.work/'chain';directory.mkdir();trust=directory/'system-certs';trust.mkdir();empty=directory/'empty-certs';empty.mkdir()
        def openssl(*args):subprocess.run(['openssl',*map(str,args)],check=True,capture_output=True)
        root=directory/'root.crt';rootkey=directory/'root.key';issuer=directory/'issuer.crt';issuerkey=directory/'issuer.key';leaf=directory/'leaf.crt';leafkey=directory/'leaf.key'
        openssl('req','-x509','-newkey','rsa:2048','-nodes','-days','2','-subj','/CN=Disposable trusted system root','-addext','basicConstraints=critical,CA:TRUE','-addext','keyUsage=critical,keyCertSign,cRLSign','-keyout',rootkey,'-out',root)
        openssl('req','-new','-newkey','rsa:2048','-nodes','-subj','/CN=Disposable intermediate','-keyout',issuerkey,'-out',directory/'issuer.csr')
        issuer_ext=directory/'issuer.ext';issuer_ext.write_text('basicConstraints=critical,CA:TRUE,pathlen:0\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\n')
        openssl('x509','-req','-in',directory/'issuer.csr','-CA',root,'-CAkey',rootkey,'-CAcreateserial','-days','1','-extfile',issuer_ext,'-out',issuer)
        openssl('req','-new','-newkey','rsa:2048','-nodes','-subj','/CN=Disposable MAIN','-keyout',leafkey,'-out',directory/'leaf.csr')
        leaf_ext=directory/'leaf.ext';leaf_ext.write_text('basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName='+san+'\n')
        openssl('x509','-req','-in',directory/'leaf.csr','-CA',issuer,'-CAkey',issuerkey,'-CAcreateserial','-days','1','-extfile',leaf_ext,'-out',leaf)
        chain=directory/'fullchain.crt';chain.write_bytes(leaf.read_bytes()+issuer.read_bytes());shutil.copyfile(root,trust/'root.crt');openssl('rehash',trust)
        openssl('verify','-CApath',trust,'-untrusted',issuer,'-purpose','sslserver','-verify_ip',san.removeprefix('IP:'),leaf)
        server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Backend);server.daemon_threads=True;server.grants=self.server.grants;server.modes={};server.gui_codes={};server.calls=[]
        context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);context.load_cert_chain(chain,leafkey);server.socket=context.wrap_socket(server.socket,server_side=True);thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
        try:yield dict(main_url='https://127.0.0.1:'+str(server.server_port),ca_file=str(chain),trusted=trust,untrusted=empty)
        finally:server.shutdown();server.server_close()
    def chain_health(self,fixture,capath,configured=False):
        link=self.grants['TEST1']|{key:fixture[key] for key in ['main_url','ca_file']};document=self.work/'chain-health.json';document.write_text(json.dumps(link));document.chmod(0o600)
        # Substitute certificate-directory discovery only; all certificates,
        # TLS handshakes, hostname checks and protocol frames remain real. This
        # avoids adding a test root to the machine's actual system trust store.
        discovery="namespace Horus\\Ui\\Frontend {function openssl_get_cert_locations():array{return array_replace(\\openssl_get_cert_locations(),['default_cert_dir'=>$GLOBALS['test_system_cert_directory']]);}}"
        code=discovery+"namespace {$GLOBALS['test_system_cert_directory']=$argv[3];require $argv[1].'/hosted-ui/full/Transport.php';$link=json_decode(file_get_contents($argv[2]),true);$t=new \\Horus\\Ui\\Frontend\\Transport($link,'127.0.0.1',bin2hex(random_bytes(32)),null,['read_seconds'=>2]);try{$h=$t->call('health');echo json_encode(['ok'=>true,'role'=>$h['role']]);}catch(Throwable $e){$errors=[];while($error=openssl_error_string())$errors[]=$error;$cert=openssl_x509_parse(file_get_contents($link['ca_file']));fwrite(STDERR,json_encode(['openssl_errors'=>$errors,'configured_capath'=>ini_get('openssl.capath'),'fixture_capath'=>$GLOBALS['test_system_cert_directory'],'client_epoch'=>time(),'leaf_not_before'=>$cert['validFrom_time_t']??null,'leaf_not_after'=>$cert['validTo_time_t']??null]).PHP_EOL);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);}finally{$t->close();}}"
        result=subprocess.run([self.cfg['php'],'-d','openssl.capath='+(str(capath) if configured else ''),'-r',code,str(self.app),str(document),str(capath)],capture_output=True,text=True,timeout=12)
        self.assertEqual(result.returncode,0,result.stderr);self.chain_diagnostics=result.stderr;return json.loads(result.stdout)
    def test_cached_public_chain_uses_system_roots_without_trusting_an_unknown_issuer(self):
        # Like a public IP certificate, the cached MAIN file holds leaf+issuer,
        # while its root is in the configured system trust directory only.
        with self.chained_main() as fixture:
            self.assertEqual(self.chain_health(fixture,fixture['trusted']),{'ok':True,'role':'main-data-worker'},self.chain_diagnostics)
            self.assertEqual(self.chain_health(fixture,fixture['trusted'],configured=True),{'ok':True,'role':'main-data-worker'},self.chain_diagnostics)
            self.assertEqual(self.chain_health(fixture,fixture['untrusted']),{'ok':False,'error':'MAIN_TLS_LINK_UNAVAILABLE'})
    def test_system_trusted_chain_still_rejects_the_wrong_ip_identity(self):
        with self.chained_main('IP:127.0.0.2') as fixture:
            self.assertEqual(self.chain_health(fixture,fixture['trusted']),{'ok':False,'error':'MAIN_TLS_LINK_UNAVAILABLE'})
    def test_slow_client_does_not_block_healthy_client(self):
        self.server.modes[self.grants['TEST1']['key_id']]='slow';started=time.monotonic();p=subprocess.Popen([self.cfg['php'],str(self.app/'hosted-ui/manager/monitor-worker.php'),'--config',str(self.config),'--peer','127.0.0.1','--once'],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
        try:
            healthy=False
            while time.monotonic()-started<3:
                with sqlite3.connect(self.work/'worker/monitor.sqlite') as db:healthy=db.execute("SELECT 1 FROM monitor_samples WHERE panel='TEST2'").fetchone() is not None
                if healthy:break
                time.sleep(.05)
            self.assertTrue(healthy,'Healthy client must complete before the slow client timeout');out,err=p.communicate(timeout=10);self.assertEqual(p.returncode,0,err)
            with sqlite3.connect(self.work/'worker/monitor.sqlite') as db:row=json.loads(db.execute("SELECT document FROM monitor_samples WHERE panel='TEST1'").fetchone()[0])
            self.assertEqual(row['main']['reason'],'timeout');self.assertEqual(row['gui']['status'],'online');self.assertLess(time.monotonic()-started,8)
        finally:
            if p.poll() is None:p.kill();p.communicate()

if __name__=='__main__':unittest.main()
