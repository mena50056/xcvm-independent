"""Real proxy-install AJAX boundary; SSH and MAIN dispatch are isolated doubles."""
import hashlib,http.cookiejar,json,pathlib,shutil,socket,subprocess,tempfile,time,unittest,urllib.error,urllib.parse,urllib.request

ROOT=pathlib.Path(__file__).resolve().parents[1]
HARNESS=r'''<?php
namespace XcVm\Core\Proxy {final class ProxyProfiles{public static function app(){return new self;}}}
namespace XcVm\Domain\Assistant {final class InstallationWizard{
 public static function app(){return new self;}
 public function handle(array $input):array{return \installationFixture($input,'native');}
}}
namespace XcVm\Domain\Management {final class Jobs{
 public static function proxyInstallation(array $input):array{return \installationFixture($input,'MAIN');}
}}
namespace {
function installationFixture(array $input,string $transport):array {
 $record=$input;$record['transport']=$transport;$record['password_sha256']=isset($input['root_password'])?hash('sha256',$input['root_password']):null;unset($record['root_password']);
 file_put_contents(__DIR__.'/calls.jsonl',json_encode($record)."\n",FILE_APPEND);
 if(($input['revision']??'')==='stale')throw new \RuntimeException('INSTALL_PROFILE_CHANGED');
 if(($input['revision']??'')==='private-error')throw new \RuntimeException('Unexpected FIXTURE_SECRET detail');
 if(($input['revision']??'')==='needs-enabled')throw new \RuntimeException('INSTALL_ENABLE_FOR_PUBLIC_TLS');
 if(($input['revision']??'')==='needs-port80')throw new \RuntimeException('INSTALL_PUBLIC_TLS_PORT80');
 $op=$input['operation'];if(!in_array($op,['proxy_install_begin','install_confirm','install_cancel','install_status'],true))throw new \RuntimeException('INVALID_ARGUMENTS');
 if($op!=='proxy_install_begin') {
  $job=$input['job_id']??'';if(!in_array($job,[str_repeat('a',32),str_repeat('c',32)],true))throw new \RuntimeException('INVALID_ARGUMENTS');
  // c is an unrelated LB review owned by this same full administrator.
  if(($input['profile_id']??null)!==($job===str_repeat('a',32)?2:0))throw new \RuntimeException('INSTALL_PROFILE_MISMATCH');
 }
 if(in_array($op,['install_confirm','install_cancel'],true)&&($input['token']??'')!=='review-token')throw new \RuntimeException('STALE_PROPOSAL');
 if(in_array($op,['install_confirm','install_cancel'],true))file_put_contents(__DIR__.'/mutation',$op);
 return ['installation'=>['id'=>str_repeat('a',32),'token'=>'review-token','state'=>match($op){'proxy_install_begin'=>'review','install_confirm'=>'queued','install_cancel'=>'cancelled',default=>'running'},'plan'=>['profile_id'=>2,'ip'=>'192.0.2.20','fingerprint'=>str_repeat('b',40),'http_ports'=>[80,8080],'https_ports'=>[443,8443]]]];
}
session_start();
if(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/signin'){
 $_SESSION['role']=$_GET['role']??'read';$_SESSION['mode']=$_GET['mode']??'native';$_SESSION['horus_proxy_csrf']=bin2hex(random_bytes(16));echo json_encode(['csrf'=>$_SESSION['horus_proxy_csrf']]);exit;
}
if(!isset($_SESSION['role'])){http_response_code(401);exit;}
define('XCVM_INDEPENDENT_LAB',true);if($_SESSION['mode']==='hosted')define('HORUS_FULL_UI',true);
$role=$_SESSION['role'];$db=new \stdClass;$rUserInfo=['id'=>7,'username'=>'fixture-admin','member_group_id'=>$role==='admin'?1:2];
$rPermissions=['is_admin'=>$role!=='reseller','advanced'=>$role==='admin'?[]:($role==='editor'?['add_server','edit_server']:['servers'])];
require AUTH;require BASE;require CONTROLLER;(new \XcVm\Public\Controllers\Admin\Ajax\ProxyProfileAjaxController)->index();
}
'''

