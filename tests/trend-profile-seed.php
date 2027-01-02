<?php
declare(strict_types=1);
/** Only the disposable socket-only native runtime is accepted. No production paths. */
require __DIR__.'/native-trend-bootstrap.php';
use XcVm\Domain\Migration\{MasterCodeRecords,MasterCodeActivation,LegacyMasterRequest};
use XcVm\Domain\Activation\ActivationProfiles;
use XcVm\Domain\Bouquet\BouquetService;
$directory=$nativeWork.'/trend-profile';if(!is_dir($directory))mkdir($directory,0700);
$file=$directory.'/fixture.private.json';$command=$argv[1]??'seed';$input=json_decode(stream_get_contents(STDIN)?:'{}',true,64,JSON_THROW_ON_ERROR);
$json=static fn(mixed $v):string=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
$fixture=is_file($file)?json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR):null;$pdo=$nativePdo;
if($command==='seed'){
 if($fixture!==null)throw new RuntimeException('OWNED_PROFILE_ALREADY_SEEDED');
 $port=$input['http_port']??0;if(!is_int($port)||$port<1024||$port>65535)throw new RuntimeException('OWNED_HTTP_PORT_REQUIRED');
 $categories=[];$ids=['channel'=>[],'movie'=>[],'series'=>[]];$sparse=[];
 $q=$pdo->prepare('INSERT INTO streams_categories(category_type,category_name,cat_order) VALUES(?,?,?)');
 foreach(['channel'=>'live','movie'=>'movie','series'=>'series'] as $mode=>$kind){$q->execute([$kind,'Owned profile '.$mode,1]);$categories[$mode]=(int)$pdo->lastInsertId();$q->execute([$kind,'Owned sparse '.$mode,2]);$sparse[$mode]=(int)$pdo->lastInsertId();}
 $stream=$pdo->prepare('INSERT INTO streams(type,category_id,stream_display_name,stream_source,stream_icon,movie_properties,target_container,`order`,direct_source,year) VALUES(?,?,?,?,?,?,?,?,?,?)');
 $series=$pdo->prepare('INSERT INTO streams_series(title,category_id,cover,genre,plot,`cast`,rating,release_date,year,last_modified,backdrop_path,youtube_trailer) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
 $pdo->beginTransaction();try{
 foreach(['channel','movie','series'] as $mode)for($i=0;$i<5010;$i++){
  $cats=[$categories[$mode]];if(in_array($i,[4999,5001,5003,5005,5007],true))$cats[]=$sparse[$mode];
  $name='Owned '.$mode.' '.str_pad((string)$i,5,'0',STR_PAD_LEFT);
  if($mode==='series')$series->execute([$name,$json($cats),'','Synthetic genre','Synthetic plot','Synthetic cast',8,'2020-01-01',null,1700000000,'[]','']);
  else $stream->execute([$mode==='channel'?1:2,$json($cats),$name,$json(['https://provider.example.invalid/NEVER_FORWARD']), '',$json(['rating'=>7.5,'genre'=>'Synthetic genre','plot'=>'Synthetic plot']),$mode==='channel'?'ts':'mkv',$i,1,null]);
  $ids[$mode][]=(int)$pdo->lastInsertId();
 }
 $q=$pdo->prepare('INSERT INTO bouquets(bouquet_name,bouquet_channels,bouquet_movies,bouquet_series,bouquet_radios) VALUES(?,?,?,?,?)');$q->execute(['Owned Trend profile',$json($ids['channel']),$json($ids['movie']),$json($ids['series']),'[]']);$bouquet=(int)$pdo->lastInsertId();
 $pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
 MasterCodeRecords::createSchema($pdo);MasterCodeActivation::createSchema($pdo);
 $context=substr(hash('sha256','trend-profile:'.$nativeWork),0,48);$scope=hash('sha256','trend-profile-scope:'.$nativeWork);$key='synthetic-trend-local-profile-key';$code='883900000001';
 $raw=['id'=>'42','code'=>$code,'active'=>0,'enabled'=>1,'admin_enabled'=>1,'user_id'=>null,'start_date'=>null,'expire_date'=>null,'mac'=>null,'serial'=>null,'pool_id'=>'8899'];$body=$json($raw);
 $store=new MasterCodeRecords($pdo,$scope);$activation=new MasterCodeActivation($pdo);$pdo->beginTransaction();try{
 $store->ingest([['source_namespace'=>'code_grand','source_ordinal'=>42,'source_body'=>$body]],[],[]);$activation->provisionContext($context,$scope,'code_grand');
 $activation->putContract($context,'42',['source_sha'=>hash('sha256',$body),'raw_source_user'=>null,'raw_pool'=>['id'=>'8899','name'=>'Owned profile pool','duration'=>2,'duration_unit'=>'days','type'=>0,'unicode'=>''],'native_subscriber_id'=>null,'line_template'=>['member_id'=>2,'bouquet'=>'['.$bouquet.']','allowed_outputs'=>'[1,2,3]','max_connections'=>2,'package_id'=>(int)$nativeFixture['package_id'],'is_trial'=>0,'is_restreamer'=>0,'is_mag'=>0,'is_e2'=>0,'is_activecode'=>1],'blocked_reasons'=>[]]);$pdo->commit();
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
 $config=['schema'=>1,'enabled'=>true,'path'=>'/api/active','profile'=>'master_v1','context_id'=>$context,'wire_key'=>$key,'response_profile'=>'trend_local_v1'];$configPath=$directory.'/config.private.json';file_put_contents($configPath,$json($config));chmod($configPath,0600);
 // Explicit fixture caches are complete and synthetic; no background cache jobs.
 $bouquets=BouquetService::getAll(true);file_put_contents(CACHE_TMP_PATH.'bouquets',igbinary_serialize($bouquets));
 $map=@igbinary_unserialize((string)@file_get_contents(CACHE_TMP_PATH.'category_map'));if(!is_array($map))$map=[];$map[$bouquet]=array_merge(array_values($categories),array_values($sparse));file_put_contents(CACHE_TMP_PATH.'category_map',igbinary_serialize($map));
 $cats=$pdo->query('SELECT * FROM streams_categories ORDER BY cat_order,id')->fetchAll(PDO::FETCH_ASSOC);file_put_contents(CACHE_TMP_PATH.'categories',igbinary_serialize($cats));
 $profiles=ActivationProfiles::app();$profiles->storeKey('owned_trend_profile',$key);$existing=null;foreach($profiles->list() as $candidate)if($candidate['server_id']===1)$existing=$candidate;
 $routes=$existing['routes']??[];$routes[]=['name'=>'Owned profile route','host'=>'127.0.0.1','port'=>$port,'path'=>'/owned/profile/active','protocol'=>'http','backend'=>'imported_trend_v1','scope'=>'all','group_ids'=>[],'pool_ids'=>[],'context_id'=>$context,'key_ref'=>'owned_trend_profile','enabled'=>true,'tls_certificate'=>'auto'];
 $node=$profiles->save($existing['id']??0,['name'=>'Owned local profile HTTP','server_id'=>1,'server_ip'=>'127.0.0.1','enabled'=>true,'routes'=>$routes],$existing['revision']??'');
 $fixture=['context'=>$context,'scope'=>$scope,'key'=>$key,'code'=>$code,'categories'=>$categories,'sparse'=>$sparse,'ids'=>$ids,'bouquet_id'=>$bouquet,'config_path'=>$configPath,'node_id'=>$node['id']];file_put_contents($file,$json($fixture));chmod($file,0600);
 $output=['seeded'=>true,'rows_per_kind'=>5010];
}elseif($fixture===null)throw new RuntimeException('OWNED_PROFILE_REQUIRED');
elseif($command==='wire'){
 $params=['mode'=>'active','code'=>$fixture['code'],'mac'=>'02:75:00:00:00:01','sn'=>'OWNED-TREND-PROFILE'];$params=array_replace($params,$input['params']??[]);
 $output=['frame'=>strtr(base64_encode(LegacyMasterRequest::encodeResponse($params,$fixture['key'])),['+'=>'!','/'=>')','='=>'('])];
}elseif($command==='decode'){
 $binary=base64_decode($input['body_base64']??'',true);if($binary===false||strlen($binary)>33554432)throw new RuntimeException('OWNED_RESPONSE_REQUIRED');$method=new ReflectionMethod(LegacyMasterRequest::class,'xorBytes');$output=['decoded'=>json_decode($method->invoke(null,$binary,$fixture['key']),true,64,JSON_THROW_ON_ERROR)];
}elseif($command==='snapshot'){
 $q=$pdo->prepare('SELECT s.source_id,l.id,l.enabled,l.admin_enabled,l.exp_date,l.username,l.password,l.max_connections,l.bouquet,s.claimed_mac,s.claimed_serial FROM horus_master_activation_states s JOIN `lines` l ON l.id=s.alias_line_id WHERE s.import_scope=?');$q->execute([$fixture['scope']]);$line=$q->fetch(PDO::FETCH_ASSOC);
 $output=['line'=>$line?:null,'source_sha'=>hash('sha256',serialize($pdo->query('SELECT * FROM horus_migration_code_records ORDER BY import_scope,source_namespace,source_id')->fetchAll(PDO::FETCH_ASSOC))),'contracts_sha'=>hash('sha256',serialize($pdo->query('SELECT * FROM horus_master_activation_contracts ORDER BY import_scope,source_namespace,source_id')->fetchAll(PDO::FETCH_ASSOC)))];
}elseif($command==='toggle'){
 if(!is_bool($input['enabled']??null))throw new RuntimeException('OWNED_BOOLEAN_REQUIRED');$q=$pdo->prepare('UPDATE `lines` l JOIN horus_master_activation_states s ON l.id=s.alias_line_id SET l.enabled=? WHERE s.import_scope=?');$q->execute([$input['enabled']?1:0,$fixture['scope']]);$output=['updated'=>$q->rowCount()];
}else throw new RuntimeException('OWNED_PROFILE_COMMAND_REQUIRED');
echo $json(['trend_profile_seed_ok'=>true,'production_contacted'=>false]+$output)."\n";
