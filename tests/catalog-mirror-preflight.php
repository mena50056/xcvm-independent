<?php
declare(strict_types=1);

// This regression can only run on the private-socket disposable SQL fixture.
$socket=(string)getenv('HORUS_CATALOG_TEST_SOCKET');$database=(string)getenv('HORUS_CATALOG_TEST_DATABASE');$directory=realpath(dirname($socket));
if($database!=='catalog_mirror_preflight_qa'||!$directory||dirname($directory)!==realpath(sys_get_temp_dir())||!preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D',basename($directory))||basename($socket)!=='mysql.sock'||is_link($socket)||!file_exists($socket))throw new RuntimeException('DISPOSABLE_PREFLIGHT_DATABASE_REQUIRED');
require dirname(__DIR__).'/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\{Store,Engine,Client,Normalizer,Importer};
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$state=$directory.'/preflight-state';$store=new Store($state);$checks=0;
function preflightCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function preflightBusiness(PDO $pdo):array{
    $tables=['streams','streams_series','streams_categories','streams_episodes','streams_servers','streams_options','bouquets','users','lines','servers','settings','signals','queue'];$out=[];
    foreach($tables as $table){$rows=array_map('serialize',$pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC));sort($rows,SORT_STRING);$out[$table]=hash('sha256',serialize($rows));}
    return $out;
}
function preflightPrepared(Store $store,PDO $pdo,string $name,int $size,?array $lastOverride=null,?string $lastName=null):array{
    $source=$store->save(['name'=>$name,'url'=>'https://fixture.example','username'=>'NO_NETWORK','password'=>'FIXTURE','refresh_minutes'=>0,'content_types'=>['live']]);
    $preview=$store->queue($source['id'],'preview');$raw=$store->rawJob($preview['id']);
    $category=Normalizer::category('live',['category_id'=>'9','category_name'=>'Preflight fixture'],1);
    $base=Normalizer::item('live',['stream_id'=>'1','name'=>'Fixture live','category_id'=>'9'],1);
    $store->db->beginTransaction();try{
        $store->record($raw['snapshot'],$category);
        for($i=1;$i<=$size;$i++){$item=$base;$item['id']=(string)$i;$item['name']=$lastName!==null&&$i===$size?$lastName:'Fixture live '.$i;$item['position']=$i;$store->record($raw['snapshot'],$item);}
        $store->db->commit();
    }catch(Throwable $e){if($store->db->inTransaction())$store->db->rollBack();throw $e;}
    $token=$store->planReady($raw,['live'=>$size,'movie'=>0,'series'=>0,'episode'=>0,'categories'=>1]);
    if($lastOverride!==null){
        $draft=$store->addition()->draft($source['id'],$preview['id'],$token);
        $draft=$store->addition()->save(['draft'=>$draft['draft'],'version'=>$draft['version'],'defaults'=>['live'=>['mode'=>'direct']],'items'=>[['kind'=>'live','id'=>(string)$size,'settings'=>$lastOverride]]]);
        $job=$store->queue($source['id'],'import',$token,['draft'=>$draft['draft'],'version'=>$draft['version']]);
    }else $job=$store->queue($source['id'],'import',$token);
    $store->prepareCategoryReview($job['id'],$pdo);$review=$store->categoryReview($job['id']);
    if($review['pending']??0)$store->approveCategories($job['id'],[],true,$review['token'],$pdo);
    else {
        // The summary's pending key is implementation-private; inspecting state
        // keeps this fixture compatible with an already auto-approved category.
        $current=$store->rawJob($job['id']);
        if($current['state']==='awaiting_approval')$store->approveCategories($job['id'],[],true,$review['token'],$pdo);
    }
    return ['source'=>$source,'job'=>$job,'snapshot'=>$raw['snapshot']];
}
$clients=static function(array $credentials):Client{return new Client($credentials,static function():array{throw new RuntimeException('UNEXPECTED_PROVIDER_NETWORK_REQUEST');});};
$tick=static function(string $id,int $limit=50)use($state,$pdo,$clients):array{
    $fresh=new Store($state);(new Engine($fresh,$pdo,$clients,null,static function():void{},static fn()=>false))->work(1.0,$limit);return $fresh->rawJob($id);
};
$business=preflightBusiness($pdo);
$large=preflightPrepared($store,$pdo,'Large resumed legacy job',58000);
$first=$tick($large['job']['id']);$firstCursor=json_decode($first['cursor'],true,32,JSON_THROW_ON_ERROR);
preflightCheck($first['id']===$large['job']['id']&&$first['phase']==='preflight'&&$first['state']==='running','A legacy 58,000-item content job enters resumable preflight without being replaced or restarted');
preflightCheck(($firstCursor['offset']??0)>0||($firstCursor['kind']??0)>0,'The first bounded call persists validation progress instead of returning to content offset zero');
preflightCheck((int)($firstCursor['offset']??0)<=500,'A fifty-write worker limits its validation scan to five hundred records');
preflightCheck(preflightBusiness($pdo)===$business,'Large-job preflight creates no category, content, bouquet or account writes');
$second=$tick($large['job']['id']);$secondCursor=json_decode($second['cursor'],true,32,JSON_THROW_ON_ERROR);
preflightCheck($second['id']===$first['id']&&$secondCursor!==$firstCursor&&$second['phase']==='preflight','A fresh worker continues the same validation cursor rather than rescanning the entire catalog');
preflightCheck(preflightBusiness($pdo)===$business,'Repeated bounded preflight calls leave existing business data unchanged');
// End only this fixture's held job so another guarded fixture can be scheduled.
$store->change($large['job']['id'],['state'=>'failed','error'=>'MIRROR_FIXTURE_FINISHED']);

