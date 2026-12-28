<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Domain/Migration/MasterCodeRecords.php';
use XcVm\Domain\Migration\MasterCodeRecords;
function recordCheck(bool $value,string $message): void {if(!$value)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
$socket=getenv('HORUS_MIGRATION_TEST_SOCKET');$database=getenv('HORUS_MIGRATION_TEST_DATABASE');
if(!$socket||!in_array($database,['migration_qa_master_records','migration_qa_master_records_retry'],true))throw new RuntimeException('DISPOSABLE_DATABASE_REQUIRED');
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$scope=hash('sha256','master-code-records:'.bin2hex(random_bytes(16)));$store=new MasterCodeRecords($pdo,$scope);
MasterCodeRecords::createSchema($pdo);
$pdo->exec("INSERT INTO `lines`(username,password,exp_date,enabled) VALUES('master-record-fixture','fixture-password',1900000000,0)");$fixtureLine=(int)$pdo->lastInsertId();
$q=$pdo->prepare('INSERT INTO activation_codes(activation_code,subscriber_id,status) VALUES(?,?,1)');$q->execute(['MiXeD9',$fixtureLine]);$fixtureCode=(int)$pdo->lastInsertId();
$native=[];foreach(['users','lines','activation_codes'] as $table)$native[$table]=hash('sha256',json_encode($pdo->query('SELECT * FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));
$body=static fn(array $raw):string=>json_encode($raw,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
$record=static fn(string $ns,int $ordinal,array $raw):array=>['source_namespace'=>$ns,'source_ordinal'=>$ordinal,'source_body'=>$body($raw)];
$base=['id'=>'1','code'=>'001234','user_id'=>'10','active'=>'1','enabled'=>'1','admin_enabled'=>'1','is_trial'=>'0','start_date'=>'2023-11-14 22:13:20','expire_date'=>'1800000000','mac'=>'["MAC-A","MAC-B"]','serial'=>['SERIAL-A',null,'SERIAL-B'],'username'=>'private-source-user','password'=>'private-source-password'];
$records=[$record('code_active',1,$base),$record('code_grand',1,array_replace($base,['is_trial'=>'1','expire_date'=>'1800000001']))];
for($n=2;$n<=6;$n++)$records[]=$record('code_active',$n,array_replace($base,['id'=>(string)$n,'code'=>'70000'.$n,'expire_date'=>(string)(1800000000+$n)]));
$records[]=$record('code_active',7,['id'=>'7','code'=>'MiXeD9','user_id'=>null,'enabled'=>null,'admin_enabled'=>null]);
$records[]=$record('code_active',8,['id'=>'8','code'=>'mixed9','user_id'=>'']);
$records[]=$record('code_active',9,['id'=>'9','code'=>'123','user_id'=>null]);
$records[]=$record('code_active',10,['id'=>'10','code'=>'dupe001','user_id'=>null,'is_trial'=>0]);
$records[]=$record('code_active',11,['id'=>'11','code'=>'dupe001','user_id'=>null,'is_trial'=>1]);
$records[]=$record('code_active',12,['id'=>'12','code'=>'000000','user_id'=>'-1']);
$records[]=$record('code_active',13,['id'=>'13','code'=>'000001','user_id'=>'garbage']);
$records[]=$record('code_active',14,['id'=>'14','code'=>' 001234 ','user_id'=>null]);
$map=['10'=>['native_id'=>$fixtureLine,'source_expiry'=>1900000000]];$aliases=['code_active:7'=>$fixtureCode];
try{
    try{$store->ingest($records,$map,$aliases);throw new LogicException('Missing transaction accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_TRANSACTION_REQUIRED','A caller-owned transaction is mandatory');}
    $pdo->beginTransaction();
    try{MasterCodeRecords::createSchema($pdo);throw new LogicException('DDL in transaction accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_DDL_TRANSACTION'&&$pdo->inTransaction(),'Schema creation cannot commit a caller transaction');}
    $first=$store->ingest($records,$map,$aliases);recordCheck($pdo->inTransaction(),'Ingest leaves commit ownership with its caller');
    recordCheck($first['inserted']===15&&$first['records']===15&&$first['expiry_conflicts']===7,'Every source row survives and seven distinct expiry differences remain diagnostic');
    $again=$store->ingest($records,$map,$aliases);recordCheck($again['inserted']===0&&$again['existing']===15,'Identical source rows and mappings replay idempotently');
    $tamper=$pdo->prepare('UPDATE horus_migration_code_records SET activation_code=? WHERE import_scope=? AND source_namespace=? AND source_id=?');$tamper->execute(['changed-index',$scope,'code_active','1']);
    try{$store->ingest([$records[0]],$map,$aliases);throw new LogicException('Changed lookup column accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_SOURCE_CHANGED','Replay verifies the indexed code bytes as well as the unchanged source body');}
    $tamper->execute([$base['code'],$scope,'code_active','1']);
    $bindingUpdate=$pdo->prepare('UPDATE horus_migration_code_bindings SET value_json=? WHERE import_scope=? AND source_namespace=? AND source_id=? AND source_field=? AND element_ordinal=?');$bindingUpdate->execute(['"ALTERED"',$scope,'code_active','1','mac',0]);
    try{$store->ingest([$records[0]],$map,$aliases);throw new LogicException('Altered binding accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_SOURCE_CHANGED','Replay rejects altered binding JSON bytes');}
    $bindingUpdate->execute(['"MAC-A"',$scope,'code_active','1','mac',0]);
    $bindingDelete=$pdo->prepare('DELETE FROM horus_migration_code_bindings WHERE import_scope=? AND source_namespace=? AND source_id=? AND source_field=? AND element_ordinal=?');$bindingDelete->execute([$scope,'code_active','1','mac',0]);
    try{$store->ingest([$records[0]],$map,$aliases);throw new LogicException('Missing binding accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_SOURCE_CHANGED','Replay rejects a missing binding without silently recreating it');}
    $bindingInsert=$pdo->prepare('INSERT INTO horus_migration_code_bindings VALUES(?,?,?,?,?,?)');$bindingInsert->execute([$scope,'code_active','1','mac',0,'"MAC-A"']);$bindingInsert->execute([$scope,'code_active','1','mac',99,'"EXTRA"']);
    try{$store->ingest([$records[0]],$map,$aliases);throw new LogicException('Extra binding accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_SOURCE_CHANGED','Replay rejects an additional unrecognized binding row');}
    $bindingDelete->execute([$scope,'code_active','1','mac',99]);recordCheck($store->ingest([$records[0]],$map,$aliases)['existing']===1,'Replay succeeds only after the exact original binding set is restored');
    $q=$pdo->prepare('SELECT * FROM horus_migration_code_records WHERE import_scope=? ORDER BY source_namespace,source_ordinal');$q->execute([$scope]);$saved=$q->fetchAll(PDO::FETCH_ASSOC);$original=[];
    foreach($records as $r){$raw=json_decode($r['source_body'],true,512,JSON_THROW_ON_ERROR);$original[$r['source_namespace'].':'.$raw['id']]=$r;}
    foreach($saved as $row){$r=$original[$row['source_namespace'].':'.$row['source_id']];recordCheck($row['source_body']===$r['source_body']&&hash_equals($row['source_sha'],hash('sha256',$r['source_body'],true)),'Stored source JSON bytes and row digest are unchanged');}
    $q=$pdo->prepare('SELECT original_expiry_json,canonical_expiry_json FROM horus_migration_code_records WHERE import_scope=? AND source_namespace=? AND source_id=?');$q->execute([$scope,'code_active','1']);$expiry=$q->fetch(PDO::FETCH_ASSOC);
    recordCheck(json_decode($expiry['original_expiry_json'],true)['expire_date']['value']==='1800000000'&&json_decode($expiry['canonical_expiry_json'],true)['value']===1900000000,'Per-code expiry string and canonical subscriber integer remain separate and exactly typed');
    recordCheck($store->resolve('001234')['status']==='SOURCE_CONTEXT_REQUIRED','Unscoped cross-namespace collision fails closed');
    $a=$store->resolve('001234','code_active');$g=$store->resolve('001234','code_grand');recordCheck($a['status']==='SOURCE_RECORD'&&$g['status']==='SOURCE_RECORD'&&$a['source_namespace']!==$g['source_namespace'],'Explicit source contexts preserve independent original records');
    recordCheck($store->resolve('dupe001','code_active')['status']==='AMBIGUOUS_SOURCE_RECORD'&&$store->resolve('dupe001')['status']==='AMBIGUOUS_SOURCE_RECORD','Differing rows inside one namespace never select a first record');
    recordCheck($store->resolve('MiXeD9','code_active')['source_id']==='7'&&$store->resolve('mixed9','code_active')['source_id']==='8'&&$store->resolve('MIXED9','code_active')['status']==='NOT_FOUND','Binary lookup preserves case instead of uppercasing source codes');
    recordCheck($store->resolve('001234','code_active')['source_id']==='1'&&$store->resolve('1234','code_active')['status']==='NOT_FOUND'&&$store->resolve(' 001234 ','code_active')['source_id']==='14','Leading zeros and surrounding source bytes are never trimmed');
    $short=$store->resolve('123','code_active');recordCheck($short['status']==='SOURCE_RECORD'&&in_array('CODE_FORMAT_REVIEW',$short['review_reasons'],true)&&!$short['redemption_supported'],'An invalid short legacy code is retained without becoming redeemable');
    $alias=$store->resolve('MiXeD9','code_active');recordCheck($alias['native_activation_id']===$fixtureCode&&$alias['native_alias_metadata_only']&&!$alias['redemption_supported']&&$alias['native_api_unchanged'],'Native aliases are metadata only and never a new redemption fallback');
    foreach(['000000','000001'] as $invalid)recordCheck(in_array('SOURCE_SUBSCRIBER_ID_INVALID',$store->resolve($invalid,'code_active')['review_reasons'],true),'Malformed subscriber identities remain explicit review reasons');
    foreach(['MiXeD9','mixed9'] as $unused)recordCheck(!in_array('SOURCE_SUBSCRIBER_ID_INVALID',$store->resolve($unused,'code_active')['review_reasons'],true),'NULL and empty source subscriber IDs remain unused instead of invalid');
    $dateRecords=[$record('code_active',20,['id'=>'20','code'=>'date001','user_id'=>'10','expire_date'=>'2030-03-17 17:46:40']),$record('code_active',21,['id'=>'21','code'=>'date002','user_id'=>'10','expire_date'=>'not-a-date']),$record('code_active',22,['id'=>'22','code'=>'bound01','user_id'=>null,'active'=>1])];
    $dates=$store->ingest($dateRecords,$map);recordCheck($dates['expiry_conflicts']===0&&!in_array('SUBSCRIBER_EXPIRY_CONFLICT',$store->resolve('date001','code_active')['review_reasons'],true),'Strict UTC date and equal numeric epoch compare without a false expiry conflict');
    recordCheck(in_array('SOURCE_EXPIRY_UNPARSEABLE',$store->resolve('date002','code_active')['review_reasons'],true),'Unknown date formats remain reviewable without guessing or converting source values');
    recordCheck(in_array('SOURCE_SUBSCRIBER_MISSING',$store->resolve('bound01','code_active')['review_reasons'],true)&&!in_array('SOURCE_SUBSCRIBER_MISSING',$store->resolve('mixed9','code_active')['review_reasons'],true),'A bound code without a subscriber is reviewed while unused NULL bindings are legitimate stock');
    try{$store->ingest([$record('code_active',23,['id'=>'23','code'=>'different-code','user_id'=>null])],[],['code_active:23'=>$fixtureCode]);throw new LogicException('Incorrect native alias accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_NATIVE_ALIAS_MISMATCH','A native alias must match the exact original code bytes');}
    try{$store->ingest([$record('code_active',24,['id'=>'24','code'=>'missing-line','user_id'=>'99'])],['99'=>['native_id'=>4294967295,'source_expiry'=>null]]);throw new LogicException('Missing native line accepted');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_NATIVE_LINE_MISSING','Subscriber mappings must reference an existing native line');}
    $q=$pdo->prepare('SELECT source_field,element_ordinal,value_json FROM horus_migration_code_bindings WHERE import_scope=? AND source_namespace=? AND source_id=? ORDER BY source_field,element_ordinal');$q->execute([$scope,'code_active','1']);$bindings=$q->fetchAll(PDO::FETCH_ASSOC);
    recordCheck(count($bindings)===7,'Both original binding fields and all five list elements survive');
    $by=[];foreach($bindings as $b)$by[$b['source_field'].':'.$b['element_ordinal']]=json_decode($b['value_json'],true,512,JSON_THROW_ON_ERROR);
    recordCheck($by['mac:-1']===$base['mac']&&$by['mac:0']==='MAC-A'&&$by['mac:1']==='MAC-B'&&array_key_exists('serial:1',$by)&&$by['serial:1']===null&&$by['serial:2']==='SERIAL-B','Binding field representation, order, nulls and every device are preserved');
    $safe=json_encode($store->resolve('001234','code_active'),JSON_THROW_ON_ERROR);foreach(['private-source-user','private-source-password','1800000000','MAC-A','SERIAL-A','001234'] as $secret)recordCheck(!str_contains($safe,$secret),'Resolver returns no source credential, code value, date or binding');
    recordCheck($store->resolve('001234','not-a-source')['status']==='SOURCE_NAMESPACE_INVALID','Unknown source contexts fail closed');
    $changed=$records[0];$changed['source_body']=$body(array_replace($base,['is_trial'=>'1']));
    try{$store->ingest([$changed],$map,$aliases);throw new LogicException('Changed source overwritten');}catch(RuntimeException $e){recordCheck($e->getMessage()==='MASTER_RECORD_SOURCE_CHANGED','An existing source identity cannot be silently replaced');}
    $pdo->rollBack();$q=$pdo->prepare('SELECT COUNT(*) FROM horus_migration_code_records WHERE import_scope=?');$q->execute([$scope]);recordCheck((int)$q->fetchColumn()===0,'Caller rollback removes all imported source code records');
    $q=$pdo->prepare('SELECT COUNT(*) FROM horus_migration_code_bindings WHERE import_scope=?');$q->execute([$scope]);recordCheck((int)$q->fetchColumn()===0,'Caller rollback removes all associated device binding rows');
    foreach($native as $table=>$hash)recordCheck(hash_equals($hash,hash('sha256',json_encode($pdo->query('SELECT * FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR))),'Native '.$table.' remains byte-for-byte unchanged in this fixture');
}finally{if($pdo->inTransaction())$pdo->rollBack();$q=$pdo->prepare('DELETE FROM activation_codes WHERE id=?');$q->execute([$fixtureCode]);$q=$pdo->prepare('DELETE FROM `lines` WHERE id=?');$q->execute([$fixtureLine]);}
