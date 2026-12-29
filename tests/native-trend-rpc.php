<?php
declare(strict_types=1);

/** Pure RPC boundary coverage; no panel bootstrap, MAIN database or customer configuration. */
$root=dirname(__DIR__);
require $root.'/panel/src/vendor/autoload.php';
require $root.'/runtime/ui-main/Files.php';
require $root.'/runtime/ui-main/Services.php';

use Horus\Ui\Main\{Files,Services};
use XcVm\Domain\Line\{ActiveCodeGroupService,ActiveCodeService,NativeTrendActivation,NativeTrendGateway};

if(!in_array('sqlite',PDO::getAvailableDrivers(),true))throw new RuntimeException('PDO_SQLITE_REQUIRED');
$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('NATIVE_TREND_RPC: '.$label);
    $checks++;echo 'PASS '.$label.PHP_EOL;
};
$refuses=static function(Closure $action,string $expected,string $label)use($check):void{
    try{$action();}catch(Throwable $error){$check($error->getMessage()===$expected,$label);return;}
    throw new RuntimeException('NATIVE_TREND_RPC accepted forbidden operation: '.$label);
};
$oldExternal=getenv('HORUS_MASTER_ACTIVATION_CONFIG');
putenv('HORUS_MASTER_ACTIVATION_CONFIG');
$files=new Files([]);
$services=new Services($files,'','');
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE activation_code_gateway(id INTEGER PRIMARY KEY,enabled INTEGER,wire_key TEXT,updated_at INTEGER,updated_by INTEGER)');
$key='synthetic-native-rpc-key-only';
$insert=$pdo->prepare('INSERT INTO activation_code_gateway VALUES(1,1,?,123,7)');$insert->execute([$key]);
$snapshot=static fn():array=>$pdo->query('SELECT * FROM activation_code_gateway')->fetchAll(PDO::FETCH_ASSOC);
$original=$snapshot();
$method=new ReflectionMethod(Services::class,'method');
try{
    $exports=require $root.'/runtime/ui-shared/Services.php';
    foreach([NativeTrendGateway::class,ActiveCodeGroupService::class,ActiveCodeService::class] as $class){
        $check(in_array($class,$exports,true),'Management class has its explicit RPC export: '.basename(str_replace('\\','/',$class)));
    }
    $check(!in_array(NativeTrendActivation::class,$exports,true),'The native viewer activation service is not exported');
    $gateway=$services->run('service.create',['class'=>NativeTrendGateway::class,'args'=>[$pdo]]);
    $reference=$services->object($gateway);
    $check(($reference['$horus']??null)==='service'&&$reference['class']===NativeTrendGateway::class,'Gateway construction returns an opaque service reference');
    $check(!str_contains(json_encode($reference,JSON_THROW_ON_ERROR),$key),'Opaque service references reveal no application key');
    $call=static fn(string $name):mixed=>$services->run('service.call',['class'=>NativeTrendGateway::class,'id'=>$reference['id'],'method'=>$name,'args'=>[]]);
    $status=$call('status')['result'];
    $check($status['available']===true&&$status['enabled']===true&&$status['key_configured']===true&&$status['backend']==='native','Status reports configured presence and native availability');
    $expected=['available','enabled','key_configured','backend','external_selected','path','updated_at'];
    $keys=array_keys($status);sort($keys);sort($expected);
    $check($keys===$expected,'Gateway status exposes only its documented presence fields');
    $serialized=json_encode($status,JSON_THROW_ON_ERROR);
    $check(!str_contains($serialized,$key)&&!array_key_exists('wire_key',$status)&&!array_key_exists('key_length',$status),'Gateway status includes no key, masked prefix or key length');
    foreach(['configuration','externalSelected','row'] as $name){
        $refuses(static fn()=>$call($name),'BACKEND_METHOD_DENIED','Gateway secret/internal method is denied: '.$name);
    }
    foreach(['get','isset','set'] as $action){
        $refuses(static fn()=>$services->run('service.property',['class'=>NativeTrendGateway::class,'id'=>$reference['id'],'name'=>'pdo','action'=>$action,'value'=>null]),'PUBLIC_BACKEND_PROPERTY_REQUIRED','The gateway PDO property is denied for '.$action);
    }
    $refuses(static fn()=>$services->run('service.property',['class'=>NativeTrendGateway::class,'id'=>$reference['id'],'name'=>'wire_key','action'=>'get']),'PUBLIC_BACKEND_PROPERTY_REQUIRED','A fabricated key property cannot reveal a secret');
    $refuses(static fn()=>$services->run('service.call',['class'=>ActiveCodeGroupService::class,'id'=>$reference['id'],'method'=>'getGroup','args'=>[]]),'INVALID_BACKEND_OBJECT','A gateway reference cannot be reused as a group service');
    foreach(['activateCode','generateCodeString','activateGroupedCode','groupDeviceClaims'] as $name){
        $refuses(static fn()=>$services->run('service.call',['class'=>ActiveCodeService::class,'method'=>$name,'args'=>[]]),'BACKEND_METHOD_DENIED','Viewer-only or internal code method is denied: '.$name);
    }
    foreach(['generationPlan','canonicalIdentity','setDb'] as $name){
        $refuses(static fn()=>$services->run('service.call',['class'=>ActiveCodeGroupService::class,'method'=>$name,'args'=>[]]),'BACKEND_METHOD_DENIED','Internal group policy is denied: '.$name);
    }
    // Validate the real transport allowlist without executing a group query or mutation.
    foreach(['listGroups','getGroup','save','archive','delete','generate'] as $name){
        $allowed=$method->invoke($services,ActiveCodeGroupService::class,$name);
        $check($allowed instanceof ReflectionMethod&&$allowed->isPublic()&&$allowed->isStatic(),'Documented group method passes reflection policy without invocation: '.$name);
    }
    $allowed=$method->invoke($services,NativeTrendGateway::class,'save');
    $check($allowed instanceof ReflectionMethod&&$allowed->isPublic(),'Gateway save is an allowed administrative method without invoking it');
    $check($snapshot()===$original,'RPC denials and reflection checks leave synthetic gateway state unchanged');
    putenv('HORUS_MASTER_ACTIVATION_CONFIG=/synthetic/nonexistent/imported-context.json');
    $selected=$call('status')['result'];
    $check($selected['external_selected']===true&&$selected['backend']==='imported'&&$selected['enabled']===false,'An explicitly selected imported backend prevents native fallback');
    $check($selected['key_configured']===true&&!str_contains(json_encode($selected,JSON_THROW_ON_ERROR),$key),'Imported selection reports presence without exposing the native key');
    putenv('HORUS_MASTER_ACTIVATION_CONFIG');
    $pdo->exec('UPDATE activation_code_gateway SET enabled=0');
    $disabled=$call('status')['result'];
    $check($disabled['enabled']===false&&$disabled['backend']==='disabled'&&$disabled['key_configured']===true,'Disabling the gateway preserves only the reported presence of its stored key');
}finally{
    $oldExternal===false?putenv('HORUS_MASTER_ACTIVATION_CONFIG'):putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$oldExternal);
    $files->closeAll();
}
echo json_encode(['complete'=>true,'rpc_boundary_checks'=>$checks,'synthetic_sqlite_only'=>true,'native_mysql_connections'=>0,'network_connections'=>0,'customer_data_used'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
