<?php
declare(strict_types=1);
foreach(['MasterCodeRecords','MasterActivationPolicy','MasterCodeActivation','LegacyMasterRequest','MasterLegacySelector','MasterLegacyEndpoint','MasterActivationRuntime'] as $class)require dirname(__DIR__).'/panel/src/Domain/Migration/'.$class.'.php';
use XcVm\Domain\Migration\{MasterCodeRecords,MasterCodeActivation,MasterLegacySelector,MasterLegacyEndpoint,MasterActivationRuntime};
$socket=getenv('HORUS_MIGRATION_TEST_SOCKET');$database=getenv('HORUS_MIGRATION_TEST_DATABASE');
if(!$socket||$database!=='migration_qa_master_activation')throw new RuntimeException('DISPOSABLE_DATABASE_REQUIRED');
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('Legacy endpoint fixture: '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;};
$json=static fn(mixed $value):string=>json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
$scope=hash('sha256','legacy-endpoint:'.bin2hex(random_bytes(16)));$grand=bin2hex(random_bytes(24));$active=bin2hex(random_bytes(24));$suffix=bin2hex(random_bytes(5));$now=1800000000;$wireKey='synthetic-legacy-fixture-key';
MasterCodeRecords::createSchema($pdo);MasterCodeActivation::createSchema($pdo);$service=new MasterCodeActivation($pdo);$store=new MasterCodeRecords($pdo,$scope);$selector=new MasterLegacySelector($pdo);
$q=$pdo->prepare('INSERT INTO `lines`(username,password,exp_date,enabled,admin_enabled,bouquet) VALUES(?,?,1900000000,1,1,?)');$q->execute(['legacy-parent-'.$suffix,'legacy-original-'.$suffix,'[1]']);$parent=(int)$pdo->lastInsertId();
$q=$pdo->prepare('INSERT INTO activation_codes(activation_code,subscriber_id,status) VALUES(?,?,2)');$q->execute(['LegacyNative'.$suffix,$parent]);
$base=['id'=>'1','code'=>'12345678','active'=>0,'enabled'=>1,'admin_enabled'=>1,'is_trial'=>0,'user_id'=>null,'start_date'=>null,'expire_date'=>null,'mac'=>null,'serial'=>null,'pool_id'=>'1'];
$specs=[['code_grand',$base,0,''],['code_grand',array_replace($base,['id'=>'2','code'=>'aabbcc001122','pool_id'=>'2']),1,'["family123"]'],['code_grand',array_replace($base,['id'=>'3','code'=>'serialalpha123','pool_id'=>'3']),2,'["family123"]'],['code_grand',array_replace($base,['id'=>'4','code'=>'NotStarted09']),0,''],['code_active',$base,0,'']];
$template=['member_id'=>null,'bouquet'=>'[1]','allowed_outputs'=>'[1,2]','max_connections'=>1,'is_trial'=>0,'is_restreamer'=>0,'is_mag'=>0,'is_e2'=>0,'is_activecode'=>1];$records=[];
foreach($specs as $n=>[$namespace,$raw])$records[]=['source_namespace'=>$namespace,'source_ordinal'=>$n+1,'source_body'=>$json($raw)];
$pdo->beginTransaction();try{
 $store->ingest($records);$service->provisionContext($grand,$scope,'code_grand',true,'master_v1');$service->provisionContext($active,$scope,'code_active',true,'master_v1');
 foreach($specs as $n=>[$namespace,$raw,$type,$unicode])$service->putContract($namespace==='code_grand'?$grand:$active,$raw['id'],['source_sha'=>hash('sha256',$records[$n]['source_body']),'raw_source_user'=>null,'raw_pool'=>['id'=>$raw['pool_id'],'duration'=>$namespace==='code_grand'?2:9,'duration_unit'=>$namespace==='code_grand'?'days':'hours','type'=>$type,'unicode'=>$unicode],'native_subscriber_id'=>null,'line_template'=>$template,'blocked_reasons'=>[]]);
 $pdo->commit();
}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
$snapshot=static fn(string $table,string $where='1=1'):string=>hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` WHERE '.$where.' ORDER BY 1,2,3')->fetchAll(PDO::FETCH_ASSOC)));
$recordHash=$snapshot('horus_migration_code_records');$bindingHash=$snapshot('horus_migration_code_bindings');$contractHash=$snapshot('horus_master_activation_contracts');$nativeHash=$snapshot('activation_codes');$maxBefore=(int)$pdo->query('SELECT MAX(id) FROM `lines`')->fetchColumn();$originalHash=$snapshot('lines','id<='.$maxBefore);
$countLines=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM `lines`')->fetchColumn();$before=$countLines();$catalogCalls=[];$provider='https://provider.invalid/never-disclose';
$catalog=static function(array $line,string $action,array $params)use(&$catalogCalls,$provider):array{
 $catalogCalls[]=['line_id'=>(int)$line['id'],'username'=>$line['username'],'action'=>$action,'params'=>$params];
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
$check($normal['user']!=='legacy-parent-'.$suffix&&$normal['password']!=='legacy-original-'.$suffix,'Legacy endpoint never returns original subscriber credentials');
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
$previous=getenv('HORUS_MASTER_ACTIVATION_CONFIG');putenv('HORUS_MASTER_ACTIVATION_CONFIG');try{$check(MasterActivationRuntime::configuration()===null,'Default configuration leaves legacy compatibility unavailable');}finally{if($previous!==false)putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$previous);}
$controller=file_get_contents(dirname(__DIR__).'/panel/src/Public/Controllers/Api/MasterActiveApiController.php');$check(str_contains($controller,"header('Content-Type: application/octet-stream')")&&str_contains($controller,"header('Cache-Control: no-store')")&&str_contains($controller,"header('X-Content-Type-Options: nosniff')"),'Controller source contract declares binary noncached legacy responses');
$check(str_contains($controller,'if($config===null||$service===null)')&&str_contains($controller,'http_response_code(404)'),'Controller source contract refuses unconfigured compatibility');
$pdo->beginTransaction();$service->provisionContext($grand,$scope,'code_grand',false);$pdo->commit();
$check($service->admit($normal['user'],$normal['password'],$now+120)===null&&$service->admit($macFamily['user'],$macFamily['password'],$now+120)===null,'Disabling the fixed source context revokes its runtime aliases');
$check(($call([], $now+120)['status']??null)===101,'Disabled context cannot reactivate through the legacy endpoint');
$check(hash_equals($recordHash,$snapshot('horus_migration_code_records'))&&hash_equals($bindingHash,$snapshot('horus_migration_code_bindings'))&&hash_equals($contractHash,$snapshot('horus_master_activation_contracts')),'Every preserved source record device element and contract byte remains unchanged');
$check(hash_equals($nativeHash,$snapshot('activation_codes'))&&hash_equals($originalHash,$snapshot('lines','id<='.$maxBefore)),'Native activation records and all preexisting subscribers remain byte-for-byte unchanged');
echo 'PASS '.$checks.' real PDO legacy endpoint assertions; synthetic key; disposable socket only'.PHP_EOL;
