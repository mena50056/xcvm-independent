"""Real runtime route dispatch and proxy enforcement, with isolated admission doubles."""
import hashlib,json,os,pathlib,socket,subprocess,tempfile,time,unittest,urllib.request,urllib.error,shutil
ROOT=pathlib.Path(__file__).resolve().parents[1]
class Routes(unittest.TestCase):
 @classmethod
 def setUpClass(cls):
  cls.tmp=tempfile.TemporaryDirectory();root=pathlib.Path(cls.tmp.name);cls.root=root
  shutil.copyfile(ROOT/'runtime/router.php',root/'router.php');shutil.copyfile(ROOT/'runtime/ProxyPeer.php',root/'ProxyPeer.php')
  shutil.copyfile(ROOT/'runtime/ActivationPublicListener.php',root/'ActivationPublicListener.php')
  shutil.copyfile(ROOT/'runtime/ManagementMode.php',root/'ManagementMode.php');shutil.copyfile(ROOT/'runtime/ConnectProtocol.php',root/'ConnectProtocol.php')
  cls.state=root/'state';cls.state.mkdir(mode=0o700);cls.management=cls.state/'management.json'
  cls.management.write_text(json.dumps({'mode':'hosted','ui_origin':'https://offline-ui.invalid'}));cls.management.chmod(0o600)
  (root/'config').mkdir(mode=0o700)
  (root/'bootstrap.php').write_text('<?php define("MAIN_HOME",__DIR__."/app/");define("CONFIG_PATH",__DIR__."/config/");')
  (root/'app/vendor').mkdir(parents=True);(root/'app/Public/stream').mkdir(parents=True)
  (root/'app/vendor/autoload.php').write_text(r'''<?php
namespace XcVm\Core\Config {class ConstantsInitializer {public static function init($path){}}class ConfigReader{public static function get($key){return 1;}}}
namespace XcVm\Core\Cache {class FileCache{public static function getCache($key){return match($key){'proxy_servers'=>['192.0.2.2'=>['server_type'=>1,'enabled'=>1,'parent_id'=>[1]]],'servers'=>[1=>['enable_proxy'=>1]],'settings'=>['restreamer_bypass_proxy'=>0],default=>[]};}}}
''')
  (root/'app/Public/stream/index.php').write_text(r'''<?php
if(isset($_GET['type'])) {
 if(!in_array($_GET['username']??'', ['viewer','viewer name','viewer%20name'],true)||($_GET['password']??'')!=='private') {http_response_code(401);echo '<html><body>Unauthorized</body></html>';return;}
 header('Content-Type: application/json');echo json_encode(['handler'=>$_SERVER['XC_STREAM'],'type'=>$_GET['type'],'username'=>$_GET['username'],'password'=>$_GET['password'],'stream'=>$_GET['stream'],'extension'=>$_GET['extension'],'query_token_present'=>isset($_GET['token']),'query_utc_present'=>isset($_GET['utc']),'range'=>$_SERVER['HTTP_RANGE']??null]);return;
}
header('Content-Type: application/json');echo json_encode(['handler'=>$_SERVER['XC_STREAM'],'token'=>$_GET['token']??null]);
''')
  (root/'app/Public/index.php').write_text(r'''<?php
if(($_SERVER['XC_SCOPE']??'')==='api'&&in_array($_SERVER['XC_API']??'', ['player_api','playlist'],true)) {
 header('Content-Type: application/json');
 if(($_GET['username']??null)!=='viewer'||($_GET['password']??null)!=='private') {http_response_code(401);echo json_encode(['user_info'=>['auth'=>0]]);return;}
 echo json_encode(['scope'=>$_SERVER['XC_SCOPE'],'handler'=>$_SERVER['XC_API'],'action'=>$_GET['action']??null,'category_id'=>$_GET['category_id']??null,'body_sha256'=>hash('sha256',file_get_contents('php://input'))]);return;
}
http_response_code(404);echo 'not-found';
''')
  with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
  cls.url=f'http://127.0.0.1:{port}';cls.process=subprocess.Popen(['php','-S',f'127.0.0.1:{port}',str(root/'router.php')],env=dict(os.environ,XCVM_LAB_STATE=str(cls.state)),stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  for _ in range(50):
   try:urllib.request.urlopen(cls.url+'/horus_xc/test').close()
   except urllib.error.HTTPError:break
   except OSError:time.sleep(.1)
 @classmethod
 def tearDownClass(cls):cls.process.terminate();cls.process.wait();cls.tmp.cleanup()
 def request(self,path,proxy=True,data=None,extra_headers=None):
  headers={'X-Real-IP':'192.0.2.2','X-Forwarded-For':'198.51.100.7'} if proxy else {'X-IP':'192.0.2.2'}
  headers.update(extra_headers or {})
  try:response=urllib.request.urlopen(urllib.request.Request(self.url+path,data=data,headers=headers),timeout=5)
  except urllib.error.HTTPError as error:response=error
  with response:return response.status,response.read().decode()
 def test_encrypted_entries_dispatch_to_admission_instead_of_direct_media(self):
  for suffix in ['', '.ts','.m3u8','.mp4','.mkv']:
   status,body=self.request('/play/opaque-signed'+suffix)
   self.assertEqual(status,200);self.assertEqual(json.loads(body),{'handler':'auth','token':'opaque-signed'+suffix})
 def test_path_token_cannot_be_replaced_by_query_and_remains_encoded_until_extracted(self):
  self.assertEqual(json.loads(self.request('/play/opaque%2Dsigned.ts?token=other')[1])['token'],'opaque-signed.ts')
 def test_direct_and_spoofed_proxy_requests_fail_closed(self):
  for suffix in ['', '.ts','.m3u8']:
   status,body=self.request('/play/opaque-signed'+suffix,proxy=False);self.assertEqual(status,403);self.assertIn('Proxy access required',body)
 def test_other_token_routes_keep_existing_handlers(self):
  for route,handler in [('auth','live'),('hls','segment'),('key','key')]:self.assertEqual(json.loads(self.request('/'+route+'/opaque')[1])['handler'],handler)
 def test_vod_admission_redirect_reaches_vod_without_a_management_session(self):
  for suffix in ['', '.mp4', '.mkv']:
   with self.subTest(suffix=suffix):
    status,body=self.request('/vauth/opaque-signed'+suffix)
    self.assertEqual(status,200)
    self.assertEqual(json.loads(body),{'handler':'vod','token':'opaque-signed'+suffix})
 def test_vod_path_token_is_authoritative_and_decoded_once(self):
  status,body=self.request('/vauth/opaque%2Dsigned.mkv?token=other')
  self.assertEqual(status,200)
  self.assertEqual(json.loads(body),{'handler':'vod','token':'opaque-signed.mkv'})
  self.assertEqual(json.loads(self.request('/vauth/opaque%252Dsigned.mkv')[1])['token'],'opaque%2Dsigned.mkv')
 def test_cdn_style_vod_route_keeps_its_separate_signed_query_token(self):
  for extension in ['mp4','mkv']:
   with self.subTest(extension=extension):
    status,body=self.request('/vauth/53.'+extension+'?token=opaque%2Bsigned%2Ftoken')
    self.assertEqual(status,200)
    self.assertEqual(json.loads(body),{'handler':'vod','token':'opaque+signed/token'})
 def test_vod_tokens_cannot_bypass_the_required_proxy(self):
  for path in ['/vauth/opaque-signed.mkv','/vauth/53.mkv?token=opaque']:
   with self.subTest(path=path):
    status,body=self.request(path,proxy=False)
    self.assertEqual(status,403)
    self.assertIn('Proxy access required',body)
 def test_web_player_movie_and_episode_paths_enter_subscriber_admission(self):
  for kind in ['movie','series']:
   for extension in ['mp4','mkv','m4v','avi','ts','MP4']:
    with self.subTest(kind=kind,extension=extension):
     status,body=self.request('/'+kind+'/viewer/private/53.'+extension)
     self.assertEqual(status,200)
     self.assertEqual(json.loads(body),{'handler':'auth','type':kind,'username':'viewer','password':'private','stream':'53','extension':extension.lower(),'query_token_present':False,'query_utc_present':False,'range':None})
 def test_vod_path_owns_fields_over_scalar_array_and_json_query_alternatives(self):
  query='?username[]=other&password=wrong&type=live&stream[]=999&extension=ts&token[]=other&utc=1'
  for kind in ['movie','series']:
   for data in [None,b'{"username":"other","password":"wrong","type":"live","stream":999}']:
    with self.subTest(kind=kind,json_body=data is not None):
     status,body=self.request('/'+kind+'/viewer/private/53.mkv'+query,data=data,extra_headers={'Content-Type':'application/json'})
     self.assertEqual(status,200)
     actual=json.loads(body)
     self.assertEqual([actual[k] for k in ['handler','type','username','password','stream','extension']],['auth',kind,'viewer','private','53','mkv'])
     self.assertFalse(actual['query_token_present']);self.assertFalse(actual['query_utc_present'])
 def test_vod_credentials_are_decoded_once_and_range_is_forwarded(self):
  for encoded,expected in [('viewer%20name','viewer name'),('viewer%2520name','viewer%20name')]:
   status,body=self.request('/movie/'+encoded+'/private/53.mp4',extra_headers={'Range':'bytes=1048576-1052671'})
   self.assertEqual(status,200);actual=json.loads(body)
   self.assertEqual(actual['username'],expected);self.assertEqual(actual['range'],'bytes=1048576-1052671')
 def test_friendly_vod_still_rejects_invalid_subscriber_credentials(self):
  for kind in ['movie','series']:
   status,body=self.request('/'+kind+'/viewer/wrong/53.mkv')
   self.assertEqual(status,401);self.assertIn('Unauthorized',body)
 def test_friendly_vod_cannot_bypass_required_proxy_with_spoofed_headers(self):
  for kind in ['movie','series']:
   status,body=self.request('/'+kind+'/viewer/private/53.mkv',proxy=False)
   self.assertEqual(status,403);self.assertIn('Proxy access required',body)
 def test_malformed_vod_paths_never_reach_media_or_management_handlers(self):
  paths=['/movie','/series/','/movie/viewer/private/0.mkv','/movie/viewer/private/01.mkv','/movie/viewer/private/2147483648.mkv',
         '/movie/viewer/private/53.mkv/extra','/movie/viewer/private/53.%2e%2e','/movie/viewer/private/53.123456789',
         '/movie/viewer%2Fother/private/53.mkv','/series/viewer/private%5Cother/53.mp4','/movie/%2e%2e/private/53.mkv',
         '/series/viewer/%00private/53.mp4','/movie/viewer/private/%2e%2e.mkv','/series/viewer/private/53.mp4%0a']
  for path in paths:
   with self.subTest(path=path):
    status,body=self.request(path)
    self.assertEqual(status,400);self.assertIn('Invalid playback path',body)
 def test_subscriber_player_api_dispatches_before_offline_hosted_management(self):
  status,body=self.request('/player_api.php?username=viewer&password=private&action=get_series&category_id=316')
  self.assertEqual(status,200);actual=json.loads(body)
  self.assertEqual([actual[k] for k in ['scope','handler','action','category_id']],['api','player_api','get_series','316'])
  status,body=self.request('/horus_xc/login')
  self.assertEqual(status,404);self.assertEqual(json.loads(body)['error'],'MANAGEMENT_REMOTE_ONLY')
 def test_player_api_keeps_query_values_and_raw_body_for_existing_normalizer(self):
  raw=b'{"username":"other","password":"wrong","action":"get_vod_streams"}'
  status,body=self.request('/player_api.php?username=viewer&password=private&action=get_series&category_id=316&XC_SCOPE=admin&XC_API=playlist',data=raw,extra_headers={'Content-Type':'application/json'})
  self.assertEqual(status,200);actual=json.loads(body)
  self.assertEqual([actual[k] for k in ['scope','handler','action','category_id']],['api','player_api','get_series','316'])
  self.assertEqual(actual['body_sha256'],hashlib.sha256(raw).hexdigest())
 def test_player_api_still_enters_existing_subscriber_rejection(self):
  for query in ['', '?username=viewer&password=wrong', '?username[]=viewer&password=private', '?token=opaque-signed&action=get_live_categories']:
   with self.subTest(query=query):
    status,body=self.request('/player_api.php'+query)
    self.assertEqual(status,401);self.assertEqual(json.loads(body),{'user_info':{'auth':0}})
 def test_only_exact_player_api_path_is_exposed_on_hosted_main(self):
  for path in ['/player_api.php/','/player_api.php/extra','/PLAYER_API.php','/player_api%2ephp','/panel_api.php']:
   with self.subTest(path=path):
    status,body=self.request(path+'?username=viewer&password=private')
    self.assertEqual(status,404);self.assertEqual(json.loads(body)['error'],'MANAGEMENT_REMOTE_ONLY')
 def test_unavailable_management_configuration_does_not_block_subscriber_routes(self):
  original=self.management.read_bytes();self.management.write_text('invalid management JSON')
  try:
   status,body=self.request('/player_api.php?username=viewer&password=private&action=get_live_categories')
   self.assertEqual(status,200);self.assertEqual(json.loads(body)['handler'],'player_api')
   status,body=self.request('/get.php?username=viewer&password=private&type=m3u')
   self.assertEqual(status,200);self.assertEqual(json.loads(body)['handler'],'playlist')
   status,body=self.request('/movie/viewer/private/53.mkv')
   self.assertEqual(status,200);self.assertEqual(json.loads(body)['handler'],'auth')
   status,body=self.request('/horus_xc/login')
   self.assertEqual(status,503);self.assertEqual(json.loads(body)['error'],'MANAGEMENT_CONFIG_UNAVAILABLE')
  finally:self.management.write_bytes(original)
if __name__=='__main__':unittest.main()
