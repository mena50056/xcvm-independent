<?php
declare(strict_types=1);
namespace XcVm\Core\Auth { final class ApiTokens {public static bool $allowed=true;public static ?array $actions=null;public static function allows(string $action):bool{return self::$allowed&&(self::$actions===null||in_array($action,self::$actions,true));}} }
namespace XcVm\Core\Config {
 final class SettingsManager {public static function getAll():array{return [];}}
 final class Maintenance {public static bool $active=false;public static function active(array $settings):bool{return self::$active;}}
}
namespace XcVm\Domain\User {final class ResellerAPI {public static array $rUserInfo=['id'=>2,'username'=>'fixture','member_group_id'=>2,'password'=>'DO-NOT-RETURN','api_key'=>'DO-NOT-RETURN'];public static array $rPermissions=['create_line'=>true];}}
namespace XcVm\Public\Controllers\Api {
 final class ResellerAPIWrapper {
  public static $db,$rKey;public static bool $authenticated=true;
  public static function createSession():bool{return self::$authenticated;}
  public static function getPackages():array{return ['status'=>'STATUS_SUCCESS','data'=>[['id'=>9,'official_credits'=>'1.2500']]];}
 }
}
namespace XcVm\Domain\User {
 final class ImportedResellerApi {
  public static int $issues=0;public static string $failure='';
  public function __construct(object $db,array $packages){if(self::$failure!=='')throw new \RuntimeException(self::$failure);}
  public function capabilities():array{return ['issue_codes'=>true,'renew'=>false];}
  public function packages(array $actor):array{return [['id'=>9,'cost'=>'1.2500']];}
  public function listCodes(array $actor,array $filters):array{return ['items'=>[],'page'=>$filters['page']];}
  public function issueCodes(array $actor,int $package,int $quantity,string $key,bool $trial):array{self::$issues++;return ['quantity'=>$quantity,'items'=>[]];}
 }
}
namespace {
require dirname(__DIR__).'/runtime/ResellerApiListener.php';
require dirname(__DIR__).'/panel/src/Public/Controllers/Api/ResellerIntegrationController.php';
use XcVm\Public\Controllers\Api\{ResellerIntegrationController,ResellerAPIWrapper};
use XcVm\Domain\User\ImportedResellerApi;
use XcVm\Core\Auth\ApiTokens;
$count=0;function check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException($label);$count++;}
$token='xct_'.str_repeat('a',40);$controller=new ResellerIntegrationController();
$pdo=new PDO('sqlite::memory:');$pdo->exec("CREATE TABLE users(id INTEGER,credits TEXT);INSERT INTO users VALUES(2,'123456789012.3456')");$GLOBALS['db']=(object)['dbh'=>$pdo];
$server=['REQUEST_URI'=>'/api/reseller/v1','REQUEST_METHOD'=>'POST','CONTENT_TYPE'=>'application/json','HORUS_ACTIVATION_PUBLIC_SCHEME'=>'https',
 'REMOTE_ADDR'=>'192.0.2.5','HTTP_AUTHORIZATION'=>'Bearer '.$token,'HTTP_IDEMPOTENCY_KEY'=>'owned-request-0001'];
$reads=0;$dispatches=0;$dispatch=static function(array $request)use(&$dispatches,$controller):array{$dispatches++;return $controller->index($request);};
$call=static function(string $body,array $changes=[])use($server,$dispatch,&$reads):?array{return HorusResellerApiListener::route(array_replace($server,$changes),static function()use($body,&$reads):string{$reads++;return $body;},$dispatch);};
$decode=static fn(array $answer):array=>json_decode($answer['body'],true,16,JSON_THROW_ON_ERROR);
foreach(['/api/active','/api/reseller/v1/extra','/play/owned.ts','/horus_xc/login'] as $path){$before=$reads;check($call('{"action":"me"}',['REQUEST_URI'=>$path])===null&&$reads===$before,'Unmatched route never reads body or enters API');}
check($call('{"action":"me"}',['HORUS_ACTIVATION_PUBLIC_SCHEME'=>'http'])['status']===403,'Plain HTTP refused');
check($call('{"action":"me"}',['HTTP_AUTHORIZATION'=>'','HTTP_COOKIE'=>'PHPSESSID=synthetic'])['status']===401,'Browser session cookie never authenticates');
check($call('{"action":"me"}',['HTTP_AUTHORIZATION'=>'Bearer legacy-key'])['status']===401,'Legacy keys cannot authenticate modern API');
check($call('{"action":"me"}',['HTTP_X_API_KEY'=>$token])['status']===400,'Conflicting credential header refused');
check($call('{"action":"me"}',['REDIRECT_HTTP_AUTHORIZATION'=>'Bearer xct_'.str_repeat('b',40)])['status']===400,'Conflicting authorization producers refused');
foreach(['{"action":"me","action":"issue_codes"}','{"action":"me","act\\u0069on":"issue_codes"}','[]','{"0":"unexpected","action":"me"}','{"action":"codes","owner_id":9}',
 '{"action":"me","api_key":"synthetic"}','{"action":"codes","page":true}','{"action":"codes","page":1.5}','{"action":"codes","search":{}}',
 '{"action":"issue_codes","package_id":9,"quantity":101}','{"action":"issue_codes","package_id":9,"trial":"1"}',
 '{"action":"issue_codes","package_id":9,"context_id":"forbidden"}','{"action":"mysql_query"}'] as $body){check($call($body)['status']===400,'Malformed ambiguous or unapproved input refused');}
