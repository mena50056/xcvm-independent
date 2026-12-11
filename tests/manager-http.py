"""Owner authentication/CSRF/queue boundaries over a loopback-only PHP fixture."""
import base64,concurrent.futures,hashlib,hmac,http.client,http.cookies,json,os,pathlib,secrets,signal,socket,sqlite3,struct,subprocess,tempfile,time,unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]

class OwnerHTTP(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp=tempfile.TemporaryDirectory(prefix='horus-owner-http-');cls.work=pathlib.Path(cls.temp.name);cls.web=cls.work/'web';cls.web.mkdir(mode=0o700)
        with socket.socket() as s:s.bind(('127.0.0.1',0));cls.port=s.getsockname()[1]
        cls.origin='https://127.0.0.1:'+str(cls.port);cls.password='owner-http-test-password-123';cls.cookies={}
        init="require "+repr(str(ROOT/'hosted-ui/manager/Store.php'))+";$web="+repr(str(cls.web))+";$store=new \\Horus\\Manager\\Store("+repr(str(cls.work/'worker'))+");\\Horus\\Manager\\Common::write($web.'/owner.json',['username'=>'owner','password_hash'=>password_hash('"+cls.password+"',PASSWORD_DEFAULT),'enabled'=>true,'version'=>bin2hex(random_bytes(16))]);\\Horus\\Manager\\Common::write($web.'/control.json',['origin'=>'"+cls.origin+"','base_path'=>'/manager','request_key'=>bin2hex(random_bytes(32)),'worker_public'=>$store->publicKey()]);"
        subprocess.run(['php','-r',init],check=True,capture_output=True)
        # Loopback fixture only: simulate independent client networks without trusting proxy headers in production.
        router=cls.work/'router.php';router.write_text("<?php $_SERVER['HTTPS']='on';if(isset($_SERVER['HTTP_X_FIXTURE_IP']))$_SERVER['REMOTE_ADDR']=$_SERVER['HTTP_X_FIXTURE_IP'];require "+repr(str(ROOT/'hosted-ui/manager/router.php'))+";")
        env=dict(os.environ,HORUS_MANAGER_STATE=str(cls.web),HORUS_MANAGER_BASE='/manager',PHP_CLI_SERVER_WORKERS='4');cls.log=(cls.work/'php.log').open('w');cls.process=subprocess.Popen(['php','-S','127.0.0.1:'+str(cls.port),str(router)],env=env,stdout=cls.log,stderr=cls.log,start_new_session=True)
        for _ in range(50):
            try:
                with socket.create_connection(('127.0.0.1',cls.port),timeout=.1):break
            except OSError:time.sleep(.1)
        else:raise RuntimeError('Loopback fixture not ready')
    @classmethod
    def tearDownClass(cls):os.killpg(cls.process.pid,signal.SIGTERM);cls.process.wait(timeout=10);cls.log.close();cls.temp.cleanup()
    def setUp(self):
        self.cookies={}
        for file in (self.web/'limits').glob('*.json'):file.unlink()
        init="require "+repr(str(ROOT/'hosted-ui/manager/Common.php'))+";\\Horus\\Manager\\Common::write("+repr(str(self.web/'owner.json'))+",['username'=>'owner','password_hash'=>password_hash('"+self.password+"',PASSWORD_DEFAULT),'enabled'=>true,'version'=>bin2hex(random_bytes(16))]);"
        subprocess.run(['php','-r',init],check=True,capture_output=True)
    def sign_in(self):
        self.cookies={};_,s,_=self.request('session');status,r,_=self.request('login',{'username':'owner','password':self.password},s['data']['csrf']);self.assertEqual(status,200);return r['data']['csrf'],r['data']
    @staticmethod
    def totp(secret,step):
        mac=hmac.new(base64.b32decode(secret),struct.pack('>Q',step),hashlib.sha1).digest();offset=mac[-1]&15
        return str((struct.unpack('>I',mac[offset:offset+4])[0]&0x7fffffff)%1000000).zfill(6)
    def request(self,path,data=None,csrf=None,origin=True,cookie=None,ip=None):
        headers={'Cookie':cookie if cookie is not None else '; '.join(k+'='+v for k,v in self.cookies.items())}
        if ip is not None:headers['X-Fixture-IP']=ip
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
        self.assertEqual(self.request('guide')[0],401)
        self.assertEqual(self.request('login',{'username':'owner','password':self.password},csrf,origin=False)[0],403)
        self.assertEqual(self.request('login',{'username':'owner','password':self.password},'wrong')[0],403)
        self.assertEqual(self.request('login',{'username':'admin','password':self.password},csrf)[0],401)
        s,r,_=self.request('login',{'username':'owner','password':self.password},csrf);self.assertEqual(s,200);csrf=r['data']['csrf'];old_cookie='; '.join(k+'='+v for k,v in self.cookies.items());self.assertEqual(self.request('overview')[0],200)
        status,guide,_=self.request('guide?scope=client');self.assertEqual(status,200);self.assertEqual(guide['data']['scope'],'manager')
        self.assertTrue(guide['data']['pages']);self.assertTrue(all(p['id'].startswith('manager:') for p in guide['data']['pages']))
        self.assertFalse(any('sources' in p for p in guide['data']['pages']))
        import secrets
        data={'request_id':secrets.token_hex(16),'operation':'create','data':{'panel':'SER1','days':30},'account_password':'wrong'};self.assertEqual(self.request('request',data,csrf)[0],403);self.assertEqual(list(self.web.glob('request-*.json')),[])
        data['account_password']=self.password;s,r,_=self.request('request',data,csrf);self.assertEqual(s,200);envelope=(self.web/('request-'+r['data']['id']+'.json')).read_text();self.assertNotIn(self.password,envelope);self.assertNotIn('SER1',envelope)
        s,r,_=self.request('password',{'account_password':self.password,'new_password':'new-owner-password-123456'},csrf);self.assertEqual(s,200);csrf=r['data']['csrf'];valid_cookies=dict(self.cookies);old_status,_,old_headers=self.request('overview',cookie=old_cookie);self.assertEqual(old_status,401);self.assertNotIn('Set-Cookie',old_headers);self.cookies.clear();self.cookies.update(valid_cookies);self.assertEqual(self.request('overview')[0],200)
        # The old cookie cannot access an owner snapshot after a password change.
        self.request('session');self.assertEqual(self.request('logout',{},csrf)[0],200);self.assertEqual(self.request('overview')[0],401)

    def test_two_factor_recovery_and_sessions(self):
        csrf,_=self.sign_in();original=dict(self.cookies)
        self.assertEqual(self.request('security/enroll',{'account_password':'wrong'},csrf)[0],403)
        status,r,_=self.request('security/enroll',{'account_password':self.password},csrf);self.assertEqual(status,200);secret=r['data']['secret'];self.assertTrue(r['data']['uri'].startswith('otpauth://totp/'))
        self.assertNotIn(secret,(self.web/'owner.json').read_text())
        for file in (self.web/'sessions').iterdir():self.assertNotIn(secret,file.read_text())
        step=time.time()//30;code=self.totp(secret,int(step));bad='000000' if code!='000000' else '999999'
        self.assertEqual(self.request('security/enable',{'account_password':self.password,'code':bad},csrf)[0],403)
        status,r,_=self.request('security/enable',{'account_password':self.password,'code':code},csrf);self.assertEqual(status,200);csrf=r['data']['csrf'];codes=r['data']['codes'];self.assertEqual(len(set(codes)),10)
        active=dict(self.cookies);old='; '.join(k+'='+v for k,v in original.items());self.assertEqual(self.request('overview',cookie=old)[0],401);self.cookies=active
        account=json.loads((self.web/'owner.json').read_text());self.assertEqual(account['mfa']['last_step'],int(step));self.assertNotIn(secret,json.dumps(account));self.assertNotIn(codes[0],json.dumps(account));self.assertEqual((self.web/'security-key.json').stat().st_mode&0o777,0o600)
        _,r,_=self.request('security');self.assertEqual(r['data']['recovery_remaining'],10);self.assertEqual(len(r['data']['sessions']),1);self.assertNotIn('secret',json.dumps(r));self.assertNotIn('sid_hash',json.dumps(r));self.assertNotIn('HORUS_PLATFORM_OWNER',json.dumps(r))
        first=dict(self.cookies);csrf2,s=self.sign_in();self.assertTrue(s['challenge']);self.assertFalse(s['authenticated']);pending=dict(self.cookies)
        self.assertEqual(self.request('guide')[0],401,'A pending second factor cannot access the guide')
        for endpoint in ['overview','security','operations','operations/clients?ids=SER1','panel?id=SER1','job?id='+secrets.token_hex(16)]:self.assertEqual(self.request(endpoint)[0],401)
        request={'request_id':secrets.token_hex(16),'operation':'create','data':{'panel':'SER1','days':30},'account_password':self.password};self.assertEqual(self.request('request',request,csrf2)[0],401)
        self.assertEqual(self.request('challenge',{'code':code},csrf2)[0],403,'A TOTP consumed during setup cannot be replayed')
        status,r,_=self.request('challenge',{'code':codes[0].lower(),'recovery':True},csrf2);self.assertEqual(status,200);csrf2=r['data']['csrf'];second=dict(self.cookies)
        self.assertEqual(self.request('challenge',{'code':codes[1],'recovery':True},csrf2)[0],403,'An authenticated session has no pending challenge')
        self.cookies=first;_,r,_=self.request('security');self.assertEqual(r['data']['recovery_remaining'],9);self.assertEqual(len(r['data']['sessions']),2)
        second_id=next(s['id'] for s in r['data']['sessions'] if not s['current'])
        self.assertEqual(self.request('security/revoke',{'id':second_id,'account_password':'wrong','code':codes[1],'recovery':True},csrf)[0],403)
        status,_,_=self.request('security/revoke',{'id':second_id,'account_password':self.password,'code':codes[1],'recovery':True},csrf);self.assertEqual(status,200)
        self.cookies=second;self.assertEqual(self.request('overview')[0],401);self.assertEqual(self.request('security')[0],401)
        csrf3,s=self.sign_in();self.assertTrue(s['challenge']);self.assertEqual(self.request('challenge',{'code':codes[0],'recovery':True},csrf3)[0],403,'Recovery codes are one-use across sessions')
        status,r,_=self.request('challenge',{'code':codes[2],'recovery':True},csrf3);self.assertEqual(status,200);csrf3=r['data']['csrf'];third=dict(self.cookies)
        self.cookies=first;status,r,_=self.request('security/recovery',{'account_password':self.password,'code':codes[3],'recovery':True},csrf);self.assertEqual(status,200);fresh=r['data']['codes'];csrf=r['data']['csrf'];first=dict(self.cookies);self.assertEqual(len(fresh),10)
        self.cookies=third;self.assertEqual(self.request('overview')[0],401)
        csrf4,_=self.sign_in();self.assertEqual(self.request('challenge',{'code':codes[4],'recovery':True},csrf4)[0],403,'Regeneration invalidates all prior recovery codes')
        status,r,_=self.request('challenge',{'code':fresh[0],'recovery':True},csrf4);self.assertEqual(status,200);fourth=dict(self.cookies)
        self.cookies=first;self.assertEqual(self.request('security/revoke',{'id':'others','account_password':self.password,'code':fresh[1],'recovery':True},csrf)[0],200)
        self.cookies=fourth;self.assertEqual(self.request('overview')[0],401)
        self.cookies=first;status,r,_=self.request('password',{'account_password':self.password,'new_password':'security-new-owner-password-123','code':fresh[2],'recovery':True},csrf);self.assertEqual(status,200);csrf=r['data']['csrf'];self.assertIn('mfa',json.loads((self.web/'owner.json').read_text()))
        status,r,_=self.request('security/disable',{'account_password':'security-new-owner-password-123','code':fresh[3],'recovery':True},csrf);self.assertEqual(status,200);csrf=r['data']['csrf'];self.assertNotIn('mfa',json.loads((self.web/'owner.json').read_text()))
        _,r,_=self.request('security');self.assertFalse(r['data']['enabled']);self.assertEqual(r['data']['recovery_remaining'],0);self.assertTrue(any(e['event']=='recovery_used' for e in r['data']['events']))
        own=r['data']['sessions'][0]['id'];status,r,_=self.request('security/revoke',{'id':own,'account_password':'security-new-owner-password-123'},csrf);self.assertEqual(status,200);self.assertTrue(r['data']['signed_out']);self.assertEqual(self.request('overview')[0],401)

    def test_expiry_limits_and_legacy_sessions(self):
        csrf,_=self.sign_in();cookie=dict(self.cookies)
        with sqlite3.connect(self.web/'security.sqlite') as db:db.execute('UPDATE sessions SET seen=?',(int(time.time())-1801,))
        self.assertEqual(self.request('overview')[0],401,'Idle expiration is enforced server-side')
        csrf,_=self.sign_in()
        with sqlite3.connect(self.web/'security.sqlite') as db:db.execute('UPDATE sessions SET created=?',(int(time.time())-28801,))
        self.assertEqual(self.request('overview')[0],401,'Absolute expiration is enforced server-side')
        csrf,_=self.sign_in()
        with sqlite3.connect(self.web/'security.sqlite') as db:db.execute('DELETE FROM sessions')
        self.assertEqual(self.request('overview')[0],401,'Legacy/unregistered PHP sessions must sign in again')

    def test_operations_boundary_and_bounded_client_reads(self):
        self.assertEqual(self.request('operations')[0],401);self.assertEqual(self.request('operations/clients?ids=SER1')[0],401)
        csrf,_=self.sign_in();self.assertFalse(self.request('operations')[1]['data']['ready'])
        for name,data in {'snapshot.json':{'panels':[{'id':'SER1'}]},'operations.json':{'ready':True,'summary':{'total':1}},'operations-SER1.json':{'id':'SER1','main':{'status':'online'}}}.items():
            file=self.web/name;file.write_text(json.dumps(data));file.chmod(0o600)
        self.assertTrue(self.request('operations')[1]['data']['ready']);status,result,_=self.request('operations/clients?ids=SER1');self.assertEqual(status,200);self.assertEqual(result['data']['clients'][0]['id'],'SER1')
        self.assertEqual(self.request('operations/clients?ids=../owner')[0],400);self.assertEqual(self.request('operations/clients?ids[]=SER1')[0],400);self.assertEqual(self.request('operations/clients?ids=MISSING')[0],404)
        ids=','.join('SER'+str(i) for i in range(51));self.assertEqual(self.request('operations/clients?ids='+ids)[0],400)
        job={'request_id':secrets.token_hex(16),'operation':'monitor_policy','data':{'enabled':False},'account_password':'incorrect'};self.assertEqual(self.request('request',job,csrf)[0],403)
        self.assertEqual(self.request('request',job,csrf,origin=False)[0],403)

    def test_pending_and_enrollment_expiry(self):
        csrf,_=self.sign_in();_,r,_=self.request('security/enroll',{'account_password':self.password},csrf);secret=r['data']['secret']
        self.assertEqual(self.request('security/cancel',{},csrf)[0],200)
        self.assertEqual(self.request('security/enable',{'account_password':self.password,'code':self.totp(secret,int(time.time()//30))},csrf)[0],403)
        _,r,_=self.request('security/enroll',{'account_password':self.password},csrf);secret=r['data']['secret'];_,r,_=self.request('security/enable',{'account_password':self.password,'code':self.totp(secret,int(time.time()//30))},csrf);self.assertTrue(r['ok'])
        csrf,_=self.sign_in();sid=self.cookies['HORUS_PLATFORM_OWNER'];file=self.web/'sessions'/('sess_'+sid);text=file.read_text();text=text.replace('pending_until|i:', 'unused_until|i:');file.write_text(text)
        self.assertEqual(self.request('challenge',{'code':r['data']['codes'][0],'recovery':True},csrf)[0],403)
        self.assertEqual(self.request('overview')[0],401)

    def test_concurrent_recovery_is_consumed_once_and_throttled(self):
        csrf,_=self.sign_in();_,r,_=self.request('security/enroll',{'account_password':self.password},csrf);secret=r['data']['secret'];_,r,_=self.request('security/enable',{'account_password':self.password,'code':self.totp(secret,int(time.time()//30))},csrf);self.assertTrue(r['ok']);codes=r['data']['codes'];clients=[]
        for _ in range(2):
            token,_=self.sign_in();clients.append((token,'; '.join(k+'='+v for k,v in self.cookies.items())))
        def verify(client):
            token,cookie=client;c=http.client.HTTPConnection('127.0.0.1',self.port,timeout=10)
            c.request('POST','/manager/api/challenge',body=json.dumps({'code':codes[0],'recovery':True}),headers={'Origin':self.origin,'Content-Type':'application/json','X-CSRF-Token':token,'Cookie':cookie});r=c.getresponse();status=r.status;r.read();c.close();return status
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as workers:self.assertEqual(sorted(workers.map(verify,clients)),[200,403])
        csrf,_=self.sign_in()
        for _ in range(9):self.assertEqual(self.request('challenge',{'code':'invalid'},csrf)[0],403)
        self.assertEqual(self.request('challenge',{'code':codes[1],'recovery':True},csrf)[0],429)
        self.assertEqual(self.request('challenge',{'code':codes[1],'recovery':True},csrf,ip='198.51.100.10')[0],429,'Changing IP does not reset the owner factor throttle')
        csrf,_=self.sign_in();self.assertEqual(self.request('challenge',{'code':codes[1],'recovery':True},csrf)[0],429,'Repeating password login does not reset the factor throttle')

if __name__=='__main__':unittest.main()
