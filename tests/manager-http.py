"""Owner authentication/CSRF/queue boundaries over a loopback-only PHP fixture."""
import http.client,http.cookies,json,os,pathlib,socket,subprocess,tempfile,time,unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]

class OwnerHTTP(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp=tempfile.TemporaryDirectory(prefix='horus-owner-http-');cls.work=pathlib.Path(cls.temp.name);cls.web=cls.work/'web';cls.web.mkdir(mode=0o700)
        with socket.socket() as s:s.bind(('127.0.0.1',0));cls.port=s.getsockname()[1]
        cls.origin='https://127.0.0.1:'+str(cls.port);cls.password='owner-http-test-password-123';cls.cookies={}
        init="require "+repr(str(ROOT/'hosted-ui/manager/Store.php'))+";$web="+repr(str(cls.web))+";$store=new \\Horus\\Manager\\Store("+repr(str(cls.work/'worker'))+");\\Horus\\Manager\\Common::write($web.'/owner.json',['username'=>'owner','password_hash'=>password_hash('"+cls.password+"',PASSWORD_DEFAULT),'enabled'=>true,'version'=>bin2hex(random_bytes(16))]);\\Horus\\Manager\\Common::write($web.'/control.json',['origin'=>'"+cls.origin+"','base_path'=>'/manager','request_key'=>bin2hex(random_bytes(32)),'worker_public'=>$store->publicKey()]);"
        subprocess.run(['php','-r',init],check=True,capture_output=True)
        router=cls.work/'router.php';router.write_text("<?php $_SERVER['HTTPS']='on';require "+repr(str(ROOT/'hosted-ui/manager/router.php'))+";")
        env=dict(os.environ,HORUS_MANAGER_STATE=str(cls.web),HORUS_MANAGER_BASE='/manager');cls.log=(cls.work/'php.log').open('w');cls.process=subprocess.Popen(['php','-S','127.0.0.1:'+str(cls.port),str(router)],env=env,stdout=cls.log,stderr=cls.log)
        for _ in range(50):
            try:
                with socket.create_connection(('127.0.0.1',cls.port),timeout=.1):break
            except OSError:time.sleep(.1)
        else:raise RuntimeError('Loopback fixture not ready')
    @classmethod
    def tearDownClass(cls):cls.process.terminate();cls.process.wait(timeout=10);cls.log.close();cls.temp.cleanup()
    def request(self,path,data=None,csrf=None,origin=True,cookie=None):
        headers={'Cookie':cookie if cookie is not None else '; '.join(k+'='+v for k,v in self.cookies.items())}
        if data is not None:
            headers['Content-Type']='application/json';headers['X-CSRF-Token']=csrf or ''
            if origin:headers['Origin']=self.origin
        c=http.client.HTTPConnection('127.0.0.1',self.port,timeout=10);c.request('GET' if data is None else 'POST','/manager/api/'+path,body=json.dumps(data) if data is not None else None,headers=headers);r=c.getresponse();body=json.loads(r.read());result=(r.status,body,dict(r.getheaders()))
        for k,v in r.getheaders():
            if k.lower()=='set-cookie':jar=http.cookies.SimpleCookie();jar.load(v);self.cookies.update({name:m.value for name,m in jar.items()})
        c.close();return result
    def test_owner_boundary(self):
        status,session,headers=self.request('session');csrf=session['data']['csrf'];self.assertEqual(status,200);self.assertFalse(session['data']['authenticated']);cookie=headers.get('Set-Cookie','').lower();self.assertIn('path=/manager/',cookie);self.assertIn('secure',cookie);self.assertIn('httponly',cookie);self.assertIn('samesite=strict',cookie)
        self.assertEqual(self.request('overview')[0],401)
        self.assertEqual(self.request('login',{'username':'owner','password':self.password},csrf,origin=False)[0],403)
        self.assertEqual(self.request('login',{'username':'owner','password':self.password},'wrong')[0],403)
        self.assertEqual(self.request('login',{'username':'admin','password':self.password},csrf)[0],401)
        s,r,_=self.request('login',{'username':'owner','password':self.password},csrf);self.assertEqual(s,200);csrf=r['data']['csrf'];old_cookie='; '.join(k+'='+v for k,v in self.cookies.items());self.assertEqual(self.request('overview')[0],200)
        import secrets
        data={'request_id':secrets.token_hex(16),'operation':'create','data':{'panel':'SER1','days':30},'account_password':'wrong'};self.assertEqual(self.request('request',data,csrf)[0],403);self.assertEqual(list(self.web.glob('request-*.json')),[])
        data['account_password']=self.password;s,r,_=self.request('request',data,csrf);self.assertEqual(s,200);envelope=(self.web/('request-'+r['data']['id']+'.json')).read_text();self.assertNotIn(self.password,envelope);self.assertNotIn('SER1',envelope)
        s,r,_=self.request('password',{'account_password':self.password,'new_password':'new-owner-password-123456'},csrf);self.assertEqual(s,200);csrf=r['data']['csrf'];valid_cookies=dict(self.cookies);old_status,_,old_headers=self.request('overview',cookie=old_cookie);self.assertEqual(old_status,401);self.assertNotIn('Set-Cookie',old_headers);self.cookies.clear();self.cookies.update(valid_cookies);self.assertEqual(self.request('overview')[0],200)
        # The old cookie cannot access an owner snapshot after a password change.
        self.request('session');self.assertEqual(self.request('logout',{},csrf)[0],200);self.assertEqual(self.request('overview')[0],401)

if __name__=='__main__':unittest.main()