check($call('{"action":"me"}',['QUERY_STRING'=>'api_key='.$token])['status']===400,'Query credential refused');
check($call('{"action":"me"}',['CONTENT_TYPE'=>'application/x-www-form-urlencoded'])['status']===415,'Form credentials/payload not accepted');
$before=$reads;check($call('',['CONTENT_LENGTH'=>'32769'])['status']===413&&$before===$reads,'Declared oversize refused before body read');
check($call(str_repeat('x',32769))['status']===413,'Streamed oversize refused');
check($call('',['REQUEST_METHOD'=>'DELETE'])['status']===405,'Unsupported method refused');
check($call('',['REQUEST_METHOD'=>'GET','QUERY_STRING'=>'action=issue_codes&package_id=9'])['status']===405,'GET cannot issue stock');
check($call('',['REQUEST_METHOD'=>'GET','QUERY_STRING'=>'action=codes&page=1&page=2'])['status']===400,'Duplicate query fields refused');
$answer=$call('',['REQUEST_METHOD'=>'GET','QUERY_STRING'=>'action=codes&page=2&per_page=10&status=stock']);check($answer['status']===200&&$decode($answer)['data']['page']===2,'Bounded GET read accepted');
$answer=$call('{"action":"me"}');$public=$decode($answer);check($answer['status']===200&&$public['data']['credits']==='123456789012.3456'&&!str_contains($answer['body'],'DO-NOT-RETURN'),'Me uses exact decimal text and no account secrets');
ResellerAPIWrapper::$authenticated=false;check($call('{"action":"issue_codes","package_id":9}')['status']===401&&ImportedResellerApi::$issues===0,'Invalid actor never issues');ResellerAPIWrapper::$authenticated=true;
ApiTokens::$allowed=false;check($call('{"action":"issue_codes","package_id":9}')['status']===403&&ImportedResellerApi::$issues===0,'Read-only scope never issues');ApiTokens::$allowed=true;
ApiTokens::$actions=['user_info'];$answer=$call('{"action":"capabilities"}');check($answer['status']===200&&$decode($answer)['data']['issue_codes']===false,'Read-only capabilities do not advertise issuance');ApiTokens::$actions=null;
foreach(['BACKEND_UNAVAILABLE'=>503,'INDEX_NOT_READY'=>503,'PACKAGE_NOT_ALLOWED'=>403,'IDEMPOTENCY_CONFLICT'=>409,'INSUFFICIENT_CREDITS'=>409,'SOURCE_INTEGRITY_REVIEW'=>409,'PRIVATE_SQL_AND_KEY_MUST_NOT_LEAK'=>500] as $code=>$status){
 ImportedResellerApi::$failure=$code;$answer=$call('{"action":"packages"}');check($answer['status']===$status,'Service error maps to explicit HTTP status');
 check(!str_contains($answer['body'],'PRIVATE_SQL_AND_KEY_MUST_NOT_LEAK'),'Unexpected exception content stays private');
}ImportedResellerApi::$failure='';
$answer=$call('{"action":"issue_codes","package_id":9,"quantity":2}');check($answer['status']===200&&ImportedResellerApi::$issues===1,'Only explicit issue action reaches stock service');
check($answer['headers']['Cache-Control']==='no-store','API response never cached');
echo 'PASS reseller integration entry/controller: '.$count." checks; synthetic only\n";
}
