<?php
declare(strict_types=1);
namespace XcVm\Core\Config { final class DomainResolver {public static function resolve(int $id):string{return 'https://main.example.invalid';}} }
namespace XcVm\Domain\Line {
    final class ActiveCodeService {
        public static int $checks=0,$activations=0;
        public static function checkCode(string $code):array{self::$checks++;return ['status'=>'SUCCESS','valid'=>true,'code'=>$code,'max_connections'=>2];}
        public static function activateCode(string $code,array $device):array{self::$activations++;return ['status'=>'ERROR','message'=>'synthetic'];}
    }
}
namespace {
use XcVm\Domain\Activation\{ActivationProfiles,ActivationScope,ActivationRelayProtocol,ActivationDispatcher,NativeClientEngine};
use XcVm\Domain\Server\ProxyKey;
use XcVm\Domain\Line\ActiveCodeService;
foreach(['Core/Util/AtomicFile','Domain/Server/ProxyKey','Domain/Activation/ActivationProfiles','Domain/Activation/ActivationScope','Domain/Activation/NativeClientEngine','Domain/Activation/ActivationRelayProtocol','Domain/Activation/ActivationDispatcher','Domain/Activation/ActivationMain'] as $file)require dirname(__DIR__).'/panel/src/'.$file.'.php';
$count=0;function ok(bool $value,string $label):void{global $count;if(!$value)throw new RuntimeException($label);$count++;echo 'PASS '.$label.PHP_EOL;}
function reject(callable $call,string $label):void{try{$call();}catch(Throwable){ok(true,$label);return;}throw new RuntimeException($label);}
$directory=sys_get_temp_dir().'/activation-services-'.bin2hex(random_bytes(6));mkdir($directory,0700);
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE servers(id INTEGER PRIMARY KEY,server_name TEXT,server_ip TEXT,is_main INTEGER,server_type INTEGER); CREATE TABLE activation_code_groups(id INTEGER PRIMARY KEY,name TEXT,owner_id INTEGER); CREATE TABLE activation_codes(id INTEGER PRIMARY KEY,activation_code TEXT,group_id INTEGER,created_by INTEGER,subscriber_id INTEGER); CREATE TABLE lines(id INTEGER PRIMARY KEY,member_id INTEGER,is_activecode INTEGER,is_mag INTEGER,is_e2 INTEGER); CREATE TABLE horus_master_activation_contexts(context_id TEXT,enabled INTEGER,source_namespace TEXT,import_scope TEXT)');
$pdo->exec("INSERT INTO servers VALUES(1,'MAIN','192.0.2.1',1,0),(2,'LB','192.0.2.2',0,0); INSERT INTO activation_code_groups VALUES(1,'First',7),(2,'Second',8); INSERT INTO lines VALUES(1,7,1,0,0),(2,8,1,0,0),(3,7,1,0,0),(4,99,1,0,0); INSERT INTO activation_codes VALUES(1,'0012345678',1,7,1),(2,'0012345679',2,8,2),(3,'OLDALIAS1',NULL,7,3),(4,'BADOWNER1',1,7,4)");
$pdo->exec("ALTER TABLE servers ADD COLUMN domain_name TEXT; UPDATE servers SET domain_name='main.original.invalid,https://main-alias.original.invalid' WHERE id=1");
$GLOBALS['db']=(object)['dbh'=>$pdo];$profiles=new ActivationProfiles($pdo,$directory);
$route=['name'=>'REST','host'=>'activation.example.invalid','port'=>8444,'path'=>'/device/activate','backend'=>'native_rest','scope'=>'all','enabled'=>true];
$node=$profiles->save(0,['name'=>'Activation node','server_id'=>2,'server_ip'=>'192.0.2.2','routes'=>[$route]],'',['id'=>1]);
ok(!$node['enabled']&&!$node['ready']&&$node['config_version']===1,'New activation capability is disabled and unacknowledged');
$registryBefore=file_get_contents($directory.'/registry.json');
reject(fn()=>$profiles->save(0,['name'=>'Must not shadow MAIN','server_id'=>1,'server_ip'=>'192.0.2.1','enabled'=>false,'routes'=>[array_replace($route,['host'=>'192.0.2.1','path'=>'/api/active','enabled'=>false])]],''),'Even disabled MAIN profiles cannot shadow the original IP activation route');
ok(file_get_contents($directory.'/registry.json')===$registryBefore,'A reserved disabled route leaves the registry byte-for-byte unchanged');
foreach(['main.original.invalid','main-alias.original.invalid'] as $host)reject(fn()=>$profiles->save(0,['name'=>'Must not shadow MAIN domain','server_id'=>1,'server_ip'=>'192.0.2.1','routes'=>[array_replace($route,['host'=>$host,'path'=>'/api/login','enabled'=>false])]],''),'Disabled routes cannot shadow a configured MAIN domain or alias');
ok(ActivationProfiles::host('2001:0db8:0:0::1')==='2001:db8::1','IPv6 route authorities have the same canonical form as edge transport');
define('CONFIG_PATH',$directory.'/unregistered-config/');$bodyReads=0;$unregistered=\XcVm\Domain\Activation\ActivationMain::tryHandle(['HTTP_HOST'=>'unregistered.invalid','SERVER_PORT'=>443,'HTTPS'=>'on','REQUEST_URI'=>'/api/active'],static function()use(&$bodyReads):string{$bodyReads++;return 'must-not-read';});
ok($unregistered===null&&$bodyReads===0,'Unregistered routes preserve the original request body and default routing');
ok(\XcVm\Domain\Activation\ActivationMain::serveRelay(['REQUEST_METHOD'=>'POST','HTTPS'=>'off'],'{}')['status']===403,'Unsigned transport scheme headers never replace required public HTTPS');
ok($profiles->wire($node['id'])['https_ports']===[8444]&&$profiles->wire($node['id'])['routes']===[],'Disabled install retains declared ports but publishes no active route');
reject(fn()=>$profiles->save($node['id'],['enabled'=>true],'stale'),'CAS rejects stale administrator edits');
$node=$profiles->save($node['id'],['enabled'=>true],$node['revision']);$matched=$profiles->match('activation.example.invalid',8444,'/device/activate',$node['id']);ok($matched!==null,'Exact registered node host port and path match');
ok($profiles->match('other.invalid',8444,'/device/activate',$node['id'])===null&&$profiles->match('activation.example.invalid',443,'/device/activate',$node['id'])===null&&$profiles->match('activation.example.invalid',8444,'/device/activate/')===null,'Unknown host port and path never inherit another listener');
$wire=$profiles->wire($node['id']);ok(!str_contains(json_encode($wire),'backend')&&!str_contains(json_encode($wire),'group_ids')&&!str_contains(json_encode($wire),'key_ref'),'Edge wire contains no backend credentials or subscriber scope');
foreach([['scope'=>'groups','group_ids'=>[]],['scope'=>'groups','group_ids'=>['1']],['host'=>'x.invalid; return 200'],['path'=>'/cluster/v1/hello'],['path'=>'/../admin'],['backend'=>'automatic'],['scope'=>'all','group_ids'=>[1]]] as $bad)reject(fn()=>ActivationProfiles::route(array_replace($route,$bad)),'Invalid or ambiguous route policy is rejected');
$selected=ActivationProfiles::route(array_replace($route,['scope'=>'groups','group_ids'=>[1]]));$scope=new ActivationScope($pdo,$selected);
$before=serialize($pdo->query('SELECT * FROM activation_codes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
$answer=NativeClientEngine::run(['action'=>'check','code'=>'0012345678'],$scope);ok($answer['payload']['valid']&&ActiveCodeService::$checks===1,'Allowed native group can check a current eligible code');
foreach(['0012345679','OLDALIAS1','BADOWNER1'] as $denied)foreach(['check','auth'] as $action){$a=NativeClientEngine::run(['action'=>$action,'code'=>$denied,'mac'=>'027172737475','device_id'=>'synthetic'],$scope);ok(($a['payload']['error_code']??'')==='INVALID_CODE','Wrong group ungrouped alias and invalid owner cannot enter check or activation');}
ok(ActiveCodeService::$activations===0&&ActiveCodeService::$checks===1&&hash_equals(hash('sha256',$before),hash('sha256',serialize($pdo->query('SELECT * FROM activation_codes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)))),'Scope refusals execute no activation and preserve all stored code bytes');
$allScope=new ActivationScope($pdo,ActivationProfiles::route($route));ok(NativeClientEngine::run(['action'=>'check','code'=>'OLDALIAS1'],$allScope)['payload']['error_code']==='INVALID_CODE','ALL native groups never means preserved ungrouped aliases');
foreach(['{"action":"check","action":"auth","code":"0012345678"}','{"code":12345678}','{"code":"0012345678","api_key":"forbidden"}'] as $body)reject(fn()=>ActivationDispatcher::nativeData([],'application/json',$body),'Malformed duplicate typed and management client JSON is refused');
$enrollment=$profiles->enrollment($node['id'],['main_url'=>'https://main.example.invalid']);$key=hex2bin($enrollment['key']);ok(strlen($key)===32&&!str_contains(json_encode($profiles->list()),$enrollment['key']),'Activation-only secret is emitted only by private enrollment');
ok($profiles->enrollment($node['id'])['main_url']==='https://main.original.invalid','Control-plane enrollment resolves the fixed MAIN authority rather than a playback proxy or request Host');
$nonces=[];$claim=static function($who,$nonce,$stamp)use(&$nonces):bool{$key=$who.bin2hex($nonce);if(isset($nonces[$key]))return false;$nonces[$key]=true;return true;};
$dispatches=0;$dispatch=static function($m,$r,$body)use(&$dispatches):array{$dispatches++;return ['status'=>200,'headers'=>['Content-Type'=>'application/json'],'body'=>'{"status":"SYNTHETIC"}'];};
$request=['schema'=>1,'purpose'=>'activation-relay-v1','operation'=>'relay','node_id'=>$node['id'],'generation'=>$node['generation'],'revision'=>$node['revision'],'route_id'=>$node['routes'][0]['id'],'host'=>$route['host'],'port'=>8444,'path'=>$route['path'],'method'=>'POST','client_ip'=>'198.51.100.22','user_agent'=>'SyntheticClient','content_type'=>'application/json','query'=>'','body_base64'=>base64_encode('{"action":"check","code":"0012345678"}')];
$send=static function(array $r,?string $forcedNonce=null)use($profiles,$key,$claim,$dispatch):array{$body=json_encode($r,JSON_THROW_ON_ERROR);$nonce=$forcedNonce??bin2hex(random_bytes(16));$stamp=(int)round(microtime(true)*1000);$server=['REQUEST_METHOD'=>'POST','CONTENT_TYPE'=>'application/json','HTTP_X_HORUS_ACTIVATION_NODE'=>(string)$r['node_id'],'HTTP_X_HORUS_ACTIVATION_AUTH'=>ProxyKey::requestAuth($key,$r['node_id'],$stamp,$nonce,$body)];return ActivationRelayProtocol::serve($profiles,$server,$body,$stamp,$claim,$dispatch);};
$nonce=bin2hex(random_bytes(16));[$status,$body]=$send($request,$nonce);$signed=json_decode($body,true);ok($status===200&&hash_equals(ProxyKey::responseMac($key,$node['id'],$nonce,$signed['payload']),$signed['mac'])&&$dispatches===1,'Authenticated response uses existing nonce-bound library framing');
ok($send($request,$nonce)[0]===409&&$dispatches===1,'Replaying an authenticated request cannot execute twice');
$bad=$request;$bad['purpose']='management';ok($send($bad)[0]===403&&$dispatches===1,'A different protocol purpose never reaches an engine');
$bad=$request;$bad['route_id']=str_repeat('f',24);$send($bad);$bad=$request;$bad['revision']=str_repeat('f',64);$send($bad);$bad=$request;$bad['client_ip']='untrusted';$send($bad);ok($dispatches===1,'Unregistered routes stale profiles and invalid signed client IP cannot dispatch');
ok(!$profiles->acknowledge($node['id'],['revision'=>'stale','config_version'=>1,'ready'=>true,'error'=>''])&&$profiles->acknowledge($node['id'],['revision'=>$node['revision'],'config_version'=>$node['config_version'],'ready'=>true,'error'=>'']),'Only current signed configuration acknowledgements become ready');
$node=$profiles->save($node['id'],['enabled'=>false],$node['revision']);$sync=['schema'=>1,'purpose'=>'activation-relay-v1','operation'=>'sync','node_id'=>$node['id'],'generation'=>$node['generation'],'revision'=>''];ok($send($sync)[0]===200&&$profiles->wire($node['id'])['routes']===[],'Disabled nodes may synchronize to remove their own public routes');
$profiles->rotateKey($node['id']);ok($send($sync)[0]===403&&$profiles->key($node['id'],1)===null,'Key generation rotation immediately revokes the previous activation identity');
$makeRoutes=static function(int $count,int $ports)use($route):array{$rows=[];for($i=0;$i<$count;$i++)$rows[]=array_replace($route,['name'=>'Synthetic route '.$i,'port'=>8444+($i%$ports),'path'=>'/device/route-'.$i]);return $rows;};
$current=$profiles->get($node['id']);$eight=$profiles->save($node['id'],['routes'=>$makeRoutes(8,8)],$current['revision']);
ok(count($profiles->wire($node['id'])['https_ports'])===8,'A sidecar accepts the supported eight distinct listener ports');
$sixtyFour=$profiles->save($node['id'],['routes'=>$makeRoutes(64,8)],$eight['revision']);
ok(count($sixtyFour['routes'])===64&&count($profiles->wire($node['id'])['https_ports'])===8,'Sixty-four exact routes may share the same eight listener ports');
$registryBefore=file_get_contents($directory.'/registry.json');$nineRejected=false;
try{$profiles->save($node['id'],['routes'=>$makeRoutes(9,9)],$sixtyFour['revision']);}catch(RuntimeException $e){$nineRejected=$e->getMessage()==='ACTIVATION_LISTENER_LIMIT';}
ok($nineRejected,'A ninth distinct sidecar port is rejected with the explicit listener-limit error');
ok(file_get_contents($directory.'/registry.json')===$registryBefore,'The listener-budget rejection preserves the last-good registry and revision');
$cleanup=static function(string $dir)use(&$cleanup):void{foreach(scandir($dir)?:[] as $name)if($name!=='.'&&$name!=='..'){is_dir($dir.'/'.$name)?$cleanup($dir.'/'.$name):unlink($dir.'/'.$name);}rmdir($dir);};$cleanup($directory);
echo 'Activation services: '.$count.' checks; synthetic SQLite/files only; no network or production'.PHP_EOL;
}
