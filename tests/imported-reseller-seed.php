<?php
declare(strict_types=1);
/** Disposable native Unix-socket fixture only. Reusable by real HTTP tests. */
require_once __DIR__.'/native-trend-bootstrap.php';
use XcVm\Domain\Migration\{MasterCodeRecords,MasterCodeActivation};
$importedDirectory=$nativeWork.'/reseller-api';if(!is_dir($importedDirectory))mkdir($importedDirectory,0700);
$importedFixturePath=$importedDirectory.'/fixture.private.json';
if(is_file($importedFixturePath)){
    $importedFixture=json_decode(file_get_contents($importedFixturePath),true,64,JSON_THROW_ON_ERROR);putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$importedDirectory.'/config.private.json');
}else{
    $pdo=$nativePdo;$now=time();$json=static fn(mixed $v):string=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    $pdo->exec(file_get_contents($nativeApp.'/panel/src/migrations/database/up/105_imported_reseller_api.sql'));
    MasterCodeRecords::createSchema($pdo);MasterCodeActivation::createSchema($pdo);
    $insert=$pdo->prepare('INSERT IGNORE INTO users(id,username,password,member_group_id,credits,status,owner_id,lang) VALUES(?,?,?,2,100,1,0,?)');
    foreach([700001,700002] as $id)$insert->execute([$id,'imported_reseller_qa_'.$id,password_hash(bin2hex(random_bytes(16)),PASSWORD_BCRYPT),'en']);
    $context=substr(hash('sha256','imported-reseller-context:'.$nativeWork),0,48);$scope=hash('sha256','imported-reseller-scope:'.$nativeWork);$namespace='code_grand';
    $store=new MasterCodeRecords($pdo,$scope);$activation=new MasterCodeActivation($pdo);$records=[];$bodies=[];$codes=[];$package=(int)$nativeFixture['package_id'];
    foreach(['owned'=>['77101','883100000001',700001],'other'=>['77102','883100000002',700002]] as $label=>[$id,$code,$owner]){
        $raw=['id'=>$id,'code'=>$code,'active'=>0,'enabled'=>1,'admin_enabled'=>1,'user_id'=>null,'start_date'=>null,'expire_date'=>null,'mac'=>null,'serial'=>null,'pool_id'=>'700001','owner'=>999999];
        $body=$json($raw);$records[]=['source_namespace'=>$namespace,'source_ordinal'=>$id,'source_body'=>$body];$bodies[$id]=[$body,$owner];$codes[$label]=['id'=>$id,'code'=>$code,'owner'=>$owner];
    }
    $pdo->beginTransaction();try{
        $activation->provisionContext($context,$scope,$namespace);$store->ingest($records,[],[]);
        foreach($bodies as $id=>[$body,$owner])$activation->putContract($context,(string)$id,['source_sha'=>hash('sha256',$body),'raw_source_user'=>null,'raw_pool'=>['id'=>'700001','name'=>'Synthetic imported fixture','duration'=>2,'duration_unit'=>'days','type'=>0,'unicode'=>''],'native_subscriber_id'=>null,'line_template'=>['member_id'=>$owner,'bouquet'=>'['.(int)$nativeFixture['bouquet_id'].']','allowed_outputs'=>'[1,2,3]','max_connections'=>2,'package_id'=>$package,'is_trial'=>0,'is_restreamer'=>0,'is_mag'=>0,'is_e2'=>0,'is_activecode'=>1],'blocked_reasons'=>[]]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $key='synthetic-imported-reseller-key-only';$config=['schema'=>1,'enabled'=>true,'path'=>'/api/active','profile'=>'master_v1','context_id'=>$context,'wire_key'=>$key];$configPath=$importedDirectory.'/config.private.json';file_put_contents($configPath,$json($config));chmod($configPath,0600);putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$configPath);
    $importedFixture=['context'=>$context,'scope'=>$scope,'namespace'=>$namespace,'config_path'=>$configPath,'key'=>$key,'owner_id'=>700001,'other_id'=>700002,'package_id'=>$package,'codes'=>$codes];file_put_contents($importedFixturePath,$json($importedFixture));chmod($importedFixturePath,0600);
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__)echo json_encode(['imported_reseller_seeded'=>true,'production_contacted'=>false])."\n";
