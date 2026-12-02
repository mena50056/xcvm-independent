"""Real HTTPS checks for nodes enrolling into local or headless MAIN; no customer state."""
import http.server,importlib.util,json,pathlib,ssl,subprocess,tempfile,threading,unittest,urllib.error
spec=importlib.util.spec_from_file_location('trusted_node',pathlib.Path(__file__).with_name('trusted-node.py'));node=importlib.util.module_from_spec(spec);spec.loader.exec_module(node)

class NodeMainReadiness(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory();self.root=pathlib.Path(self.temp.name);self.paths=[];self.behavior='ok'
        for name in ['main','unrelated']:
            subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','2','-subj','/CN=MAIN fixture','-addext','subjectAltName=IP:127.0.0.1','-keyout',str(self.root/(name+'.key')),'-out',str(self.root/(name+'.crt'))],check=True,capture_output=True)
        parent=self
        class Handler(http.server.BaseHTTPRequestHandler):
            def log_message(self,*args):pass
            def do_GET(self):
                parent.paths.append(self.path)
                if parent.behavior=='redirect':self.send_response(302);self.send_header('Location','/graphical-ui');self.end_headers();return
                if self.path=='/.well-known/horus-main':
                    self.send_response(200);self.end_headers();self.wfile.write(json.dumps({'service':'horus-main','management':'hosted' if parent.behavior=='ok' else 'local','status':'ok'}).encode())
                elif self.path=='/horus_xc/login' and parent.behavior=='ok':self.send_response(200);self.end_headers();self.wfile.write(b'local login')
                else:self.send_error(404)
        self.server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler);ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);ctx.load_cert_chain(self.root/'main.crt',self.root/'main.key');self.server.socket=ctx.wrap_socket(self.server.socket,server_side=True);self.thread=threading.Thread(target=self.server.serve_forever,daemon=True);self.thread.start();self.plan={'main_ip':'127.0.0.1','main_port':self.server.server_port}
    def tearDown(self):self.server.shutdown();self.server.server_close();self.thread.join();self.temp.cleanup()
    def test_hosted_main_never_requires_an_admin_login(self):
        node.verify_main({**self.plan,'main_management':'hosted'},self.root/'main.crt');self.assertEqual(self.paths,['/.well-known/horus-main'])
    def test_legacy_local_main_preserves_login_readiness(self):
        node.verify_main(self.plan,self.root/'main.crt');self.assertEqual(self.paths,['/horus_xc/login'])
    def test_untrusted_certificate_and_wrong_san_are_refused(self):
        for plan,cert in [(self.plan,'unrelated.crt'),({**self.plan,'main_host':'localhost'},'main.crt')]:
            with self.assertRaises(urllib.error.URLError):node.verify_main(plan,self.root/cert)
        self.assertEqual(self.paths,[])
    def test_hosted_readiness_cannot_redirect_to_a_gui(self):
        self.behavior='redirect'
        with self.assertRaises(urllib.error.HTTPError):node.verify_main({**self.plan,'main_management':'hosted'},self.root/'main.crt')
        self.assertEqual(self.paths,['/.well-known/horus-main'])
    def test_wrong_mode_is_rejected_before_any_request(self):
        with self.assertRaisesRegex(ValueError,'management mode'):node.verify_main({**self.plan,'main_management':'unknown'},self.root/'main.crt')
        self.assertEqual(self.paths,[])
    def test_hosted_endpoint_must_confirm_hosted_main(self):
        self.behavior='wrong'
        with self.assertRaisesRegex(ValueError,'hosted readiness'):node.verify_main({**self.plan,'main_management':'hosted'},self.root/'main.crt')

if __name__=='__main__':unittest.main()