class Http(unittest.TestCase):
 @classmethod
 def setUpClass(cls):
  cls.tmp=tempfile.TemporaryDirectory();cls.directory=pathlib.Path(cls.tmp.name);source=HARNESS
  for key,name in {'AUTH':'panel/src/Core/Auth/Authorization.php','BASE':'panel/src/Public/Controllers/Admin/Ajax/BaseAjaxController.php','CONTROLLER':'panel/src/Public/Controllers/Admin/Ajax/ProxyProfileAjaxController.php'}.items():source=source.replace('require '+key+';','require '+json.dumps(str(ROOT/name))+';')
  (cls.directory/'router.php').write_text(source)
  with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
  cls.url='http://127.0.0.1:'+str(port)
  cls.process=subprocess.Popen([shutil.which('php'),'-S','127.0.0.1:'+str(port),str(cls.directory/'router.php')],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  for _ in range(50):
   try:urllib.request.urlopen(cls.url+'/signin').close();break
   except OSError:time.sleep(.1)
 @classmethod
 def tearDownClass(cls):cls.process.terminate();cls.process.wait();cls.tmp.cleanup()
 def setUp(self):
  for name in ['calls.jsonl','mutation']:(self.directory/name).unlink(missing_ok=True)
 def client(self,role=None,mode='native'):
  op=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()));csrf=''
  if role:csrf=json.load(op.open(self.url+'/signin?'+urllib.parse.urlencode({'role':role,'mode':mode})))['csrf']
  return op,csrf
 def request(self,client,action,body=None,job='a'*32,xhr=True,profile=2):
  query=urllib.parse.urlencode({'sub':action,'id':profile,'job_id':job});headers={'X-Requested-With':'XMLHttpRequest'} if xhr else {}
  request=urllib.request.Request(self.url+'/api?'+query,None if body is None else urllib.parse.urlencode(body).encode(),headers=headers)
  try:response=client.open(request)
  except urllib.error.HTTPError as error:response=error
  with response:
   raw=response.read();return response.status,json.loads(raw) if raw else None
 def calls(self):
  path=self.directory/'calls.jsonl';return [json.loads(line) for line in path.read_text().splitlines()] if path.exists() else []
 def data(self,csrf,**extra):
  return {'csrf':csrf,'revision':'saved','ssh_port':'2222','root_username':'root','root_password':'FIXTURE_SECRET','expected_hostkey':'b'*40,'tls_mode':'later','fresh':'yes',**extra}
 def test_full_admin_required_even_for_installation_status(self):
  self.assertEqual(self.request(self.client()[0],'install_status')[0],401)
  for role in ['read','editor','reseller']:
   client,csrf=self.client(role)
   for action in ['install_prepare','install_confirm','install_cancel','install_status']:
    result=self.request(client,action,None if action=='install_status' else self.data(csrf))
    self.assertFalse(result[1]['result'])
  self.assertEqual(self.calls(),[])
 def test_post_xhr_csrf_and_session_binding_before_main_dispatch(self):
  client,csrf=self.client('admin');other,_=self.client('admin')
  for action in ['install_prepare','install_confirm','install_cancel']:
   self.assertEqual(self.request(client,action)[1]['error'],'POST_REQUIRED')
   _,answer=self.request(client,action,self.data(csrf),xhr=False);self.assertTrue(answer is None or answer['result'] is False)
   self.assertEqual(self.request(client,action,self.data('bad'))[0],403)
   self.assertEqual(self.request(other,action,self.data(csrf))[0],403)
  self.assertEqual(self.calls(),[])
 def test_fixed_prepare_payload_preserves_revision_and_hides_secrets(self):
  for mode in ['native','hosted']:
   client,csrf=self.client('admin',mode)
   status,result=self.request(client,'install_prepare',self.data(csrf,operation='install_begin',actor=999,profile_id=999,command='untrusted'))
   self.assertEqual(status,200);self.assertTrue(result['result']);self.assertEqual(result['installation']['state'],'review')
   record=self.calls()[-1];self.assertEqual(record['transport'],'MAIN' if mode=='hosted' else 'native')
   self.assertEqual(record['operation'],'proxy_install_begin');self.assertEqual(record['profile_id'],2);self.assertEqual(record['revision'],'saved');self.assertEqual(record['ssh_port'],'2222')
   self.assertEqual(record['password_sha256'],hashlib.sha256(b'FIXTURE_SECRET').hexdigest());self.assertNotIn('actor',record);self.assertNotIn('command',record)
   self.assertNotIn('FIXTURE_SECRET',json.dumps(result));self.assertNotIn('FIXTURE_SECRET',(self.directory/'calls.jsonl').read_text())
 def test_review_confirmation_cancellation_and_status_use_fixed_operations(self):
  client,csrf=self.client('admin','hosted')
  for action,state,op in [('install_confirm','queued','install_confirm'),('install_cancel','cancelled','install_cancel')]:
   status,result=self.request(client,action,{'csrf':csrf,'job_id':'a'*32,'token':'review-token','operation':'proxy_install_begin','root_password':'UNNEEDED_SECRET'})
   self.assertTrue(result['result']);self.assertEqual(result['installation']['state'],state)
   self.assertEqual(self.calls()[-1]['operation'],op);self.assertNotIn('root_password',self.calls()[-1]);self.assertIsNone(self.calls()[-1]['password_sha256'])
   self.assertEqual(self.calls()[-1]['profile_id'],2)
  self.assertEqual(self.request(client,'install_status')[1]['installation']['state'],'running')
  self.assertEqual(self.request(client,'install_confirm',{'csrf':csrf,'job_id':'a'*32,'token':'wrong'})[1]['error'],'STALE_PROPOSAL')
 def test_failed_prepare_returns_safe_code_without_credentials(self):
  client,csrf=self.client('admin')
  for revision,code in [('stale','INSTALL_PROFILE_CHANGED'),('private-error','PROXY_OPERATION_FAILED'),('needs-enabled','INSTALL_ENABLE_FOR_PUBLIC_TLS'),('needs-port80','INSTALL_PUBLIC_TLS_PORT80')]:
   _,result=self.request(client,'install_prepare',self.data(csrf,revision=revision));self.assertEqual(result['error'],code);self.assertNotIn('FIXTURE_SECRET',json.dumps(result))
 def test_array_parameters_do_not_reach_dispatch(self):
  client,csrf=self.client('admin')
  for field in ['revision','ssh_port','root_username','root_password','expected_hostkey','tls_mode','fresh']:
   _,result=self.request(client,'install_prepare',self.data(csrf,**{field+'[]':'unexpected'}));self.assertEqual(result['error'],'INVALID_ARGUMENTS')
  self.assertEqual(self.calls(),[])
 def test_followup_operations_are_scoped_before_read_or_mutation(self):
  client,csrf=self.client('admin','hosted')
  for action in ['install_status','install_confirm','install_cancel']:
   for profile,job in [(3,'a'*32),(2,'c'*32)]:
    body=None if action=='install_status' else {'csrf':csrf,'job_id':job,'token':'review-token','profile_id':2}
    _,result=self.request(client,action,body,job=job,profile=profile)
    self.assertEqual(result['error'],'INSTALL_PROFILE_MISMATCH');self.assertNotIn('installation',result)
    self.assertFalse((self.directory/'mutation').exists())
    self.assertEqual(self.calls()[-1]['profile_id'],profile)

if __name__=='__main__':unittest.main()
