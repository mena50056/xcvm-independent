"""Real catalog controller: authentication scope, CSRF, source IDs and exact probe server."""
import pathlib,tempfile,subprocess,socket,time,json,urllib.request,urllib.parse,urllib.error,http.cookiejar,unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
HARNESS=r'''<?php
namespace XcVm\Domain\Server { final class ServerRepository {
 public static function probeSource($id,$url,$ua,$proxy,$cookies,$headers){file_put_contents(__DIR__.'/probe.json',json_encode(compact('id','url','ua','proxy','cookies','headers')));return ['data'=>['streams'=>[['codec_type'=>'video','codec_name'=>'h264','width'=>1280,'height'=>720],['codec_type'=>'audio','codec_name'=>'aac']]]];}
}}
namespace XcVm\Domain\Cluster { final class NodeRegistry {public static function byServer($id){return ['features'=>'native_stream_controls'];}}}
namespace {
session_start();
if(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/signin'){$_SESSION['role']=$_GET['role']??'read';$_SESSION['horus_iptv_csrf']='catalog-fixture-csrf';echo 'ok';exit;}
if(!isset($_SESSION['role'])){http_response_code(401);exit;}
$rPermissions=['is_admin'=>true,'advanced'=>$_SESSION['role']==='add'?['add_stream']:($_SESSION['role']==='edit'?['edit_stream']:['streams'])];
$db=new \stdClass;$rUserInfo=['id'=>9,'member_group_id'=>2];
$rServers=[1=>['enabled'=>1,'server_online'=>true,'server_type'=>0],2=>['enabled'=>1,'server_online'=>true,'server_type'=>0],3=>['enabled'=>1,'server_online'=>false,'server_type'=>0],4=>['enabled'=>1,'server_online'=>true,'server_type'=>1],5=>['enabled'=>1,'server_online'=>true,'server_type'=>0,'serve_only'=>1]];
define('SERVER_ID',1);
define('TMP_PATH',__DIR__.'/cache/');
require AUTH;require BASE;require CATALOG;require CONTROLLER;
$catalog=\XcVm\Domain\Stream\IptvOrgCatalog::app();
if(!$catalog->status()['ready'])$catalog->refresh(static fn($name)=>json_decode(file_get_contents(__DIR__.'/fixture.json'),true)[$name]);
(new \XcVm\Public\Controllers\Admin\Ajax\IptvOrgAjaxController)->index();
}
'''
class Controller(unittest.TestCase):
 @classmethod
 def setUpClass(cls):
  cls.tmp=tempfile.TemporaryDirectory();cls.path=pathlib.Path(cls.tmp.name);code=HARNESS
  for name,file in {'AUTH':'panel/src/Core/Auth/Authorization.php','BASE':'panel/src/Public/Controllers/Admin/Ajax/BaseAjaxController.php','CATALOG':'panel/src/Domain/Stream/IptvOrgCatalog.php','CONTROLLER':'panel/src/Public/Controllers/Admin/Ajax/IptvOrgAjaxController.php'}.items():code=code.replace('require '+name+';','require '+json.dumps(str(ROOT/file))+';')
  (cls.path/'router.php').write_text(code)
  data={'channels':[{'id':'News.eg','name':'News','country':'EG'}],'streams':[{'channel':'News.eg','url':'https://example.org/live.m3u8'}],'feeds':[],'logos':[],'countries':[],'blocklist':[]}
  (cls.path/'fixture.json').write_text(json.dumps(data))
  with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
  cls.base='http://127.0.0.1:'+str(port);cls.log=(cls.path/'php.log').open('wb');cls.process=subprocess.Popen(['php','-S','127.0.0.1:'+str(port),str(cls.path/'router.php')],stdout=cls.log,stderr=cls.log)
  for _ in range(60):
   try:
    with socket.create_connection(('127.0.0.1',port),timeout=.1):break
   except OSError:time.sleep(.05)
 @classmethod
 def tearDownClass(cls):cls.process.terminate();cls.process.wait(timeout=5);cls.log.close();cls.tmp.cleanup()
 def client(self,role=None):
  op=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
  if role:op.open(self.base+'/signin?role='+role).read()
  return op
 def api(self,op,operation,values=None,post=False):
  data=dict(op=operation,**(values or {}));url=self.base+'/?'+('' if post else urllib.parse.urlencode(data));request=urllib.request.Request(url,data=urllib.parse.urlencode(data).encode() if post else None)
  try:
   with op.open(request,timeout=5) as response:return response.status,json.load(response)
  except urllib.error.HTTPError as error:return error.code,json.loads(error.read() or '{}')
 def test_anonymous_and_read_only_are_refused(self):
  self.assertEqual(self.api(self.client(),'status')[0],401)
  self.assertEqual(self.api(self.client('read'),'search')[0],403)
 def test_add_and_edit_roles_can_search_without_stream_writes(self):
  for role in ['add','edit']:
   status,data=self.api(self.client(role),'search',{'q':'news'});self.assertEqual(status,200);self.assertEqual(data['total'],1)
 def test_refresh_and_probe_require_post_and_csrf(self):
  op=self.client('add')
  self.assertEqual(self.api(op,'refresh')[0],405)
  self.assertEqual(self.api(op,'refresh',{},True)[0],403)
  self.assertEqual(self.api(op,'probe',{'csrf':'wrong'},True)[0],403)
 def test_probe_uses_exact_catalog_source_and_explicit_online_server(self):
  op=self.client('edit');source=self.api(op,'channel',{'channel_id':'News.eg'})[1]['sources'][0]
  data={'source_id':source['id'],'csrf':'catalog-fixture-csrf','server_id':2,'user_agent':'Fixture Agent','headers':'Referer: https://example.org/','proxy':'http://proxy.example.org:8080','cookies':'fixture=ok'}
  code,result=self.api(op,'probe',data,True);self.assertEqual(code,200);self.assertEqual(result['probe']['server_id'],2);self.assertEqual(result['probe']['video']['width'],1280)
  call=json.loads((self.path/'probe.json').read_text());self.assertEqual(call['id'],2);self.assertEqual(call['url'],source['url']);self.assertEqual(call['ua'],'Fixture Agent');self.assertEqual(call['headers'],data['headers']);self.assertEqual(call['proxy'],data['proxy']);self.assertEqual(call['cookies'],'fixture=ok')
  for server in ['',3,4,999]:
   other=self.client('edit');self.assertEqual(self.api(other,'probe',dict(data,server_id=server),True)[0],400)
 def test_probe_refuses_unknown_source_instead_of_arbitrary_posted_url(self):
  data={'csrf':'catalog-fixture-csrf','server_id':1,'source_id':'0'*64,'url':'http://127.0.0.1/'}
  code,result=self.api(self.client('add'),'probe',data,True);self.assertEqual(code,400);self.assertEqual(result['error'],'SOURCE_NOT_FOUND')
 def test_old_native_agent_reports_required_update(self):
  code,result=self.api(self.client('edit'),'probe',{'csrf':'catalog-fixture-csrf','server_id':5},True);self.assertEqual(code,409);self.assertEqual(result['error'],'AGENT_UPDATE_REQUIRED')
if __name__=='__main__':unittest.main()
