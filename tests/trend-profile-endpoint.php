<?php
declare(strict_types=1);

namespace XcVm\Domain\Migration {
    /** Synthetic authorizer only: real admission/state/rights are covered by MySQL integration tests. */
    final class MasterCodeActivation {
        public array $calls=[];
        public array $auth=['status'=>'SUCCESS','source_record_id'=>'42','username'=>'EXAMPLE_USER','password'=>'EXAMPLE_PASSWORD','new_activation'=>false];
        public ?array $line=['id'=>10,'username'=>'EXAMPLE_USER','password'=>'EXAMPLE_PASSWORD','exp_date'=>2000000000];
        public function __construct(?\PDO $pdo=null) {}
        public function activate(string $context,string $code,array $device,int $now,bool $first):array {
            $this->calls[]=['context'=>$context,'code'=>$code,'device'=>$device,'now'=>$now,'first'=>$first];return $this->auth;
        }
        public function admitContext(string $context,string $source,string $user,string $password,int $now):?array {
            return $this->line;
        }
    }
}

namespace {
use XcVm\Domain\Migration\{MasterActivationRuntime,MasterCodeActivation,MasterLegacyEndpoint,LegacyMasterRequest};
use XcVm\Domain\Line\TrendV1Catalog;

require dirname(__DIR__).'/panel/src/Domain/Line/TrendV1Catalog.php';
require dirname(__DIR__).'/panel/src/Domain/Migration/LegacyMasterRequest.php';
require dirname(__DIR__).'/panel/src/Domain/Migration/MasterLegacyEndpoint.php';
require dirname(__DIR__).'/panel/src/Domain/Migration/MasterActivationRuntime.php';
date_default_timezone_set('UTC');
$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('TREND_PROFILE_ENDPOINT: '.$label);$checks++;echo 'PASS '.$label."\n";};
$same=static function(mixed $got,mixed $expected,string $label)use($check):void{$check($got===$expected,$label);};
$reject=static function(callable $call,string $label)use($check):void{$failed=false;try{$call();}catch(Throwable){$failed=true;}$check($failed,$label);};
$previous=getenv('HORUS_MASTER_ACTIVATION_CONFIG');$temp=sys_get_temp_dir().'/trend-profile-endpoint-'.bin2hex(random_bytes(8));
if(!mkdir($temp,0700))throw new RuntimeException('OWNED_PRIVATE_DIRECTORY_FAILED');
$configPath=$temp.'/config.json';$linkPath=$temp.'/linked.json';
$config=['schema'=>1,'enabled'=>true,'path'=>'/api/active','profile'=>'master_v1','context_id'=>str_repeat('a',48),'wire_key'=>'synthetic-endpoint-fixture-key'];
$write=static function(array $value)use($configPath):void{file_put_contents($configPath,json_encode($value,JSON_THROW_ON_ERROR));chmod($configPath,0600);};
try {
    putenv('HORUS_MASTER_ACTIVATION_CONFIG');
    $same(MasterActivationRuntime::configuration(),null,'No server configuration never enables an imported compatibility backend');
    $write($config);putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$configPath);
    $same(MasterActivationRuntime::configuration(),$config,'Older trusted configurations remain byte-equivalent with no inserted response profile');
    $same(MasterActivationRuntime::configuration()['response_profile']??'main_v1','main_v1','Omitted server profile keeps the original main_v1 default');
    foreach(['main_v1','trend_local_v1'] as $profile){$value=$config+['response_profile'=>$profile];$write($value);$same(MasterActivationRuntime::configuration(),$value,'Trusted server response profile is accepted: '.$profile);}
    foreach([null,true,0,[],['trend_local_v1'],'','MAIN_V1','main_v1 ','client_selected'] as $invalid){$write($config+['response_profile'=>$invalid]);$same(MasterActivationRuntime::configuration(),null,'Invalid typed or unknown server response profile fails closed');}
    $write($config);chmod($configPath,0644);clearstatcache(true,$configPath);
    if(DIRECTORY_SEPARATOR==='/')$same(MasterActivationRuntime::configuration(),null,'A world-readable trusted configuration is refused');
    chmod($configPath,0600);clearstatcache(true,$configPath);
    if(DIRECTORY_SEPARATOR==='/'&&function_exists('symlink')){if(!symlink($configPath,$linkPath))throw new RuntimeException('OWNED_SYMLINK_FAILED');putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$linkPath);$same(MasterActivationRuntime::configuration(),null,'A linked compatibility configuration is refused');}
    putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$configPath);
    $same(MasterActivationRuntime::service((object)[]),null,'Runtime cannot create an activation engine without an actual PDO connection');
    $check(MasterActivationRuntime::service((object)['dbh'=>new PDO('sqlite::memory:')]) instanceof MasterCodeActivation,'Runtime supplies its PDO only to the server-selected engine class');

    $fixture=json_decode(file_get_contents(__DIR__.'/fixtures/trend-local-v1-profile.json'),true,64,JSON_THROW_ON_ERROR);
    $expected=$fixture['golden']['active_repeat'];$wireKey=$config['wire_key'];$context=$config['context_id'];$auth=new MasterCodeActivation();
    $selector=static fn(string $ctx,string $code,array $device):?string=>$ctx===$context&&$code==='SYNTHETIC_CODE'?'EXACT_SOURCE_CODE':null;
    $catalog=static fn(array $line,string $action,array $params,?string $profile=null):array=>[];
    $frame=static fn(array $value):string=>strtr(base64_encode(LegacyMasterRequest::encodeResponse($value,$wireKey)),['+'=>'!','/'=>')','='=>'(']);
    $decodeMethod=new ReflectionMethod(LegacyMasterRequest::class,'xorBytes');
    $decode=static fn(string $binary):array=>json_decode($decodeMethod->invoke(null,$binary,$wireKey),true,64,JSON_THROW_ON_ERROR);
    $request=['mode'=>'active','code'=>'SYNTHETIC_CODE','mac'=>'02:00:00:00:00:01','sn'=>'SYNTHETIC_SN'];$now=1900000000;
    $local=new MasterLegacyEndpoint($auth,$context,$wireKey,$catalog,$fixture['playback_base'],$selector,'trend_local_v1');
    $binary=$local->handle($frame($request),$now);$same($decode($binary),$expected,'Opt-in repeat ACTIVE exactly matches frozen actual LOCAL field order, types, values and message');
    $same($binary,LegacyMasterRequest::encodeResponse($expected,$wireKey,33554432),'Known-key LOCAL-compatible framing is unchanged at byte level');
    $check($local->wasAuthorized(),'A returned ACTIVE response follows successful synthetic authorization and admission');
    $same($auth->calls[0]['device'],['mac'=>'020000000001','serial'=>'synthetic_sn'],'Existing wire-device normalization remains unchanged');
    $same($auth->calls[0]['code'],'EXACT_SOURCE_CODE','The server selector chooses the source record before response projection');
    $same($decode($local->handle($frame(array_replace($request,['mode'=>'app_active'])),$now)),$expected,'app_active repeats the same actual LOCAL success contract');
    $auth->auth['new_activation']=true;
    $first=['status'=>'ACTIVE','message'=>'The Code is active','expire'=>$expected['expire'],'user_agent'=>'iptv.AGENT1.0','code_id'=>42,'user'=>'EXAMPLE_USER','password'=>'EXAMPLE_PASSWORD'];
    $same($decode($local->handle($frame($request),$now)),$first,'First activation keeps LOCAL first-use message and field order');
    $auth->auth['new_activation']=false;
    foreach(['42'=>42,'00042'=>'00042','9007199254740991'=>9007199254740991,'9007199254740992'=>'9007199254740992','123456789012345678901'=>'123456789012345678901'] as $source=>$typed){
        $auth->auth['source_record_id']=(string)$source;$reply=$decode($local->handle($frame($request),$now));$same($reply['code_id'],$typed,'Legacy numeric conversion preserves exact identifiers and JS-safe bounds');
    }
    $auth->auth['source_record_id']='42';
    $main=new MasterLegacyEndpoint($auth,$context,$wireKey,$catalog,$fixture['playback_base'],$selector);
    $mainReply=$decode($main->handle($frame($request),$now));
    $same($mainReply['code_id'],'42','Default main_v1 retains string imported identifiers');
    $same($mainReply['message'],'The Code is active','Default main_v1 keeps its existing success message');
    $same(array_keys($mainReply),['status','message','expire','user_agent','code_id','user','password'],'Default main_v1 retains its original field order');
    $before=count($auth->calls);$injected=$decode($local->handle($frame($request+['response_profile'=>'main_v1']),$now));
    $check(($injected['status']??null)===101&&count($auth->calls)===$before,'A client cannot select response profiles in the wire request or reach activation with that field');
    $check(!$local->wasAuthorized(),'A malformed profile-injection request has no authorized response state');
    $missing=$decode($local->handle($frame(array_replace($request,['code'=>'SYNTHETIC_NOT_FOUND'])),$now));
    $same($missing,['status'=>101,'message'=>'Error Code 1'],'Opt-in missing-code response follows the LOCAL error shape without extra fields');
    $missingMain=$decode($main->handle($frame(array_replace($request,['code'=>'SYNTHETIC_NOT_FOUND'])),$now));
    $same($missingMain,['status'=>101,'message'=>'Activation unavailable.','error_code'=>'NOT_FOUND'],'Default main_v1 keeps its existing detailed error contract');
    $auth->auth['status']='SOURCE_EXPIRED';
    foreach(['active'=>'The Code is expired','category'=>'Expired Code 1','channel'=>'Expired Code 2','movie'=>'Expired Code 3','series'=>'Expired Code 4','episode'=>'Expired Code 6'] as $mode=>$message){
        $reply=$decode($local->handle($frame(array_replace($request,['mode'=>$mode,'cat_id'=>11,'series_id'=>33,'cat_type'=>'live'])),$now));$same($reply,['status'=>104,'message'=>$message],'LOCAL expired error shape is projected for '.$mode);
    }
    $reply=$decode($local->handle($frame(array_replace($request,['mode'=>'movie','id'=>201])),$now));$same($reply,['status'=>104,'message'=>'Expired Code 5'],'LOCAL expired movie detail retains its distinct error message');
    $reject(fn()=>new MasterLegacyEndpoint($auth,$context,$wireKey,$catalog,$fixture['playback_base'],$selector,'request_choice'),'An unknown endpoint response profile fails before any operation');

    foreach([
        [[],[],'',''],[['other'=>'x'],[],'',''],[['json'=>null],[],'',''],[[],['json'=>null],'application/x-www-form-urlencoded','json='],
        [[],[],'application/json','{}'],[[],[],'application/json','{"json":null}'],[[],[],'application/problem+json','{"other":"x"}'],
    ] as [$query,$form,$type,$body])$same(LegacyMasterRequest::missingEnvelope($query,$form,$type,$body),true,'LOCAL missing-envelope helper recognizes absent or null legacy input');
    foreach([
        [['json'=>''],[],'',''],[['json'=>false],[],'',''],[['json'=>[]],[],'',''],[[],['json'=>0],'',''],
        [[],[],'application/json','{"json":""}'],[[],[],'application/json','{"json":false}'],[[],[],'application/json','{"json":[]}'],
        [[],[],'application/json','{"json":'],[[],[],'application/json','[]'],[['json'=>'a'],['json'=>'b'],'',''],[[],[],'application/json',str_repeat('x',32769)],
    ] as [$query,$form,$type,$body])$same(LegacyMasterRequest::missingEnvelope($query,$form,$type,$body),false,'LOCAL helper leaves provided invalid malformed conflicting or oversized input to the strict parser');
    foreach([
        [[],[],'',''],[['json'=>null],[],'',''],[[],[],'application/json','{}'],[[],[],'application/json','{"json":null}'],
        [['json'=>'a'],['json'=>'b'],'',''],[[],[],'application/json','{"json":'],[[],[],'application/json',str_repeat('x',32769)],
    ] as [$query,$form,$type,$body])$reject(fn()=>LegacyMasterRequest::payload($query,$form,$type,$body),'Default strict payload parser still refuses missing null malformed conflicting or oversized input');

    // Only the two bounded server-selected response budgets are supported.
    $small=['status'=>'SYNTHETIC'];$same(LegacyMasterRequest::encodeResponse($small,$wireKey),LegacyMasterRequest::encodeResponse($small,$wireKey,4194304),'Existing two-argument encoding keeps the original 4MiB budget and bytes');
    $same(LegacyMasterRequest::encodeResponse($small,$wireKey,33554432),LegacyMasterRequest::encodeResponse($small,$wireKey),'A larger trusted response budget never changes small-response framing');
    $overhead=strlen(json_encode(['data'=>''],JSON_THROW_ON_ERROR));$exact=['data'=>str_repeat('x',4194304-$overhead)];
    $same(strlen(LegacyMasterRequest::encodeResponse($exact,$wireKey)),4194304,'The original response limit admits an exact 4MiB JSON document');unset($exact);
    $over=['data'=>str_repeat('x',4194304-$overhead+1)];$reject(fn()=>LegacyMasterRequest::encodeResponse($over,$wireKey),'The original response limit rejects one byte above 4MiB');unset($over);
    $large=['data'=>str_repeat('x',5*1024*1024)];$reject(fn()=>LegacyMasterRequest::encodeResponse($large,$wireKey),'A large rich page remains refused by the default encoding budget');
    $same(strlen(LegacyMasterRequest::encodeResponse($large,$wireKey,33554432)),5*1024*1024+$overhead,'Only the trusted 32MiB budget admits a 5MiB legacy-compatible page');unset($large);
    $tooLarge=['data'=>str_repeat('x',33554432)];$reject(fn()=>LegacyMasterRequest::encodeResponse($tooLarge,$wireKey,33554432),'The legacy budget still rejects output larger than 32MiB');unset($tooLarge);
    foreach([0,1,4194303,4194305,8388608,33554431,33554433,67108864] as $invalid)$reject(fn()=>LegacyMasterRequest::encodeResponse($small,$wireKey,$invalid),'An arbitrary response budget is refused rather than becoming an unbounded output path');
    echo json_encode(['trend_profile_endpoint_passed'=>true,'checks'=>$checks,'authorizer'=>'synthetic stub; actual production admission not exercised','real_runtime_config_files'=>true,'real_existing_codec'=>true,'production_contacted'=>false],JSON_THROW_ON_ERROR)."\n";
} finally {
    $previous===false?putenv('HORUS_MASTER_ACTIVATION_CONFIG'):putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$previous);
    if(is_link($linkPath))unlink($linkPath);if(is_file($configPath))unlink($configPath);if(is_dir($temp))rmdir($temp);
}
}
