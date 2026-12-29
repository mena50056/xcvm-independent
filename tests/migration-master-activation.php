<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Domain/Migration/MasterCodeRecords.php';
require dirname(__DIR__).'/panel/src/Domain/Migration/MasterActivationPolicy.php';
require dirname(__DIR__).'/panel/src/Domain/Migration/MasterCodeActivation.php';
use XcVm\Domain\Migration\MasterCodeRecords;
use XcVm\Domain\Migration\MasterCodeActivation;
function activationCheck(bool $v,string $message): void {if(!$v)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
$socket=getenv('HORUS_MIGRATION_TEST_SOCKET');$database=getenv('HORUS_MIGRATION_TEST_DATABASE');
if(!$socket||$database!=='migration_qa_master_activation')throw new RuntimeException('DISPOSABLE_DATABASE_REQUIRED');
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$scope=hash('sha256','activation-fixture:'.bin2hex(random_bytes(16)));$active=bin2hex(random_bytes(24));$grand=bin2hex(random_bytes(24));$now=1800000000;
MasterCodeRecords::createSchema($pdo);MasterCodeActivation::createSchema($pdo);$service=new MasterCodeActivation($pdo);$store=new MasterCodeRecords($pdo,$scope);
$pdo->exec("INSERT INTO `lines` (username,password,exp_date,enabled,admin_enabled,bouquet) VALUES('fixture-parent','fixture-parent-password',1900000000,1,1,'[1]')");$parent=(int)$pdo->lastInsertId();
$q=$pdo->prepare('INSERT INTO activation_codes (activation_code,subscriber_id,status) VALUES(?,?,2)');$q->execute(['NativeOnly99',$parent]);
$pdo->exec("INSERT INTO `lines` (username,password,exp_date,enabled,admin_enabled) VALUES('fixture-native-stock','fixture-native-stock-password',NULL,0,1)");$nativeStock=(int)$pdo->lastInsertId();
$q=$pdo->prepare('INSERT INTO activation_codes (activation_code,subscriber_id,status) VALUES(?,?,1)');$q->execute(['NativeAliased09',$nativeStock]);$nativeAlias=(int)$pdo->lastInsertId();
$base=['id'=>'1','code'=>'SameCode09','active'=>0,'enabled'=>1,'admin_enabled'=>1,'is_trial'=>0,'user_id'=>null,'start_date'=>null,'expire_date'=>null,'mac'=>null,'serial'=>null,'pool_id'=>'1'];
$specs=[['code_active',$base],['code_grand',array_replace($base,['is_trial'=>1,'mac'=>'["MAC-G"]','serial'=>'SER-G'])],['code_active',array_replace($base,['id'=>'2','code'=>'Mismatch09','mac'=>'MAC-A','serial'=>'SER-A'])],['code_active',array_replace($base,['id'=>'3','code'=>'BoundCode09','active'=>1,'user_id'=>'10','start_date'=>1700000000,'expire_date'=>1900000000,'username'=>'fixture-parent','password'=>'fixture-parent-password'])],['code_active',array_replace($base,['id'=>'4','code'=>'Rollback09'])],['code_active',array_replace($base,['id'=>'5','code'=>'Disabled09','enabled'=>0])],['code_active',array_replace($base,['id'=>'6','code'=>'DupeCode09'])],['code_active',array_replace($base,['id'=>'7','code'=>'DupeCode09'])]];
$specs[]=['code_active',array_replace($base,['id'=>'8','code'=>'WrongPool09'])];
$specs[]=['code_active',array_replace($base,['id'=>'9','code'=>'NativeAliased09'])];
$json=static fn($v):string=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
$records=[];foreach($specs as $i=>[$ns,$raw])$records[]=['source_namespace'=>$ns,'source_ordinal'=>$i+1,'source_body'=>$json($raw)];
$user=['id'=>'10','username'=>'fixture-parent','password'=>'fixture-parent-password','exp_date'=>1900000000,'enabled'=>1,'admin_enabled'=>1];
$template=['member_id'=>null,'bouquet'=>'[1]','allowed_outputs'=>'[1,2]','max_connections'=>1,'is_trial'=>0,'is_restreamer'=>0,'is_mag'=>0,'is_e2'=>0,'is_activecode'=>1];
$pdo->beginTransaction();
try{
    $store->ingest($records,['10'=>['native_id'=>$parent,'source_expiry'=>1900000000]],['code_active:9'=>$nativeAlias]);
    $service->provisionContext($active,$scope,'code_active');$service->provisionContext($grand,$scope,'code_grand');
    foreach($records as $r){$raw=json_decode($r['source_body'],true,512,JSON_THROW_ON_ERROR);$isGrand=$r['source_namespace']==='code_grand';
        $service->putContract($isGrand?$grand:$active,(string)$raw['id'],['source_sha'=>hash('sha256',$r['source_body']),'raw_source_user'=>$raw['id']==='3'?$user:null,'raw_pool'=>['id'=>$raw['id']==='8'?'2':'1','duration'=>$isGrand?7:2,'duration_unit'=>$isGrand?'hours':'days'],'native_subscriber_id'=>$raw['id']==='3'?$parent:null,'line_template'=>array_replace($template,['is_trial'=>$isGrand?1:0,'forced_country'=>$raw['id']==='2'?'AE':null]),'blocked_reasons'=>[]]);
    }
    $pdo->commit();
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
$snapshot=static function(string $table,string $where='1=1')use($pdo):string{return hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` WHERE '.$where.' ORDER BY 1,2,3')->fetchAll(PDO::FETCH_ASSOC)));};
$rawHash=$snapshot('horus_migration_code_records');$bindingHash=$snapshot('horus_migration_code_bindings');$nativeCodes=$snapshot('activation_codes');$originalWhere='id IN('.$parent.','.$nativeStock.')';$original=$snapshot('lines',$originalWhere);
$lineCount=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM `lines`')->fetchColumn();$before=$lineCount();
activationCheck($service->activate('missing-context','SameCode09',[],$now)['status']==='SOURCE_CONTEXT_REQUIRED'&&$lineCount()===$before,'Missing server context cannot create a runtime grant');
activationCheck($service->activate($active,'NativeOnly99',[],$now)['status']==='NOT_FOUND','Source lookup never falls back to native activation codes');
activationCheck($service->activate($active,'samecode09',[],$now)['status']==='NOT_FOUND','Exact source lookup preserves case');
activationCheck($service->activate($active,'SameCode09',['mac'=>'MAC-A','serial'=>'SER-A'],$now,false)['status']==='ACTIVATION_REQUIRED'&&$lineCount()===$before,'Content checks do not start countdowns or create aliases');
activationCheck($service->activate($active,'SameCode09',['mac'=>'','serial'=>''],$now)['status']==='MISSING_DEVICE'&&$lineCount()===$before,'An empty device pair cannot claim stock or lock out its legitimate first device');
activationCheck($service->activate($active,'DupeCode09',[],$now)['reasons']===['AMBIGUOUS_SOURCE_RECORD'],'Duplicate codes inside one namespace require source review');
activationCheck($service->activate($active,'WrongPool09',['mac'=>'MAC-P','serial'=>'SER-P'],$now)['reasons']===['SOURCE_POOL_MAPPING_REVIEW']&&$lineCount()===$before,'A valid but unrelated pool cannot change the original source subscription term');
activationCheck($service->activate($active,'NativeAliased09',['mac'=>'MAC-N','serial'=>'SER-N'],$now)['reasons']===['SOURCE_NATIVE_ACTIVATION_ALIAS_REVIEW']&&$lineCount()===$before,'An existing native activation path cannot receive a second independent runtime grant');
activationCheck($service->activate($active,'Mismatch09',['mac'=>'WRONG','serial'=>'SER-A'],$now)['status']==='DEVICE_MISMATCH'&&$lineCount()===$before,'Original device restrictions are checked before any writes');
$a=$service->activate($active,'SameCode09',['mac'=>'MAC-A','serial'=>'SER-A'],$now);$g=$service->activate($grand,'SameCode09',['mac'=>'MAC-G','serial'=>'SER-G'],$now+10);
activationCheck($a['status']==='SUCCESS'&&$g['status']==='SUCCESS'&&$a['line_id']!==$g['line_id']&&$a['username']!==$g['username'],'Overlapping namespace codes receive independent native runtime identities');
activationCheck($a['expiry']===$now+172800&&$g['expiry']===$now+10+25200&&$a['new_activation']&&$g['new_activation'],'Each stock namespace preserves its own term and first activation instant');
activationCheck(MasterCodeActivation::isRuntimeUsername($a['username'])&&MasterCodeActivation::isRuntimeUsername(strtoupper($a['username']))&&$a['username']!=='fixture-parent'&&$a['password']!=='fixture-parent-password','Reserved runtime credentials never expose the original subscriber login');
$again=$service->activate($active,'SameCode09',['mac'=>'MAC-A','serial'=>'SER-A'],$now+120,false);
activationCheck($again['status']==='SUCCESS'&&!$again['new_activation']&&$again['line_id']===$a['line_id']&&$again['expiry']===$a['expiry']&&$lineCount()===$before+2,'Repeat requests reuse the same alias and cannot restart the countdown');
activationCheck($service->activate($active,'SameCode09',['mac'=>'MAC-A','serial'=>'OTHER'],$now+120)['status']==='DEVICE_MISMATCH','The complete first-device pair remains immutable');
activationCheck($service->admit($a['username'],$a['password'],$now+120)['id']==$a['line_id']&&$service->admit(strtoupper($a['username']),$a['password'],$now+120)===null&&$service->admit($a['username'],'bad',$now+120)===null,'Admission requires the exact scoped credentials, including case');
activationCheck($service->admit($a['username'],$a['password'],$a['expiry'])===null,'The runtime grant expires at the exact original countdown deadline');
$hold=$service->activate($active,'BoundCode09',[],$now);
activationCheck($hold['status']==='SOURCE_REVIEW_REQUIRED'&&in_array('SOURCE_SHARED_SUBSCRIBER_BUDGET_REVIEW',$hold['reasons'],true),'Existing canonical subscribers remain held until shared connection budgets are implemented');
activationCheck($service->activate($active,'Disabled09',[],$now)['status']==='SOURCE_REVIEW_REQUIRED','A disabled source record cannot become a native grant');
$q=$pdo->prepare('UPDATE `lines` SET enabled=0 WHERE id=?');$q->execute([$g['line_id']]);
activationCheck($service->admit($g['username'],$g['password'],$now+120)===null&&$service->activate($grand,'SameCode09',['mac'=>'MAC-G','serial'=>'SER-G'],$now+120)['status']==='SOURCE_REVIEW_REQUIRED','Native alias disable is enforced for login and replay');
$q=$pdo->prepare('UPDATE `lines` SET enabled=1 WHERE id=?');$q->execute([$g['line_id']]);
$q=$pdo->prepare('UPDATE horus_migration_code_bindings SET value_json=? WHERE import_scope=? AND source_namespace=? AND source_id=? AND source_field=? AND element_ordinal=-1');$q->execute(['"ALTERED"',$scope,'code_active','2','mac']);
activationCheck($service->activate($active,'Mismatch09',['mac'=>'MAC-A','serial'=>'SER-A'],$now)['reasons']===['SOURCE_INTEGRITY_REVIEW'],'A changed preserved binding cannot grant access');$q->execute(['"MAC-A"',$scope,'code_active','2','mac']);
$pdo->exec("CREATE TRIGGER migration_master_activation_fail BEFORE INSERT ON horus_master_activation_states FOR EACH ROW BEGIN IF NEW.source_id='4' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic fixture rejection'; END IF; END");
try{try{$service->activate($active,'Rollback09',['mac'=>'MAC-R','serial'=>'SER-R'],$now);throw new LogicException('Injected state failure accepted');}catch(RuntimeException $e){activationCheck($e->getMessage()==='MASTER_ACTIVATION_FAILED'&&!$pdo->inTransaction()&&$lineCount()===$before+2,'A failure after alias insertion rolls back the entire runtime grant');}}finally{$pdo->exec('DROP TRIGGER migration_master_activation_fail');}
$q=$pdo->prepare('UPDATE `lines` SET isp_desc=?,as_number=? WHERE id=?');$q->execute(['fixture-network','64500',$a['line_id']]);
activationCheck($service->admit($a['username'],$a['password'],$now+120)!==null,'Native informational ISP discovery preserves a grant without ISP locking');
$q=$pdo->prepare('UPDATE `lines` SET forced_country=? WHERE id=?');$q->execute(['EG',$a['line_id']]);
activationCheck($service->admit($a['username'],$a['password'],$now+120)!==null,'First-country narrowing preserves an originally unrestricted runtime grant');
$fixed=$service->activate($active,'Mismatch09',['mac'=>'MAC-A','serial'=>'SER-A'],$now);
activationCheck($fixed['status']==='SUCCESS'&&$service->admit($fixed['username'],$fixed['password'],$now+120)['forced_country']==='AE','An explicit source country is materialized unchanged');
$q=$pdo->prepare('UPDATE `lines` SET forced_country=? WHERE id=?');$q->execute(['SA',$fixed['line_id']]);
activationCheck($service->admit($fixed['username'],$fixed['password'],$now+120)===null,'Changing an explicit source country invalidates admission');
$pdo->beginTransaction();try{try{$service->activate($active,'SameCode09',[],$now);throw new LogicException('Nested transaction accepted');}catch(RuntimeException $e){activationCheck($e->getMessage()==='MASTER_ACTIVATION_NESTED_TRANSACTION'&&$pdo->inTransaction(),'Activation cannot commit or roll back its caller transaction');}}finally{$pdo->rollBack();}
$pdo->beginTransaction();$service->provisionContext($active,$scope,'code_active',false);$pdo->commit();
activationCheck($service->activate($active,'SameCode09',['mac'=>'MAC-A','serial'=>'SER-A'],$now)['status']==='SOURCE_CONTEXT_REQUIRED'&&$service->admit($a['username'],$a['password'],$now)===null,'A disabled server context revokes runtime admission');
activationCheck((int)$pdo->query('SELECT enabled FROM `lines` WHERE id='.(int)$a['line_id'])->fetchColumn()===0,'Disabling a context disables its companion native lines in the same transaction');
activationCheck(hash_equals($rawHash,$snapshot('horus_migration_code_records'))&&hash_equals($bindingHash,$snapshot('horus_migration_code_bindings')),'Every immutable source byte, date, credential and device binding remains unchanged');
activationCheck(hash_equals($nativeCodes,$snapshot('activation_codes'))&&hash_equals($original,$snapshot('lines',$originalWhere))&&$lineCount()===$before+3,'Native activation codes and original subscribers, including disabled stock, are unchanged; only three scoped runtime lines were appended');
