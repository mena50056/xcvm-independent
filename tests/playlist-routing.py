"""Real runtime route dispatch and proxy enforcement, with isolated admission doubles."""
import json,pathlib,socket,subprocess,tempfile,time,unittest,urllib.request,urllib.error,shutil
ROOT=pathlib.Path(__file__).resolve().parents[1]
class Routes(unittest.TestCase):
 @classmethod
 def setUpClass(cls):
  cls.tmp=tempfile.TemporaryDirectory();root=pathlib.Path(cls.tmp.name);cls.root=root
  shutil.copyfile(ROOT/'runtime/router.php',root/'router.php');shutil.copyfile(ROOT/'runtime/ProxyPeer.php',root/'ProxyPeer.php')
  (root/'bootstrap.php').write_text('<?php define("MAIN_HOME",__DIR__."/app/");')
  (root/'app/vendor').mkdir(parents=True);(root/'app/Public/stream').mkdir(parents=True)
  (root/'app/vendor/autoload.php').write_text(r'''<?php
namespace XcVm\Core\Config {class ConstantsInitializer {public static function init($path){}}class ConfigReader{public static function get($key){return 1;}}}
namespace XcVm\Core\Cache {class FileCache{public static function getCache($key){return match($key){'proxy_servers'=>['192.0.2.2'=>['server_type'=>1,'enabled'=>1,'parent_id'=>[1]]],'servers'=>[1=>['enable_proxy'=>1]],'settings'=>['restreamer_bypass_proxy'=>0],default=>[]};}}}
''')
  (root/'app/Public/stream/index.php').write_text('<?php header("Content-Type: application/json");echo json_encode(["handler"=>$_SERVER["XC_STREAM"],"token"=>$_GET["token"]??null]);')
  (root/'app/Public/index.php').write_text('<?php http_response_code(404);echo "not-found";')
  with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
  cls.url=f'http://127.0.0.1:{port}';cls.process=subprocess.Popen(['php','-S',f'127.0.0.1:{port}',str(root/'router.php')],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  for _ in range(50):
   try:urllib.request.urlopen(cls.url+'/horus_xc/test').close()
   except urllib.error.HTTPError:break
   except OSError:time.sleep(.1)
 @classmethod
 def tearDownClass(cls):cls.process.terminate();cls.process.wait();cls.tmp.cleanup()
 def request(self,path,proxy=True):
  headers={'X-Real-IP':'192.0.2.2','X-Forwarded-For':'198.51.100.7'} if proxy else {'X-IP':'192.0.2.2'}
  try:response=urllib.request.urlopen(urllib.request.Request(self.url+path,headers=headers),timeout=5)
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
if __name__=='__main__':unittest.main()
