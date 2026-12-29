<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Domain/Line/TrendV1Catalog.php';
require dirname(__DIR__).'/panel/src/Domain/Line/NativeTrendGateway.php';
foreach(['MasterCodeRecords','MasterActivationPolicy','MasterCodeActivation','LegacyMasterRequest','MasterLegacySelector','MasterLegacyEndpoint','MasterActivationRuntime'] as $class)require dirname(__DIR__).'/panel/src/Domain/Migration/'.$class.'.php';
use XcVm\Domain\Migration\{MasterCodeRecords,MasterCodeActivation,MasterLegacySelector,MasterLegacyEndpoint,MasterActivationRuntime};
$socket=getenv('HORUS_MIGRATION_TEST_SOCKET');$database=getenv('HORUS_MIGRATION_TEST_DATABASE');
if(!$socket||!in_array($database,['migration_qa_master_activation','migration_qa_master_activation_v8','migration_qa_master_activation_v9'],true))throw new RuntimeException('DISPOSABLE_DATABASE_REQUIRED');
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('Legacy endpoint fixture: '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;};
$json=static fn(mixed $value):string=>json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
$scope=hash('sha256','legacy-endpoint:'.bin2hex(random_bytes(16)));$grand=bin2hex(random_bytes(24));$active=bin2hex(random_bytes(24));$suffix=bin2hex(random_bytes(5));$now=1800000000;$wireKey='synthetic-legacy-fixture-key';
MasterCodeRecords::createSchema($pdo);MasterCodeActivation::createSchema($pdo);$service=new MasterCodeActivation($pdo);$store=new MasterCodeRecords($pdo,$scope);$selector=new MasterLegacySelector($pdo);
$q=$pdo->prepare('INSERT INTO `lines`(username,password,exp_date,enabled,admin_enabled,bouquet,max_connections) VALUES(?,?,1900000000,1,1,?,2)');$q->execute(['legacy-parent-'.$suffix,'legacy-original-'.$suffix,'[1]']);$parent=(int)$pdo->lastInsertId();
$q->execute(['legacy-device16-parent-'.$suffix,'legacy-device16-original-'.$suffix,'[1]']);$device16Parent=(int)$pdo->lastInsertId();
$q=$pdo->prepare('INSERT INTO activation_codes(activation_code,subscriber_id,status,activated_at,mac,device_id,max_connections) VALUES(?,?,2,1700000000,?,?,2)');$q->execute(['LegacyNative'.$suffix,$parent,'aabbccddee77','legacy-bound-serial']);
$base=['id'=>'1','code'=>'12345678','active'=>0,'enabled'=>1,'admin_enabled'=>1,'is_trial'=>0,'user_id'=>null,'start_date'=>null,'expire_date'=>null,'mac'=>null,'serial'=>null,'pool_id'=>'1'];
$specs=[['code_grand',$base,0,''],['code_grand',array_replace($base,['id'=>'2','code'=>'aabbcc001122','pool_id'=>'2']),1,'["family123"]'],['code_grand',array_replace($base,['id'=>'3','code'=>'serialalpha123','pool_id'=>'3']),2,'["family123"]'],['code_grand',array_replace($base,['id'=>'4','code'=>'NotStarted09']),0,''],['code_active',$base,0,'']];
$bound=array_replace($base,['id'=>'5','code'=>'BoundLegacy09','active'=>1,'user_id'=>'10','username'=>'legacy-parent-'.$suffix,'password'=>'legacy-original-'.$suffix,'start_date'=>1850000000,'expire_date'=>1750000000,'max_connections'=>3,'mac'=>'["AA:BB:CC:DD:EE:77"]','serial'=>'["Legacy-Bound-Serial"]']);$specs[]=['code_grand',$bound,0,''];$specs[]=['code_active',$bound,0,''];
$sourceUser=['id'=>'10','username'=>$bound['username'],'password'=>$bound['password'],'exp_date'=>1900000000,'enabled'=>1,'admin_enabled'=>1,'max_connections'=>2];
$device16Bound=array_replace($bound,['id'=>'6','code'=>'BoundLegacy16','user_id'=>'40','username'=>'legacy-device16-parent-'.$suffix,'password'=>'legacy-device16-original-'.$suffix,'mac'=>'["1A2B3C4D5E6F7890"]','serial'=>'["1a2b3c4d5e6f7890"]']);$specs[]=['code_grand',$device16Bound,0,''];$device16User=array_replace($sourceUser,['id'=>'40','username'=>$device16Bound['username'],'password'=>$device16Bound['password']]);
$businessFields=['member_id','bouquet_order_custom','bouquet','allowed_outputs','max_connections','is_restreamer','is_trial','is_mag','is_e2','is_stalker','is_isplock','allowed_ips','allowed_ua','pair_id','force_server_id','as_number','isp_desc','forced_country','bypass_ua','package_id','is_activecode'];$parentRow=$pdo->query('SELECT * FROM `lines` WHERE id='.$parent)->fetch(PDO::FETCH_ASSOC);$baseline=array_intersect_key($parentRow,array_flip($businessFields));
$device16Row=$pdo->query('SELECT * FROM `lines` WHERE id='.$device16Parent)->fetch(PDO::FETCH_ASSOC);$device16Baseline=array_intersect_key($device16Row,array_flip($businessFields));
$template=['member_id'=>null,'bouquet'=>'[1]','allowed_outputs'=>'[1,2]','max_connections'=>1,'is_trial'=>0,'is_restreamer'=>0,'is_mag'=>0,'is_e2'=>0,'is_activecode'=>1];$records=[];
foreach($specs as $n=>[$namespace,$raw])$records[]=['source_namespace'=>$namespace,'source_ordinal'=>$n+1,'source_body'=>$json($raw)];
$pdo->beginTransaction();try{
 $store->ingest($records,['10'=>['native_id'=>$parent,'source_expiry'=>1900000000],'40'=>['native_id'=>$device16Parent,'source_expiry'=>1900000000]]);$service->provisionContext($grand,$scope,'code_grand',true,'master_v1');$service->provisionContext($active,$scope,'code_active',true,'master_v1');
 foreach($specs as $n=>[$namespace,$raw,$type,$unicode]){$isBound=(int)$raw['active']===1;$isDevice16=$raw['user_id']==='40';$boundUser=$isDevice16?$device16User:$sourceUser;$boundParent=$isDevice16?$device16Parent:$parent;$boundBaseline=$isDevice16?$device16Baseline:$baseline;$service->putContract($namespace==='code_grand'?$grand:$active,$raw['id'],['source_sha'=>hash('sha256',$records[$n]['source_body']),'raw_source_user'=>$isBound?$boundUser:null,'raw_pool'=>['id'=>$raw['pool_id'],'duration'=>$namespace==='code_grand'?2:9,'duration_unit'=>$namespace==='code_grand'?'days':'hours','type'=>$type,'unicode'=>$unicode,'max_connections'=>$isBound?2:1],'native_subscriber_id'=>$isBound?$boundParent:null,'line_template'=>$isBound?$boundBaseline:$template,'native_business_baseline'=>$isBound?$boundBaseline:[],'blocked_reasons'=>[]]);}
 $pdo->commit();
}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
$snapshot=static fn(string $table,string $where='1=1'):string=>hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` WHERE '.$where.' ORDER BY 1,2,3')->fetchAll(PDO::FETCH_ASSOC)));
$recordHash=$snapshot('horus_migration_code_records');$bindingHash=$snapshot('horus_migration_code_bindings');$contractHash=$snapshot('horus_master_activation_contracts');$nativeHash=$snapshot('activation_codes');$maxBefore=(int)$pdo->query('SELECT MAX(id) FROM `lines`')->fetchColumn();$originalHash=$snapshot('lines','id<='.$maxBefore);
$countLines=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM `lines`')->fetchColumn();$before=$countLines();$catalogCalls=[];$provider='https://provider.invalid/never-disclose';
$catalog=static function(array $line,string $action,array $params)use(&$catalogCalls,$provider):array{
 $catalogCalls[]=['line_id'=>(int)$line['id'],'username'=>$line['username'],'action'=>$action,'params'=>$params,'master_admission'=>$line['_master_admission']??null];
 $items=match($action){
  'get_live_categories'=>[['category_id'=>'1','category_name'=>'Allowed Live','parent_id'=>0]],
  'get_vod_categories'=>[['category_id'=>'2','category_name'=>'Allowed Movies','parent_id'=>0]],
  'get_series_categories'=>[['category_id'=>'3','category_name'=>'Allowed Series','parent_id'=>0]],
  'get_live_streams'=>[['stream_id'=>101,'name'=>'First','category_id'=>1,'direct_source'=>$provider],['stream_id'=>102,'name'=>'Second','category_id'=>1,'direct_source'=>$provider],['stream_id'=>103,'name'=>'Third','category_id'=>1,'direct_source'=>$provider]],
  'get_vod_streams'=>[['stream_id'=>201,'name'=>'Movie Fixture','category_id'=>2,'container_extension'=>'mkv','direct_source'=>$provider]],
  'get_series'=>[['series_id'=>301,'name'=>'Series Fixture','category_id'=>3,'cover'=>'','direct_source'=>$provider]],
  'get_vod_info'=>['movie_data'=>['stream_id'=>201,'name'=>'Movie Fixture','category_id'=>2,'container_extension'=>'mkv','direct_source'=>$provider],'info'=>['description'=>'Fixture description','movie_image'=>'']],
  'get_series_info'=>['info'=>['name'=>'Series Fixture'],'episodes'=>['1'=>[['id'=>401,'season'=>1,'episode_num'=>1,'container_extension'=>'mp4','direct_source'=>$provider],['id'=>402,'season'=>1,'episode_num'=>2,'container_extension'=>'mkv','direct_source'=>$provider]]]],
  default=>throw new RuntimeException('UNEXPECTED_CATALOG_ACTION'),
 };
 return in_array($action,['get_live_streams','get_vod_streams','get_series'],true)?array_slice($items,(int)($params['params']['offset']??0),(int)($params['params']['items_per_page']??100)):$items;
};
$endpoint=new MasterLegacyEndpoint($service,$grand,$wireKey,$catalog,'https://playback.example.invalid:443',static fn(string $context,string $code,array $device):?string=>$selector->resolve($context,$code,$device));
$xor=static function(string $body,string $key):string{$out='';for($i=0;$i<strlen($body);$i++)$out.=$body[$i]^$key[$i%strlen($key)];return $out;};
$frame=static fn(array $request):string=>strtr(base64_encode($xor(json_encode($request,JSON_THROW_ON_ERROR),$wireKey)),['+'=>'!','/'=>')','='=>'(']);
$decode=static fn(string $answer):array=>json_decode($xor($answer,$wireKey),true,512,JSON_THROW_ON_ERROR);
$request=['mode'=>'active','code'=>12345678,'mac'=>'AA:BB:CC:DD:EE:10','sn'=>'SERIAL-NORMAL-10'];
$call=static fn(array $change=[],int $instant=1800000000):array=>$decode($endpoint->handle($frame(array_replace($request,$change)),$instant));
$pending=$call(['mode'=>'channel','code'=>'NotStarted09']);
$check(($pending['error_code']??'')==='ACTIVATION_REQUIRED'&&$countLines()===$before,'Catalog requests before first activation create no alias or countdown');
$check((int)$pdo->query("SELECT COUNT(*) FROM horus_master_activation_states WHERE import_scope=".$pdo->quote($scope))->fetchColumn()===0,'Unactivated source context has no runtime state');
$wire=$endpoint->handle($frame($request),$now);$normal=$decode($wire);
$check(($normal['status']??null)==='ACTIVE','Legacy numeric normal code activates through real scoped service');
$check($wire===$xor(json_encode($normal,JSON_THROW_ON_ERROR),$wireKey),'Legacy response uses raw XOR JSON framing');
$check(MasterCodeActivation::isRuntimeUsername($normal['user'])&&MasterCodeActivation::isRuntimeUsername($normal['password']),'Legacy ACTIVE response contains new reserved alias credentials');
$check($normal['user']!=='legacy-parent-'.$suffix&&$normal['password']!=='legacy-original-'.$suffix,'Unused stock receives new alias credentials without exposing an unrelated original subscriber');
$alias=$service->admit($normal['user'],$normal['password'],$now);$check(is_array($alias)&&(int)$alias['id']>$maxBefore,'Returned alias is admitted as its own real native line');
$check((int)$alias['exp_date']===$now+172800&&$countLines()===$before+1,'Fixed server namespace uses its own two-day term once');
$stateQuery=$pdo->prepare('SELECT * FROM horus_master_activation_states WHERE import_scope=? AND source_namespace=? AND source_id=?');$stateQuery->execute([$scope,'code_grand','1']);$stateBefore=$stateQuery->fetch(PDO::FETCH_ASSOC);
$repeat=$call([], $now+90);$stateQuery->execute([$scope,'code_grand','1']);$stateAfter=$stateQuery->fetch(PDO::FETCH_ASSOC);
$check($repeat===$normal&&$stateBefore===$stateAfter&&$countLines()===$before+1,'Repeated legacy activation preserves credentials expiry and claimed device');
$check($stateBefore['claimed_mac']==='aabbccddee10'&&$stateBefore['claimed_serial']==='serial-normal-10','Only legacy device request normalization supplies scoped claims');
$app=$call(['mode'=>'app_active'],$now+91);$check($app===$normal,'app_active repeats the same original countdown');
$wrong=$call(['sn'=>'OTHER-SERIAL'],$now+92);$check(($wrong['error_code']??'')==='DEVICE_MISMATCH','An existing alias rejects a different device pair');
$injection=$call(['source_namespace'=>'code_active']);$check(($injection['status']??null)===101&&$countLines()===$before+1,'Client namespace injection cannot choose another source');
$check($selector->resolve($grand,'12345678',['mac'=>'','serial'=>''])==='12345678'&&$selector->resolve($active,'12345678',['mac'=>'','serial'=>''])==='12345678','Selector exact-code lookup remains scoped to each provisioned source');
foreach(['live'=>'Allowed Live','movie'=>'Allowed Movies','series'=>'Allowed Series'] as $kind=>$name){$rows=$call(['mode'=>'category','cat_type'=>$kind]);$check(count($rows)===1&&$rows[0]['name']===$name,'Legacy category projection respects explicit catalog type');}
$channels=$call(['mode'=>'channel','cat_id'=>1,'from'=>1,'lenght'=>1]);$check(count($channels)===1&&$channels[0]['id']===102,'Channel pagination respects internal offset and item limit');
$expectedBase='https://playback.example.invalid:443';$credentialPath='/'.rawurlencode($normal['user']).'/'.rawurlencode($normal['password']).'/';
$check($channels[0]['url']===$expectedBase.'/live'.$credentialPath.'102.ts','Channel URL carries only the scoped runtime credentials');
$check(!str_contains($json($channels),'provider.invalid'),'A source direct-link field cannot leak into the legacy channel URL');
$movieRows=$call(['mode'=>'movie','cat_id'=>2]);$check(count($movieRows)===1&&$movieRows[0]['id']===201,'Legacy movie list is projected through scoped catalog');
$movie=$call(['mode'=>'movie','id'=>201]);$check($movie['url']===$expectedBase.'/movie'.$credentialPath.'201.mkv'&&$movie['description']==='Fixture description','Movie detail uses alias playback and catalog metadata');
$check(!str_contains($json($movie),'provider.invalid'),'Movie detail never exposes direct_source');
$series=$call(['mode'=>'series','cat_id'=>3]);$check(count($series)===1&&$series[0]['id']===301,'Legacy series list is projected through scoped catalog');
$episodes=$call(['mode'=>'episode','series_id'=>301,'from'=>1,'lenght'=>1]);$check(count($episodes)===1&&$episodes[0]['id']===402,'Episode projection preserves pagination and identifiers');
$check($episodes[0]['url']===$expectedBase.'/series'.$credentialPath.'402.mkv'&&!str_contains($json($episodes),'provider.invalid'),'Episode playback uses scoped credentials rather than provider source');
$seriesDetail=$call(['mode'=>'series','id'=>301,'lenght'=>1]);$check(count($seriesDetail)===1&&$seriesDetail[0]['id']===401,'Series detail and episode modes share safe scoped projection');
$check($catalogCalls&&count(array_unique(array_column($catalogCalls,'line_id')))===1&&$catalogCalls[0]['line_id']===(int)$alias['id'],'Every catalog callback is authorized with the alias line rather than a parent');
$params=array_values(array_filter($catalogCalls,static fn(array $row):bool=>$row['action']==='get_live_streams'))[0]['params'];$check($params===['category_id'=>'1','params'=>['offset'=>1,'items_per_page'=>1]],'Catalog callback receives validated pagination and category selectors');
$macFamily=$call(['code'=>'family123','mac'=>'AA:BB:CC:00:11:22','sn'=>'SER-MAC']);
$check(($macFamily['status']??null)==='ACTIVE'&&$macFamily['user']!==$normal['user'],'MAC-family activation resolves the stored normalized MAC code');
$serialFamily=$call(['code'=>'family123','mac'=>'AA:BB:CC:00:11:33','sn'=>'SerialAlpha123']);
$check(($serialFamily['status']??null)==='ACTIVE'&&$serialFamily['user']!==$macFamily['user'],'Serial-family activation resolves the stored normalized serial code');
$check($countLines()===$before+3,'Three independent source records create exactly three aliases');
$wrongFamily=$call(['code'=>'other-family','mac'=>'AA:BB:CC:00:11:22','sn'=>'SER-MAC']);$check(($wrongFamily['status']??null)===101&&$countLines()===$before+3,'A hardware family token cannot authorize an unrelated family');
$changedFamilyDevice=$call(['code'=>'family123','mac'=>'AA:BB:CC:00:11:22','sn'=>'OTHER']);$check(($changedFamilyDevice['error_code']??'')==='DEVICE_MISMATCH','MAC-family replay enforces the complete first device pair');
$boundCall=static fn(array $change=[],int $instant=1800000000):array=>$call(array_replace(['code'=>'BoundLegacy09','mac'=>'AA:BB:CC:DD:EE:77','sn'=>'Legacy-Bound-Serial'],$change),$instant);$boundStateHash=$snapshot('horus_master_activation_states');$boundParentHash=$snapshot('lines','id='.$parent);
$boundGuards=['migration_legacy_bound_insert'=>['lines','INSERT'],'migration_legacy_bound_update'=>['lines','UPDATE'],'migration_legacy_bound_delete'=>['lines','DELETE'],'migration_legacy_bound_state'=>['horus_master_activation_states','INSERT']];
foreach($boundGuards as $name=>[$table,$operation])$pdo->exec('CREATE TRIGGER `'.$name.'` BEFORE '.$operation.' ON `'.$table.'` FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT=\'Bound legacy flow must be read only\'');
try{
 $boundChannels=$boundCall(['mode'=>'channel','cat_id'=>1,'lenght'=>1]);$check(count($boundChannels)===1&&$boundChannels[0]['id']===101,'Already active bound content is available without a new activation operation');
 $boundAnswer=$boundCall();$check(($boundAnswer['status']??null)==='ACTIVE'&&$boundAnswer['user']===$sourceUser['username']&&$boundAnswer['password']===$sourceUser['password']&&$countLines()===$before+3,'Legacy bound activation returns the same original credentials without creating an alias line');
 $check($boundAnswer['expire']==='The code expiration date is :- '.date('d-m-Y H-i-sa',1900000000),'Legacy bound expiry display follows the original subscriber rather than its stale code ledger');
 $ledger=$service->activate($grand,'BoundLegacy09',['mac'=>'aabbccddee77','serial'=>'legacy-bound-serial'],$now,false);$check($ledger['status']==='SUCCESS'&&$ledger['expiry']===1900000000&&$ledger['start']===1850000000&&$ledger['expiry_authority']==='source_subscriber'&&!empty($ledger['ledger_notices']),'Legacy source ledger anomalies remain diagnostics without changing original account expiry or start metadata');
 $boundPath='/'.rawurlencode($sourceUser['username']).'/'.rawurlencode($sourceUser['password']).'/';$check($boundChannels[0]['url']===$expectedBase.'/live'.$boundPath.'101.ts','Bound playback keeps the same native line identity and therefore the same connection counter');
 $boundRow=$service->admitContext($grand,'5',$sourceUser['username'],$sourceUser['password'],$now);$check((int)$boundRow['id']===$parent&&(int)$boundRow['max_connections']===2&&$boundRow['_master_admission']===['context_id'=>$grand,'source_id'=>'5'],'Bound context carries an ephemeral exact source marker while preserving the native budget');
 $last=$catalogCalls[count($catalogCalls)-1];$check($last['line_id']===$parent&&$last['master_admission']===['context_id'=>$grand,'source_id'=>'5'],'Catalog callbacks receive the original bound line only after exact contextual admission');
 $check($boundCall([],$now+120)===$boundAnswer&&$boundCall(['mode'=>'app_active'],$now+121)===$boundAnswer,'Repeated bound active and app_active calls preserve the original expiration and credentials');
 foreach([['mac'=>''],['sn'=>''],['mac'=>'AA:BB:CC:DD:EE:78'],['sn'=>'DIFFERENT']] as $bad)$check(($boundCall($bad)['status']??null)===101,'Bound requests cannot clear or replace original source device bindings');
 $otherEndpoint=new MasterLegacyEndpoint($service,$active,$wireKey,$catalog,$expectedBase,static fn(string $context,string $code,array $device):?string=>$selector->resolve($context,$code,$device));$otherRequest=array_replace($request,['code'=>'BoundLegacy09','mac'=>'AA:BB:CC:DD:EE:77','sn'=>'Legacy-Bound-Serial']);$otherAnswer=$decode($otherEndpoint->handle($frame($otherRequest),$now));
 $check(($otherAnswer['status']??null)==='ACTIVE'&&$otherAnswer['user']===$boundAnswer['user']&&$otherAnswer['password']===$boundAnswer['password']&&$service->admitContext($active,'5',$otherAnswer['user'],$otherAnswer['password'],$now)['id']==$parent,'Different source contexts share the same already bound subscriber rather than multiplying native connection limits');
 $device16Request=['code'=>'BoundLegacy16','mac'=>'1A2B3C4D5E6F7890','sn'=>'1a2b3c4d5e6f7890'];$device16Answer=$boundCall($device16Request);$check(($device16Answer['status']??null)==='ACTIVE'&&$device16Answer['user']===$device16User['username']&&$device16Answer['password']===$device16User['password']&&$service->admitContext($grand,'6',$device16Answer['user'],$device16Answer['password'],$now)['id']==$device16Parent&&$countLines()===$before+3,'Normal-pool V1 sixteen-hex device activation reuses the original account without inserting a line or runtime state');
 $device16Channels=$boundCall(array_replace($device16Request,['mode'=>'channel','cat_id'=>1,'lenght'=>1]));$device16Path='/'.rawurlencode($device16User['username']).'/'.rawurlencode($device16User['password']).'/';$check(count($device16Channels)===1&&$device16Channels[0]['url']===$expectedBase.'/live'.$device16Path.'101.ts','Sixteen-hex legacy content keeps the same original native connection identity');
 foreach(['','1a2b3c4d5e6f7891'] as $wrongSerial)$check(($boundCall(array_replace($device16Request,['sn'=>$wrongSerial]))['status']??null)===101,'Sixteen-hex legacy framing cannot infer a missing or different serial from its MAC');
 $check(($boundCall($device16Request,1900000000)['status']??null)===104,'Expired sixteen-hex source users receive the ordinary V1 expired response rather than a device-format review');
 $check(($boundCall([],1900000000)['status']??null)===104,'Legacy bound access reports expired status at the actual subscriber deadline despite stale ledger dates');
}finally{foreach($boundGuards as $name=>$_)$pdo->exec('DROP TRIGGER `'.$name.'`');}
$check(hash_equals($boundParentHash,$snapshot('lines','id='.$parent))&&hash_equals($boundStateHash,$snapshot('horus_master_activation_states'))&&$countLines()===$before+3,'Bound legacy success content and refusal paths leave all native and runtime state untouched');
$previous=getenv('HORUS_MASTER_ACTIVATION_CONFIG');putenv('HORUS_MASTER_ACTIVATION_CONFIG');try{$check(MasterActivationRuntime::configuration()===null,'Default configuration leaves legacy compatibility unavailable');}finally{if($previous!==false)putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$previous);}
$controller=file_get_contents(dirname(__DIR__).'/panel/src/Public/Controllers/Api/MasterActiveApiController.php');$check(str_contains($controller,"header('Content-Type: application/octet-stream')")&&str_contains($controller,"header('Cache-Control: no-store')")&&str_contains($controller,"header('X-Content-Type-Options: nosniff')"),'Controller source contract declares binary noncached legacy responses');
$previousBackend=getenv('HORUS_MASTER_ACTIVATION_CONFIG');
try{
 putenv('HORUS_MASTER_ACTIVATION_CONFIG');
 $gateway=new \XcVm\Domain\Line\NativeTrendGateway($pdo);
 $check(MasterActivationRuntime::configuration()===null&&$gateway->configuration()===null,'Unconfigured imported and disabled native backends provide no activation configuration');
 putenv('HORUS_MASTER_ACTIVATION_CONFIG=/synthetic/nonexistent/legacy-context.json');
 $check(\XcVm\Domain\Line\NativeTrendGateway::externalSelected()&&MasterActivationRuntime::configuration()===null&&$gateway->configuration()===null,'An invalid explicitly selected imported backend remains exclusive without native fallback');
}finally{$previousBackend===false?putenv('HORUS_MASTER_ACTIVATION_CONFIG'):putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$previousBackend);}
$pdo->beginTransaction();$service->provisionContext($grand,$scope,'code_grand',false);$pdo->commit();
$check($service->admit($normal['user'],$normal['password'],$now+120)===null&&$service->admit($macFamily['user'],$macFamily['password'],$now+120)===null,'Disabling the fixed source context revokes its runtime aliases');
$check(($call([], $now+120)['status']??null)===101,'Disabled context cannot reactivate through the legacy endpoint');
$check(($boundCall([],$now+120)['status']??null)===101&&$service->admitContext($grand,'5',$sourceUser['username'],$sourceUser['password'],$now)===null,'Context revocation blocks the bound legacy path without disabling the original subscriber');
$check(hash_equals($boundParentHash,$snapshot('lines','id='.$parent))&&$service->admitContext($active,'5',$sourceUser['username'],$sourceUser['password'],$now)['id']==$parent,'Revoking one source context preserves the unchanged native account and another valid source context');
$check(hash_equals($recordHash,$snapshot('horus_migration_code_records'))&&hash_equals($bindingHash,$snapshot('horus_migration_code_bindings'))&&hash_equals($contractHash,$snapshot('horus_master_activation_contracts')),'Every preserved source record device element and contract byte remains unchanged');
$check(hash_equals($nativeHash,$snapshot('activation_codes'))&&hash_equals($originalHash,$snapshot('lines','id<='.$maxBefore)),'Native activation records and all preexisting subscribers remain byte-for-byte unchanged');
echo 'PASS '.$checks.' real PDO legacy endpoint assertions; synthetic key; disposable socket only'.PHP_EOL;
