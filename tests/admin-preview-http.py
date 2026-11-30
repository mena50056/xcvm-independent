"""Execute the real preview controller/view over HTTP with isolated repository fixtures."""
import pathlib,tempfile,subprocess,socket,time,json,urllib.request,urllib.parse,urllib.error,http.cookiejar,unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
HARNESS=r'''<?php
namespace XcVm\Core\Auth {class PageAuthorization {public static function checkPermissions(){return ($_SESSION['role']??'')==='player';}}class Authorization {public static function check(...$args){return ($_SESSION['role']??'')==='player';}}}
namespace XcVm\Core\Cluster {class ViewerKey {public static function mint($data,$servers,$sid,$settings){file_put_contents(__DIR__.'/mint.json',json_encode(['token'=>json_decode($data,true),'server_id'=>$sid]));return str_repeat('t',64);}}}
namespace XcVm\Core\Config {class SettingsManager {public static function getAll(){return [];}}}
namespace XcVm\Core\Util {class AdminHelpers {public static function issecure(){return ($_SERVER['HTTP_X_HTTPS']??'1')==='1';}public static function goHome(){http_response_code(403);exit;}} class NetworkUtils {public static function getUserIP(){return '127.0.0.1';}}}
namespace XcVm\Domain\Stream {class StreamRepository {public static function getById($id){$d=json_decode(file_get_contents(__DIR__.'/fixture.json'),true);return $id==16?$d['stream']:null;}}}
namespace XcVm\Domain\Server {class ServerRepository {public static function getAll(){return json_decode(file_get_contents(__DIR__.'/fixture.json'),true)['servers'];}}}
namespace XcVm\Domain\Cluster {class NodeRegistry {public static function byServer($id){return ['features'=>json_decode(file_get_contents(__DIR__.'/fixture.json'),true)['features']??''];}}}
namespace {
session_start();
if(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/signin'){$_SESSION['role']=$_GET['role']??'';echo 'ok';exit;}
if(!isset($_SESSION['role'])){http_response_code(401);exit;}
$rUserInfo=['lang'=>'ar'];define('OPENSSL_EXTRA','preview-fixture');define('MAIN_HOME',SOURCE);
$db=new class {public function query(...$args){}public function get_rows(){return json_decode(file_get_contents(__DIR__.'/fixture.json'),true)['rows'];}};
require PUBLIC_ADDRESS;require PROXY_ROUTE;require PREVIEW;require BASE;require CONTROLLER;
(new \XcVm\Public\Controllers\Admin\PlayerEmbedController)->index();
}
'''
class PreviewHTTP(unittest.TestCase):
 @classmethod
 def setUpClass(cls):
  cls.tmp=tempfile.TemporaryDirectory();cls.path=pathlib.Path(cls.tmp.name);code=HARNESS.replace('SOURCE',json.dumps(str(ROOT/'panel/src')+'/'))
  for name,rel in {'PUBLIC_ADDRESS':'Core/Util/PublicAddress.php','PROXY_ROUTE':'Domain/Server/ProxyRoute.php','PREVIEW':'Domain/Stream/AdminPreview.php','BASE':'Public/Controllers/Admin/BaseAdminController.php','CONTROLLER':'Public/Controllers/Admin/PlayerEmbedController.php'}.items():code=code.replace('require '+name+';','require '+json.dumps(str(ROOT/'panel/src'/rel))+';')
  (cls.path/'router.php').write_text(code)
  with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
  cls.base='http://127.0.0.1:'+str(port);cls.log=(cls.path/'php.log').open('wb');cls.proc=subprocess.Popen(['php','-S','127.0.0.1:'+str(port),str(cls.path/'router.php')],stdout=cls.log,stderr=cls.log)
  for _ in range(60):
   try:
    with socket.create_connection(('127.0.0.1',port),timeout=.1):break
   except OSError:time.sleep(.05)
 @classmethod
 def tearDownClass(cls):cls.proc.terminate();cls.proc.wait(timeout=5);cls.log.close();cls.tmp.cleanup()
 def setUp(self):
  self.data={'stream':{'id':16,'type':1,'stream_display_name':'Channel <name>','target_container':'','tv_archive_server_id':8,'tv_archive_duration':1},'rows':[{'server_id':8,'pid':100,'monitor_pid':20,'stream_status':0,'to_analyze':0,'on_demand':0}],
   'servers':{'8':{'enabled':1,'server_online':True,'server_type':0,'enable_proxy':1,'server_ip':'192.0.2.8','http_broadcast_port':80,'https_broadcast_port':443},'2':{'enabled':1,'server_online':True,'server_type':1,'parent_id':[8],'proxy_key_gen':1,'domain_name':'edge.example','server_ip':'192.0.2.2','http_broadcast_port':8080,'https_broadcast_port':8443}}}
  self.write();(self.path/'mint.json').unlink(missing_ok=True)
 def write(self):(self.path/'fixture.json').write_text(json.dumps(self.data))
 def client(self,role='player'):
  op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
  if role is not None:op.open(self.base+'/signin?role='+role).read()
  return op
 def status(self,values=None,client=None):
  return json.load((client or self.client()).open(self.base+'/?'+urllib.parse.urlencode(dict(id=16,type='live',status=1,**(values or {})))))
 def test_permission_and_authentication_precede_minting(self):
  for role,status in [(None,401),('streams-only',403)]:
   with self.assertRaises(urllib.error.HTTPError) as error:self.status(client=self.client(role))
   self.assertEqual(error.exception.code,status)
  self.assertFalse((self.path/'mint.json').exists())
 def test_ready_live_uses_edge_but_token_belongs_to_origin(self):
  with self.client().open(self.base+'/?status=1&type=live&id=16') as response:
   self.assertIn('no-store',response.headers['Cache-Control']);self.assertEqual(response.headers['Referrer-Policy'],'no-referrer');data=json.load(response)
  self.assertEqual(data['state'],'ready');self.assertTrue(data['url'].startswith('https://edge.example:8443/'));self.assertNotIn('192.0.2.8',data['url'])
  minted=json.loads((self.path/'mint.json').read_text());self.assertEqual(minted['server_id'],8);self.assertEqual(minted['token']['stream_id'],16);self.assertEqual(minted['token']['ip'],'127.0.0.1')
 def test_states_emit_no_token_or_url(self):
  for row,state in [({'pid':None,'stream_status':0},'stopped'),({'stream_status':2},'preparing'),({'stream_status':1},'source_failed')]:
   self.data['rows'][0].update(row);self.write();result=self.status();self.assertEqual(result['state'],state);self.assertNotIn('url',result)
  self.assertFalse((self.path/'mint.json').exists())
 def test_offline_proxy_is_closed(self):
  self.data['servers']['2']['server_online']=False;self.write();self.assertEqual(self.status()['state'],'proxy_unavailable');self.assertFalse((self.path/'mint.json').exists())
 def test_old_native_agent_is_reported_without_minting_a_dead_link(self):
  self.data['servers']['8']['serve_only']=1;self.write();self.assertEqual(self.status()['state'],'agent_update_required');self.assertFalse((self.path/'mint.json').exists())
  self.data['features']='native_stream_controls,native_admin_preview';self.write();self.assertEqual(self.status()['state'],'ready')
 def test_bad_ids_types_and_containers_do_not_mint(self):
  op=self.client()
  for query in ['id[]=16&type=live','id=16&type[]=live','id=16&type=movie','id=16&type=invalid','id=999&type=live','id=16&type=timeshift&start[]=1&duration=2']:
   result=json.load(op.open(self.base+'/?status=1&'+query));self.assertNotEqual(result['state'],'ready');self.assertNotIn('url',result)
  self.assertFalse((self.path/'mint.json').exists())
 def test_archive_and_vod_token_parameters(self):
  data=json.load(self.client().open(self.base+'/?status=1&id=16&type=timeshift&start=1760000000&duration=60'));self.assertEqual(data['state'],'ready');self.assertIn('/admin/timeshift?',data['url']);self.assertEqual(json.loads((self.path/'mint.json').read_text())['token']['duration'],60)
  self.data['stream']['type']=2;self.data['stream']['target_container']='mp4';self.write();data=json.load(self.client().open(self.base+'/?status=1&id=16&type=movie&container=webm'));self.assertEqual(data['mime'],'video/webm');self.assertEqual(json.loads((self.path/'mint.json').read_text())['token']['container'],'webm')
 def test_html_escapes_name_and_loads_local_assets_without_jquery(self):
  self.data['stream']['stream_display_name']='</script><img src=x onerror=alert(1)>';self.write();body=self.client().open(self.base+'/?id=16&type=live').read().decode()
  self.assertNotIn('</script><img',body);self.assertIn('admin-preview.js?v=',body);self.assertIn('playsinline',body);self.assertNotIn('vendor.min.js',body)
if __name__=='__main__':unittest.main()
