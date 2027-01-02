<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI_FIXTURE_REQUIRED');
require __DIR__.'/native-trend-bootstrap.php';
use XcVm\Core\Auth\ApiTokens;
$directory=$nativeWork.'/reseller-api';$file=$directory.'/auth.fixture.private.json';$command=$argv[1]??'seed';
$hash=static function(string $table,string $where='1=1')use($nativePdo):string{
 $order=match($table){'horus_migration_code_records','horus_master_activation_contracts'=>'import_scope,source_namespace,source_id',
  'horus_migration_code_bindings'=>'import_scope,source_namespace,source_id,source_field,element_ordinal',default=>'id'};
 return hash('sha256',serialize($nativePdo->query('SELECT * FROM `'.$table.'` WHERE '.$where.' ORDER BY '.$order)->fetchAll(PDO::FETCH_ASSOC)));
};
if($command==='seed'){
 if(is_file($file)){echo json_encode(['reseller_seed_ok'=>true,'reused_owned_fixture'=>true,'credentials_printed'=>false])."\n";exit;}
 if(!is_dir($directory))mkdir($directory,0700);
 $insert=$nativePdo->prepare('INSERT INTO users(id,username,password,member_group_id,credits,status,owner_id,lang) VALUES(?,?,?,?,?,?,?,?)');
 foreach([[700001,2,1,0],[700002,2,1,0],[700003,2,0,0],[700004,1,1,0],[700005,2,1,700001]] as [$id,$group,$status,$owner])
  $insert->execute([$id,'integration_qa_'.$id,password_hash(bin2hex(random_bytes(16)),PASSWORD_BCRYPT),$group,'100.0000',$status,$owner,'en']);
 $tokens=[];
 foreach(['full'=>[700001,'full',[],null],'read'=>[700001,'read',[],null],'lines'=>[700001,'lines',[],null],
          'other'=>[700002,'full',[],null],'disabled'=>[700003,'full',[],null],'admin'=>[700004,'full',[],null],
          'expired'=>[700001,'full',[],time()-1],'wrong_ip'=>[700001,'full',['127.0.0.2'],null]] as $name=>[$id,$scope,$ips,$expires])
  $tokens[$name]=ApiTokens::issue($id,'owned-'.$name,$scope,false,$ips,$expires);
 $fixture=['tokens'=>$tokens,'actor_id'=>700001,'other_id'=>700002,'package_id'=>(int)$nativeFixture['package_id']];
 file_put_contents($file,json_encode($fixture,JSON_THROW_ON_ERROR));chmod($file,0600);
 echo json_encode(['reseller_seed_ok'=>true,'credentials_printed'=>false])."\n";
}elseif($command==='snapshot'){
 $imported=json_decode(file_get_contents($directory.'/fixture.private.json'),true,64,JSON_THROW_ON_ERROR);
 $scope=$nativePdo->quote($imported['scope']);
 $output=['users'=>$hash('users','id NOT BETWEEN 700001 AND 700005'),'codes'=>$hash('activation_codes'),'lines'=>$hash('lines'),
  'other_credits'=>(string)$nativePdo->query('SELECT credits FROM users WHERE id=700002')->fetchColumn(),
  'actor_credits'=>(string)$nativePdo->query('SELECT credits FROM users WHERE id=700001')->fetchColumn()];
 $output['lines']=$hash('lines','id NOT IN(SELECT alias_line_id FROM horus_master_activation_states WHERE import_scope='.$scope.')');
 $where='import_scope<>'.$scope.' OR source_id IN (\'77101\',\'77102\')';
 foreach(['horus_migration_code_records','horus_migration_code_bindings','horus_master_activation_contracts'] as $table)$output[$table]=$hash($table,$where);
 echo json_encode(['reseller_seed_ok'=>true]+$output,JSON_THROW_ON_ERROR)."\n";
}elseif(in_array($command,['wire_request','expected_active','inspect_response'],true)){
 $imported=json_decode(file_get_contents($directory.'/fixture.private.json'),true,64,JSON_THROW_ON_ERROR);
 $input=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);
 if($command==='inspect_response'){
  $binary=base64_decode($input['body_base64']??'',true);if($binary===false||strlen($binary)>1048576)throw new RuntimeException('OWNED_RESPONSE_REQUIRED');
  $method=new ReflectionMethod(\XcVm\Domain\Migration\LegacyMasterRequest::class,'xorBytes');
  $decoded=json_decode($method->invoke(null,$binary,$imported['key']),true);
  $plain=json_decode($binary,true);
  $output=['decoded'=>is_array($decoded)?array_intersect_key($decoded,array_flip(['status','error_code'])):null,
   'plain_error'=>is_array($plain)?($plain['error']??null):null];
  echo json_encode(['reseller_seed_ok'=>true]+$output,JSON_THROW_ON_ERROR)."\n";exit;
 }
 $code=(string)($input['code']??'');if(!preg_match('/^[0-9]{16}$/D',$code))throw new RuntimeException('OWNED_ISSUED_CODE_REQUIRED');
 if($command==='wire_request'){
  $params=['mode'=>'active','code'=>$code,'mac'=>'02:74:00:00:00:01','sn'=>'RESELLER-HTTP-OWNED'];
  $frame=\XcVm\Domain\Migration\LegacyMasterRequest::encodeResponse($params,$imported['key']);
  $output=['frame'=>strtr(base64_encode($frame),['+'=>'!','/'=>')','='=>'('])];
 }else{
  $query=$nativePdo->prepare('SELECT s.source_id,l.* FROM horus_master_activation_states s JOIN `lines` l ON l.id=s.alias_line_id JOIN horus_migration_code_records r ON r.import_scope=s.import_scope AND r.source_namespace=s.source_namespace AND r.source_id=s.source_id WHERE s.import_scope=? AND r.activation_code=CAST(? AS BINARY)');$query->execute([$imported['scope'],$code]);$line=$query->fetch(PDO::FETCH_ASSOC);
  if(!$line)throw new RuntimeException('OWNED_ACTIVE_ROW_REQUIRED');
  $answer=['status'=>'ACTIVE','message'=>'The Code is active','expire'=>'The code expiration date is :- '.($line['exp_date']===null?'Unlimited':date('d-m-Y H-i-sa',(int)$line['exp_date'])),'user_agent'=>'iptv.AGENT1.0','code_id'=>$line['source_id'],'user'=>$line['username'],'password'=>$line['password']];
  $output=['binary_base64'=>base64_encode(\XcVm\Domain\Migration\LegacyMasterRequest::encodeResponse($answer,$imported['key'])),'max_connections'=>(int)$line['max_connections']];
 }
 echo json_encode(['reseller_seed_ok'=>true]+$output,JSON_THROW_ON_ERROR)."\n";
}else throw new RuntimeException('UNKNOWN_OWNED_COMMAND');
