<?php
declare(strict_types=1);

namespace XcVm\Core\Util {
 final class GeoIP {public static function __callStatic(string $method,array $args): never {throw new \RuntimeException('UNEXPECTED_GEOIP_CALL');}}
}
namespace XcVm\Core\Cache {
 final class FileCache {public static function __callStatic(string $method,array $args): never {throw new \RuntimeException('UNEXPECTED_USER_CACHE_WRITE');}}
}
namespace XcVm\Infrastructure\Signal {
 final class SignalQueue {public static function __callStatic(string $method,array $args): never {throw new \RuntimeException('UNEXPECTED_SIGNAL_WRITE');}}
}
namespace XcVm\Domain\Bouquet {
 final class BouquetService {
  public static array $rows=[];public static int $calls=0;
  public static function getAll(): array {self::$calls++;return self::$rows;}
 }
}
namespace {
 if(!function_exists('igbinary_serialize')){function igbinary_serialize(mixed $value): string{return serialize($value);}function igbinary_unserialize(string $value): mixed{return $value===''?false:unserialize($value,['allowed_classes'=>false]);}}
 require dirname(__DIR__).'/panel/src/Infrastructure/Database/DatabaseAware.php';
 require dirname(__DIR__).'/panel/src/Infrastructure/Cache/CacheReader.php';
 require dirname(__DIR__).'/panel/src/Domain/User/UserRepository.php';
 use XcVm\Domain\User\UserRepository;
 use XcVm\Domain\Bouquet\BouquetService;
 $root=sys_get_temp_dir().'/horus-admitted-catalog-'.bin2hex(random_bytes(12));
 if(!mkdir($root,0700))throw new RuntimeException('PRIVATE_TEST_DIRECTORY_REQUIRED');
 $testRootReal=realpath($root);if($testRootReal===false||dirname($testRootReal)!==realpath(sys_get_temp_dir())||!preg_match('/^horus-admitted-catalog-[a-f0-9]{24}$/D',basename($testRootReal)))throw new RuntimeException('PRIVATE_TEST_DIRECTORY_SCOPE');
 define('CACHE_TMP_PATH',$root.'/metadata/');define('LINES_TMP_PATH',$root.'/lines/');mkdir(CACHE_TMP_PATH,0700);mkdir(LINES_TMP_PATH,0700);
 final class CatalogOnlyDb {
  public array $queries=[];
  public array $formats=[['access_output_id'=>1,'output_key'=>'ts'],['access_output_id'=>2,'output_key'=>'m3u8'],['access_output_id'=>3,'output_key'=>'rtmp']];
  public function query(string $sql,mixed ...$arguments): void {$this->queries[]=$sql;if($sql!=='SELECT `access_output_id`, `output_key` FROM `output_formats`;')throw new RuntimeException('UNEXPECTED_NATIVE_QUERY');}
  public function get_rows(): array {return $this->formats;}
 }
 $db=new CatalogOnlyDb();$property=new ReflectionProperty(UserRepository::class,'db');$property->setValue(null,$db);
 $checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('Admitted catalog mismatch: '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;};
 $map=[1=>['streams'=>[101,102],'channels'=>[101],'movies'=>[201],'series'=>[301],'radios'=>[401]],2=>['streams'=>[999],'channels'=>[999],'movies'=>[998],'series'=>[997],'radios'=>[996]]];
 $admitted=['id'=>42,'username'=>'catalog-fixture-user','password'=>'catalog-fixture-password','exp_date'=>2000000000,'enabled'=>1,'admin_enabled'=>1,'max_connections'=>2,'bouquet'=>'[1]','allowed_outputs'=>'[1]','allowed_ips'=>'[" 198.51.100.8 "]','allowed_ua'=>'[" Fixture-UA "]','forced_country'=>'EG','is_isplock'=>0,'isp_desc'=>'source-isp','as_number'=>123,'_master_admission'=>['context_id'=>'server-fixture-context','source_id'=>'7']];
 $broader=array_replace($admitted,['exp_date'=>null,'max_connections'=>0,'bouquet'=>'[1,2]','allowed_outputs'=>'[1,2,3]','allowed_ips'=>'[]','allowed_ua'=>'[]']);
 file_put_contents(LINES_TMP_PATH.'line_i_42',igbinary_serialize($broader));file_put_contents(LINES_TMP_PATH.'line_c_'.UserRepository::credentialKey(false,$admitted['username'],$admitted['password']),'42');
 file_put_contents(CACHE_TMP_PATH.'output_formats',igbinary_serialize($db->formats));file_put_contents(CACHE_TMP_PATH.'category_map',igbinary_serialize([1=>[10,11],2=>[90,91]]));file_put_contents(CACHE_TMP_PATH.'bouquets',igbinary_serialize($map));
 $before=serialize($admitted);$cacheBefore=hash('sha256',file_get_contents(LINES_TMP_PATH.'line_i_42'));
 $rSettings=['enable_cache'=>1,'case_sensitive_line'=>0,'county_override_1st'=>1,'show_isps'=>1,'enable_isp_lock'=>1,'block_svp'=>1];$_SERVER['REMOTE_ADDR']='198.51.100.99';
 try{
  $info=UserRepository::getAdmittedCatalogInfo($admitted,true,$map);
  $check($info['id']===42&&$info['username']===$admitted['username']&&$info['password']===$admitted['password'],'Fresh admitted identity is retained without native login');
  $check($info['exp_date']===2000000000&&$info['max_connections']===2,'A broader same-credential cache cannot replace expiry or connection limits');
  $check($info['bouquet']===[1]&&$info['allowed_outputs']===[1]&&$info['output_formats']===['ts'],'Only the admitted bouquet and output rights are used');
  $check($info['allowed_ips']===['198.51.100.8']&&$info['allowed_ua']===['Fixture-UA'],'Existing IP and user-agent constraints use the normal pure decoding');
  $check($info['channel_ids']===[101,102]&&$info['live_ids']===[101]&&$info['vod_ids']===[201]&&$info['series_ids']===[301]&&$info['radio_ids']===[401],'Catalog IDs aggregate only the admitted bouquet');
  $check($info['category_ids']===[10,11]&&!in_array(90,$info['category_ids'],true),'Broader cached-user categories are never admitted');
  $check($info['_master_admission']===$admitted['_master_admission']&&$info['forced_country']==='EG'&&$info['isp_desc']==='source-isp'&&$info['as_number']===123,'Context and source metadata remain unchanged without GeoIP or signal writes');
  $check(serialize($admitted)===$before&&hash_equals($cacheBefore,hash('sha256',file_get_contents(LINES_TMP_PATH.'line_i_42'))),'Neither the original row nor the poisoned user cache is rewritten');
  $check($db->queries===[]&&BouquetService::$calls===0,'Warm metadata requires no native database lookup');
  $withoutIds=UserRepository::getAdmittedCatalogInfo($admitted);
  $check(!array_key_exists('channel_ids',$withoutIds)&&$withoutIds['category_ids']===[10,11],'Category-only catalogs do not resolve unused channel IDs');
  $empty=UserRepository::getAdmittedCatalogInfo($admitted,true,[]);
  $check($empty['channel_ids']===[]&&$empty['series_ids']===[]&&BouquetService::$calls===0,'An explicit empty bouquet map does not fall back to broader rights');
  $shared=UserRepository::getAdmittedCatalogInfo($admitted,true);
  $check($shared['channel_ids']===[101,102]&&BouquetService::$calls===0,'Shared bouquet metadata is filtered by the admitted row');
  unlink(CACHE_TMP_PATH.'bouquets');BouquetService::$rows=$map;
  $fallback=UserRepository::getAdmittedCatalogInfo($admitted,true);
  $check($fallback['channel_ids']===[101,102]&&BouquetService::$calls===1,'A missing bouquet cache uses only the bounded bouquet metadata resolver');
  unlink(CACHE_TMP_PATH.'output_formats');$cold=UserRepository::getAdmittedCatalogInfo($admitted,true,$map);
  $check($cold['output_formats']===['ts']&&$db->queries===['SELECT `access_output_id`, `output_key` FROM `output_formats`;'],'Cold format metadata performs only its explicit read-only format query');
  $none=array_replace($admitted,['bouquet'=>'[]','allowed_outputs'=>'[]']);$noRights=UserRepository::getAdmittedCatalogInfo($none,true,$map);
  $check($noRights['channel_ids']===[]&&$noRights['category_ids']===[]&&$noRights['output_formats']===[],'Empty admitted rights never inherit the broader cached account');
  $nullExpiry=UserRepository::getAdmittedCatalogInfo(array_replace($admitted,['exp_date'=>null,'max_connections'=>0]),false);
  $check($nullExpiry['exp_date']===null&&$nullExpiry['max_connections']===0,'Explicit lifetime and unlimited connection values are not rewritten');
  unlink(CACHE_TMP_PATH.'category_map');$missingMap=UserRepository::getAdmittedCatalogInfo($admitted,true,$map);
  $check($missingMap['category_ids']===[]&&$missingMap['channel_ids']===[101,102],'Missing category metadata fails closed without changing admitted channels');
  $check(count($db->queries)===1&&serialize($admitted)===$before,'All catalog paths avoid user lookup and native writes');
 }finally{
  $property->setValue(null,null);
  if(realpath($root)!==$testRootReal||is_link($root))throw new RuntimeException('PRIVATE_TEST_CLEANUP_SCOPE');
  foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir($root);
 }
 echo json_encode(['complete'=>true,'admitted_catalog_checks'=>$checks,'network_connections'=>0,'database_connections'=>0,'native_writes'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
}
