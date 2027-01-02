<?php
declare(strict_types=1);
/** Test-only administration, accepted exclusively by the owned native MySQL fixture. */
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI_FIXTURE_REQUIRED');
require __DIR__.'/native-trend-bootstrap.php';
use XcVm\Domain\Activation\ActivationProfiles;
use XcVm\Domain\Line\{ActiveCodeGroupService as Groups,ActiveCodeService as Codes};
use XcVm\Domain\Migration\{MasterCodeRecords,MasterCodeActivation,LegacyMasterRequest};

$pdo=$nativePdo;$profiles=ActivationProfiles::app();$file=$nativeWork.'/activation-servers.private.json';
if(!str_starts_with(CONFIG_PATH,$nativeApp.'/'))throw new RuntimeException('OWNED_ACTIVATION_CONFIG_REQUIRED');
$command=$argv[1]??'seed';$input=json_decode(stream_get_contents(STDIN)?:'{}',true,32,JSON_THROW_ON_ERROR);
$json=static fn(mixed $value):string=>json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
$fixture=is_file($file)?json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR):null;
$hash=static function(string $table,string $where='1=1')use($pdo):string{return hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` WHERE '.$where.' ORDER BY 1,2,3')->fetchAll(PDO::FETCH_ASSOC)));};
$write=static function(array $value)use($file,$json):void{file_put_contents($file,$json($value));chmod($file,0600);};
$guardNames=[];foreach(['activation_codes','lines','horus_master_activation_states'] as $table)foreach(['INSERT','UPDATE','DELETE'] as $operation)$guardNames[]=['e2e_activation_'.strtolower($operation).'_'.$table,$table,$operation];

if($command==='seed'){
    if($fixture!==null)throw new RuntimeException('E2E_FIXTURE_ALREADY_SEEDED');
    $mainPort=$input['main_port']??0;$edgePort=$input['edge_port']??0;$mainHttpPort=$input['main_http_port']??0;$edgeHttpPort=$input['edge_http_port']??0;$ports=[$mainPort,$edgePort,$mainHttpPort,$edgeHttpPort];
    if(count(array_filter($ports,static fn($port):bool=>is_int($port)&&$port>=1024&&$port<=65535))!==4||count(array_unique($ports))!==4)throw new RuntimeException('OWNED_FREE_PORTS_REQUIRED');
    $caFile=$nativeWork.'/activation-e2e/ca.crt';if(!is_file($caFile)||is_link($caFile))throw new RuntimeException('OWNED_TLS_FIXTURE_REQUIRED');
    $admin=$pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);$admin['reports']=[];
    Groups::setDb($GLOBALS['db']);Codes::setDb($GLOBALS['db']);$groups=[];$owned=[];
    foreach(['A','B'] as $label){
        $saved=Groups::save(['name'=>'Activation E2E '.$label,'owner_id'=>2,'package_id'=>$nativeFixture['package_id'],'lookup_type'=>'code','code_format'=>'numeric','code_length'=>10],$admin,true);
        if(($saved['status']??'')!=='SUCCESS')throw new RuntimeException('E2E_GROUP_CREATE_FAILED');$group=(int)$saved['group']['id'];$groups[$label]=$group;
        $generated=Groups::generate($group,['num_codes'=>3,'batch_name'=>'ACTIVATION-SERVERS-E2E'],$admin,true);
        if(($generated['status']??'')!=='SUCCESS'||count($generated['codes']??[])!==3)throw new RuntimeException('E2E_CODE_CREATE_FAILED');
        foreach($generated['codes'] as $index=>$code){$id=(int)$code['id'];$owned[]=$id;$q=$pdo->prepare('UPDATE activation_codes SET activation_code=? WHERE id=?');$q->execute([($label==='A'?['7728000001','7728000004','7728000006']:['7728000002','7728000005','7728000007'])[$index],$id]);}
    }
    $codeIds=[];$lineIds=[];foreach($owned as $id){$r=$pdo->query('SELECT id,activation_code,subscriber_id FROM activation_codes WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);$codeIds[$r['activation_code']]=$id;$lineIds[]=(int)$r['subscriber_id'];}
    MasterCodeRecords::createSchema($pdo);MasterCodeActivation::createSchema($pdo);
    $scope=hash('sha256','activation-servers-owned-e2e:'.$nativeWork);$context=bin2hex(random_bytes(24));$store=new MasterCodeRecords($pdo,$scope);$service=new MasterCodeActivation($pdo);
    $rawBase=['id'=>'1','code'=>'7728000001','active'=>0,'enabled'=>1,'admin_enabled'=>1,'is_trial'=>0,'user_id'=>null,'start_date'=>null,'expire_date'=>null,'mac'=>null,'serial'=>null,'pool_id'=>'7'];
    $raws=[$rawBase,array_replace($rawBase,['id'=>'2','code'=>'7728000003','pool_id'=>'8'])];$records=[];
    foreach($raws as $index=>$raw)$records[]=['source_namespace'=>'code_active','source_ordinal'=>$index+1,'source_body'=>$json($raw)];
    $template=['member_id'=>2,'bouquet'=>'['.(int)$nativeFixture['bouquet_id'].']','allowed_outputs'=>'[1,2,3]','max_connections'=>2,'is_trial'=>0,'is_restreamer'=>0,'is_mag'=>0,'is_e2'=>0,'is_activecode'=>1];
    $pdo->beginTransaction();try{
        $store->ingest($records,[],[]);$service->provisionContext($context,$scope,'code_active');
        foreach($records as $record){$raw=json_decode($record['source_body'],true,32,JSON_THROW_ON_ERROR);$pool=['id'=>$raw['pool_id'],'name'=>'Owned E2E pool '.$raw['pool_id'],'duration'=>$raw['pool_id']==='7'?2:3,'duration_unit'=>'hours','max_connections'=>2,'type'=>0,'unicode'=>''];
            $service->putContract($context,$raw['id'],['source_sha'=>hash('sha256',$record['source_body']),'raw_source_user'=>null,'raw_pool'=>$pool,'native_subscriber_id'=>null,'line_template'=>$template,'blocked_reasons'=>[]]);}
        $pdo->commit();
    }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    $nativeKey='synthetic-activation-e2e-native-key';$importedKey='synthetic-activation-e2e-imported-key';$profiles->storeKey('e2e_native',$nativeKey);$profiles->storeKey('e2e_imported',$importedKey);
    $route=static fn(string $host,int $port,string $path,string $backend,string $scopeName='all',array $groups=[],array $pools=[],string $protocol='https'):array=>['name'=>'Owned '.$path,'host'=>$host,'port'=>$port,'path'=>$path,'protocol'=>$protocol,'backend'=>$backend,'scope'=>$scopeName,'group_ids'=>$groups,'pool_ids'=>$pools,'context_id'=>$backend==='imported_trend_v1'?$context:null,'key_ref'=>$backend==='native_rest'?null:($backend==='native_trend_v1'?'e2e_native':'e2e_imported'),'enabled'=>true,'tls_certificate'=>'auto'];
    $mainRoutes=[$route('activation.test',$mainPort,'/device/all','native_rest'),$route('selected.test',$mainPort,'/device/selected','native_rest','groups',[$groups['A']]),$route('activation.test',$mainPort,'/device/trend','native_trend_v1','groups',[$groups['A']]),$route('imported.test',$mainPort,'/device/imported','imported_trend_v1','groups',[],[7]),$route('imported.test',$mainPort,'/device/import-all','imported_trend_v1'),$route('activation.test',$mainHttpPort,'/plain/all','native_rest','all',[],[],'http'),$route('selected.test',$mainHttpPort,'/plain/selected','native_rest','groups',[$groups['A']],[],'http')];
    $mainRoutes[]=$route('activation.test',$mainHttpPort,'/plain/trend','native_trend_v1','groups',[$groups['A']],[],'http');
    $mainRoutes[]=$route('imported.test',$mainHttpPort,'/plain/imported','imported_trend_v1','groups',[],[7],'http');
    $mainRoutes[]=$route('activation.test',$mainHttpPort,'/device/all','native_rest','all',[],[],'http');
    $mainRoutes[]=$route('selected.test',$mainHttpPort,'/device/selected','native_rest','groups',[$groups['A']],[],'http');
    $main=$profiles->save(0,['name'=>'Owned E2E MAIN','server_id'=>1,'server_ip'=>'127.0.0.1','enabled'=>true,'routes'=>$mainRoutes],'');
    $edgeRoutes=[$route('edge.test',$edgePort,'/edge/rest','native_rest','groups',[$groups['A']]),$route('edge.test',$edgePort,'/edge/trend','native_trend_v1','groups',[$groups['A']]),$route('edge.test',$edgePort,'/edge/imported','imported_trend_v1','groups',[],[7]),$route('edge.test',$edgeHttpPort,'/edge/http/all','native_rest','all',[],[],'http'),$route('edge.test',$edgeHttpPort,'/edge/http/selected','native_rest','groups',[$groups['A']],[],'http')];
    $edgeRoutes[]=$route('edge.test',$edgeHttpPort,'/edge/http/trend','native_trend_v1','groups',[$groups['A']],[],'http');
    $edgeRoutes[]=$route('edge.test',$edgeHttpPort,'/edge/http/imported','imported_trend_v1','groups',[],[7],'http');
    $edgeRoutes[]=$route('edge.test',$edgeHttpPort,'/edge/rest','native_rest','groups',[$groups['A']],[],'http');
    $edge=$profiles->save(0,['name'=>'Owned E2E activation edge','server_id'=>null,'server_ip'=>'::1','enabled'=>false,'routes'=>$edgeRoutes],'');
    $fixture=['main_id'=>$main['id'],'edge_id'=>$edge['id'],'main_port'=>$mainPort,'edge_port'=>$edgePort,'main_http_port'=>$mainHttpPort,'edge_http_port'=>$edgeHttpPort,'groups'=>$groups,'codes'=>$codeIds,'line_ids'=>$lineIds,'context'=>$context,'import_scope'=>$scope,'native_key'=>$nativeKey,'imported_key'=>$importedKey,'initial_native_ids'=>$owned];$write($fixture);
    $fixture['edge_enrollment']=$profiles->enrollment($edge['id'],['main_url'=>'https://127.0.0.1:'.$mainPort,'main_ca'=>file_get_contents($caFile)]);$fixture['edge_config']=$profiles->wire($edge['id']);
    $fixture['registry_path']=CONFIG_PATH.'horus_activation';$output=$fixture;
}elseif($fixture===null)throw new RuntimeException('OWNED_SEED_REQUIRED');
elseif($command==='snapshot'){
    $ids=implode(',',array_map('intval',array_values($fixture['codes'])));$lines=implode(',',array_map('intval',$fixture['line_ids']));$native=[];
    foreach($fixture['codes'] as $code=>$id)$native[(string)$code]=$pdo->query('SELECT a.id,a.activation_code,a.status,a.activated_at,a.mac,a.device_id,a.term_duration,a.term_unit,a.group_id,l.id line_id,l.exp_date,l.enabled,l.last_ip,l.username,l.max_connections FROM activation_codes a JOIN `lines` l ON l.id=a.subscriber_id WHERE a.id='.(int)$id)->fetch(PDO::FETCH_ASSOC);
    $output=['native'=>$native,'native_hash'=>$hash('activation_codes'),'lines_hash'=>$hash('lines'),'historical_codes'=>$hash('activation_codes','id NOT IN('.$ids.')'),'historical_lines'=>$hash('lines','id NOT IN('.$lines.') AND username NOT LIKE \'hmv1_%\''),'source_records'=>$hash('horus_migration_code_records'),'source_bindings'=>$hash('horus_migration_code_bindings'),'source_contracts'=>$hash('horus_master_activation_contracts'),'states'=>$pdo->query('SELECT source_id,alias_line_id,start_date,expiry,claimed_mac,claimed_serial FROM horus_master_activation_states ORDER BY source_id')->fetchAll(PDO::FETCH_ASSOC),'line_count'=>(int)$pdo->query('SELECT COUNT(*) FROM `lines`')->fetchColumn(),'main'=>$profiles->get($fixture['main_id']),'edge'=>$profiles->get($fixture['edge_id'])];
}elseif($command==='apply_local'){
    $output=['diagnosis'=>\XcVm\Domain\Activation\ActivationMain::applyLocal($fixture['main_id'])];
}elseif($command==='mutate'){
    $target=$input['target']??'edge';$id=$fixture[$target==='main'?'main_id':'edge_id'];$node=$profiles->get($id);$action=$input['action']??'';
    if($action==='rotate')$node=$profiles->rotateKey($id);
    elseif(in_array($action,['disable','enable'],true))$node=$profiles->save($id,['enabled'=>$action==='enable'],$node['revision']);
    elseif($action==='disable_route'){$routes=$node['routes'];$found=false;foreach($routes as &$r)if($r['path']===($input['path']??'')){$r['enabled']=false;$found=true;}unset($r);if(!$found)throw new RuntimeException('OWNED_ROUTE_REQUIRED');$node=$profiles->save($id,['routes'=>$routes],$node['revision']);}
    else throw new RuntimeException('OWNED_MUTATION_REQUIRED');
    $output=['node'=>$node,'wire'=>$profiles->wire($id)];
}elseif($command==='guards'){
    $enable=$input['enabled']??false;if(!is_bool($enable))throw new RuntimeException('INVALID_GUARD_MODE');
    foreach($guardNames as [$name,$table,$operation])$pdo->exec('DROP TRIGGER IF EXISTS `'.$name.'`');
    $pdo->exec('CREATE TABLE IF NOT EXISTS activation_e2e_dml_guard(event_name VARCHAR(128) NOT NULL) ENGINE=MyISAM');
    if($enable){$pdo->exec('DELETE FROM activation_e2e_dml_guard');foreach($guardNames as [$name,$table,$operation])$pdo->exec('CREATE TRIGGER `'.$name.'` BEFORE '.$operation.' ON `'.$table.'` FOR EACH ROW BEGIN INSERT INTO activation_e2e_dml_guard VALUES(\''.$name.'\'); SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT=\'owned activation E2E DML guard\'; END');}
    $output=['attempts'=>(int)$pdo->query('SELECT COUNT(*) FROM activation_e2e_dml_guard')->fetchColumn(),'enabled'=>$enable];
}elseif($command==='wire_request'){
    $key=($input['backend']??'')==='imported'?$fixture['imported_key']:$fixture['native_key'];$params=$input['params']??[];
    if(!is_array($params))throw new RuntimeException('OWNED_WIRE_REQUEST_REQUIRED');$cipher=LegacyMasterRequest::encodeResponse($params,$key);$output=['frame'=>strtr(base64_encode($cipher),['+'=>'!', '/'=>')', '='=>'('])];
}elseif($command==='expected_active'){
    $imported=($input['backend']??'')==='imported';$code=(string)($input['code']??'');
    if($imported){$q=$pdo->prepare('SELECT s.source_id code_id,l.* FROM horus_master_activation_states s JOIN `lines` l ON l.id=s.alias_line_id JOIN horus_migration_code_records r ON r.import_scope=s.import_scope AND r.source_namespace=s.source_namespace AND r.source_id=s.source_id WHERE s.import_scope=? AND r.activation_code=CAST(? AS BINARY)');$q->execute([$fixture['import_scope'],$code]);$row=$q->fetch(PDO::FETCH_ASSOC);$codeId=$row['code_id']??null;}
    else{$q=$pdo->prepare('SELECT a.id code_id,l.* FROM activation_codes a JOIN `lines` l ON l.id=a.subscriber_id WHERE a.activation_code=?');$q->execute([$code]);$row=$q->fetch(PDO::FETCH_ASSOC);$codeId=isset($row['code_id'])?(int)$row['code_id']:null;}
    if(!$row)throw new RuntimeException('OWNED_ACTIVE_ROW_REQUIRED');$response=['status'=>'ACTIVE','message'=>'The Code is active','expire'=>'The code expiration date is :- '.($row['exp_date']===null?'Unlimited':date('d-m-Y H-i-sa',(int)$row['exp_date'])),'user_agent'=>'iptv.AGENT1.0','code_id'=>$codeId,'user'=>$row['username'],'password'=>$row['password']];
    $output=['binary_base64'=>base64_encode(LegacyMasterRequest::encodeResponse($response,$imported?$fixture['imported_key']:$fixture['native_key'])),'line_id'=>(int)$row['id'],'code_id'=>$codeId,'expiry'=>$row['exp_date']===null?null:(int)$row['exp_date'],'username'=>$row['username']];
}elseif($command==='expected_denial'){
    $key=($input['backend']??'')==='imported'?$fixture['imported_key']:$fixture['native_key'];$error=$input['error']??'NOT_FOUND';if(!in_array($error,['NOT_FOUND','INVALID_CODE','DEVICE_MISMATCH','EXPIRED'],true))throw new RuntimeException('OWNED_EXPECTATION_REQUIRED');
    $output=['binary_base64'=>base64_encode(LegacyMasterRequest::encodeResponse(['status'=>$error==='EXPIRED'?104:101,'message'=>'Activation unavailable.','error_code'=>$error],$key))];
}else throw new RuntimeException('OWNED_COMMAND_REQUIRED');
echo $json(['activation_e2e_ok'=>true]+$output)."\n";