$invalid=preflightPrepared($store,$pdo,'Invalid final profile',2501,['mode'=>'protected','servers'=>[['id'=>999999,'parent_id'=>0,'on_demand'=>false]]]);
$seen=0;$last=null;
for($i=0;$i<120;$i++){
    $last=$tick($invalid['job']['id'],50);
    if($last['phase']==='preflight')$seen++;
    preflightCheck(preflightBusiness($pdo)===$business,'Validation batch '.$i.' cannot publish business rows before every selected profile is valid');
    if($last['state']==='failed')break;
    if($last['state']==='succeeded'||$last['phase']==='content')throw new RuntimeException('INVALID_FINAL_PROFILE_REACHED_CONTENT');
}
preflightCheck($seen>1&&$last['state']==='failed'&&$last['error']==='MIRROR_ADDITION_SERVER_INVALID','An invalid final item is eventually rejected across multiple preflight calls');
preflightCheck(preflightBusiness($pdo)===$business,'Rejecting a late invalid profile leaves all preexisting rows unchanged');

$invalidName=preflightPrepared($store,$pdo,'Invalid final name',301,null,'Unsupported emoji 😀');
$nameSeen=0;$last=null;
for($i=0;$i<40;$i++){
    $last=$tick($invalidName['job']['id'],25);if($last['phase']==='preflight')$nameSeen++;
    if(preflightBusiness($pdo)!==$business)throw new RuntimeException('LATE_INVALID_NAME_MODIFIED_BUSINESS');
    if($last['state']==='failed')break;
    if($last['state']==='succeeded'||$last['phase']==='content')throw new RuntimeException('INVALID_FINAL_NAME_REACHED_CONTENT');
}
preflightCheck($nameSeen>1&&$last['state']==='failed'&&$last['error']==='MIRROR_UNSUPPORTED_TEXT','Identity validation remains whole-job safe when an unrepresentable name appears on a later page');

$policyJob=preflightPrepared($store,$pdo,'Policy changed during validation',201,['include'=>true]);
$policy=false;
$policyTick=static function()use($state,$pdo,$clients,$policyJob,&$policy):array{$fresh=new Store($state);(new Engine($fresh,$pdo,$clients,null,static function():void{},static fn()=>$policy))->work(1.0,2);return $fresh->rawJob($policyJob['job']['id']);};
$held=$policyTick();preflightCheck($held['phase']==='preflight'&&preflightBusiness($pdo)===$business,'A configured Direct library can pause safely in bounded validation before any content write');
$policy=true;$blocked=$policyTick();
preflightCheck($blocked['state']==='failed'&&$blocked['error']==='MIRROR_PROXY_REQUIRED'&&preflightBusiness($pdo)===$business,'Enabling forced proxy during preflight blocks a previously seen Direct profile before content writes');

$valid=preflightPrepared($store,$pdo,'Valid bounded import',151);
$validationTicks=0;$validation=true;
for($i=0;$i<100;$i++){
    $last=$tick($valid['job']['id'],$validation?2:100);
    if($last['state']==='failed')throw new RuntimeException('VALID_PREFLIGHT_JOB_FAILED_'.$last['error']);
    if($last['phase']==='preflight'){$validationTicks++;if(preflightBusiness($pdo)!==$business)throw new RuntimeException('VALID_PREFLIGHT_PUBLISHED_TOO_EARLY');}else $validation=false;
    if($last['state']==='succeeded')break;
}
preflightCheck($validationTicks>1&&$last['state']==='succeeded','A valid library finishes all validation chunks and still completes normal content/cache phases');
$q=$pdo->prepare('SELECT COUNT(*) FROM catalog_mirror_items WHERE source_uuid=? AND kind="live"');$q->execute([$store->source($valid['source']['id'])['uuid']]);
preflightCheck((int)$q->fetchColumn()===151,'Successful preflight produces one owned row per selected item without duplicates');
echo json_encode(['accepted'=>true,'preflight_sql_checks'=>$checks,'large_catalog'=>58000,'late_invalid_item_before_business_writes'=>true,'legacy_job_identity_preserved'=>true,'private_socket_only'=>true,'production_touched'=>false]).PHP_EOL;
