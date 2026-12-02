"""Real HTTP management guard and CLI mode changes, with no customer database."""
import http.client, importlib.util, json, os, pathlib, socket, subprocess, tempfile, time, unittest,pwd
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('ui_mode',ROOT/'deployment/ui_mode.py');ui_mode=importlib.util.module_from_spec(spec);spec.loader.exec_module(ui_mode)

class ManagementMode(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='horus-mode-');self.state=pathlib.Path(self.temp.name)
        handler=self.state/'handler.php';handler.write_text('<?php require '+json.dumps(str(ROOT/'runtime/ManagementMode.php'))+'; if(!HorusManagementMode::handle(parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH),getenv("XCVM_LAB_STATE"))){http_response_code(418);echo "LOCAL_UI";}')
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));self.port=sock.getsockname()[1]
        self.process=subprocess.Popen(['php','-S','127.0.0.1:'+str(self.port),str(handler)],env=dict(os.environ,XCVM_LAB_STATE=str(self.state)),stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        for _ in range(50):
            try:
                with socket.create_connection(('127.0.0.1',self.port),.2):break
            except OSError:time.sleep(.05)
    def tearDown(self):self.process.terminate();self.process.wait(timeout=5);self.temp.cleanup()
    def request(self,path,method='GET'):
        conn=http.client.HTTPConnection('127.0.0.1',self.port,timeout=3);conn.request(method,path);r=conn.getresponse();result=r.status,dict(r.getheaders()),r.read();conn.close();return result
    def configure(self,mode='hosted',origin='https://panel.example'):
        return subprocess.run(['php',str(ROOT/'deployment/manage_ui_mode.php'),'--state',str(self.state),'--mode',mode,'--ui-origin',origin],capture_output=True,text=True)
    def pair(self):
        (self.state/'connect').mkdir();file=self.state/'connect/grants.json';file.write_text(json.dumps({'qa':{'enabled':True,'operations':['session.status','streams.list']}}));file.chmod(0o600)
    def test_existing_install_is_unchanged(self):self.assertEqual(self.request('/horus_xc/login')[0],418)
    def test_unpaired_main_cannot_accidentally_disable_local_ui(self):
        self.assertNotEqual(self.configure().returncode,0);self.assertEqual(self.request('/horus_xc/login')[0],418)
    def test_remote_management_has_no_login_redirect_or_asset_fallback(self):
        self.pair();self.assertEqual(self.configure().returncode,0)
        for path in ['/horus_xc/login','/horus_xc/streams','/horus_xc/assets/app.js','/lab/streams','/anything']:
            for method in ['GET','POST','HEAD']:
                status,headers,body=self.request(path,method);self.assertEqual(status,404);self.assertNotIn('Location',headers);self.assertNotIn(b'LOCAL_UI',body)
        status,_,body=self.request('/');self.assertEqual(status,200);self.assertEqual(json.loads(body)['service'],'horus-main')
        self.assertEqual(self.request('/.well-known/horus-main')[0],200);self.assertEqual(self.request('/.well-known/horus-main','POST')[0],405)
        self.assertEqual(self.configure('local').returncode,0);self.assertEqual(self.request('/horus_xc/login')[0],418)
    def test_invalid_gui_config_closes_management(self):
        file=self.state/'management.json';file.write_text('not JSON');file.chmod(0o600);self.assertEqual(self.request('/horus_xc/login')[0],503)
    def test_only_https_origins_without_credentials_are_accepted(self):
        self.pair()
        for origin in ['http://panel.example','https://user:password@panel.example','https://panel.example/login','https://panel.example?key=bad']:
            self.assertNotEqual(self.configure(origin=origin).returncode,0)
    def test_health_checks_use_main_readiness_not_the_hosted_ui(self):
        root=self.state/'install';state=root/'.runtime-state/main';state.mkdir(parents=True)
        self.assertEqual(ui_mode.readiness_path(root),'/horus_xc/login')
        (state/'management.json').write_text(json.dumps({'mode':'hosted','ui_origin':'https://offline.example'}))
        self.assertEqual(ui_mode.readiness_path(root),'/.well-known/horus-main')
    @unittest.skipUnless(os.geteuid()==0,'The lifecycle publisher runs as root')
    def test_root_publishes_private_config_readable_by_the_main_owner(self):
        self.pair();owner=pwd.getpwnam('nobody');os.chown(self.state,owner.pw_uid,owner.pw_gid)
        self.assertEqual(self.configure().returncode,0)
        file=self.state/'management.json';self.assertEqual(file.stat().st_uid,owner.pw_uid);self.assertEqual(file.stat().st_gid,owner.pw_gid);self.assertEqual(file.stat().st_mode&0o777,0o600)
        result=subprocess.run(['runuser','-u','nobody','--','php','-r','echo json_decode(file_get_contents($argv[1]),true)["mode"];',str(file)],capture_output=True,text=True)
        self.assertEqual(result.returncode,0);self.assertEqual(result.stdout,'hosted');self.assertEqual(self.request('/.well-known/horus-main')[0],200)

if __name__=='__main__':unittest.main()
