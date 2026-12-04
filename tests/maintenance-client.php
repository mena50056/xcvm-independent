<?php
declare(strict_types=1);
require __DIR__.'/../hosted-ui/server/RegistryStore.php';
require __DIR__.'/../hosted-ui/lifecycle/Store.php';
require __DIR__.'/../hosted-ui/maintenance/Engine.php';
require __DIR__.'/../hosted-ui/maintenance/ClientQueue.php';

use Horus\Maintenance\{Engine,ClientQueue};
use Horus\Lifecycle\Store;

function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function rejects(callable $fn,string $expected): void {
    try{$fn();}catch(RuntimeException|InvalidArgumentException $e){check($e->getMessage()===$expected,'Unexpected refusal: '.$e->getMessage().' expected '.$expected);return;}
    throw new LogicException('Expected refusal: '.$expected);
}
if(PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()!==0)throw new RuntimeException('Run the maintenance authorization test as root in its disposable Linux environment');
$root=sys_get_temp_dir().'/horus-maintenance-client-'.bin2hex(random_bytes(8));HorusConnectProtocol::directory($root);
try{
    $registry=new HorusUiRegistry($root.'/registry');$lifecycle=new Store($root.'/lifecycle');$registry->configureLifecycle($lifecycle->publicKey());
    $states=[];$accounts=[];$clients=[];$credentials=[];$hosts=['SER1'=>'192.0.2.11','SER2'=>'192.0.2.12','SER3'=>'192.0.2.13','SER4'=>'192.0.2.14'];
    foreach($hosts as $panel=>$host){
        $credentials[$panel]=$registry->create($panel,'https://panel.example',30);
        $registry->pairRuntime($panel,'https://'.$host,['protocol'=>'horus-ui-core-v1','origin'=>'https://panel.example','base_path'=>'/'.$panel,'main_code_id'=>1,'key_id'=>bin2hex(random_bytes(12)),'secret'=>bin2hex(random_bytes(32))]);
        $states[$panel]=$registry->export($panel,$root.'/panels');$accounts[$panel]=HorusConnectProtocol::load($states[$panel].'/accounts.json')['admin'];$clients[$panel]=new ClientQueue($states[$panel]);
    }
    HorusConnectProtocol::directory($root.'/maintenance');
    $config=['schema'=>1,'state'=>$root.'/maintenance','snapshots'=>$root.'/panels','app_root'=>$root.'/app','python'=>'/usr/bin/python3','panels'=>[]];
    foreach(['SER1','SER2','SER3'] as $panel)$config['panels'][$panel]=['main'=>['host'=>$hosts[$panel]]];
    HorusConnectProtocol::write($root.'/maintenance-config.json',$config);$engine=new Engine($root.'/maintenance-config.json',$registry,$lifecycle);
    $db=new PDO('sqlite:'.$root.'/maintenance/jobs.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $valid=['operation'=>'update','release_id'=>str_repeat('a',64),'idempotency_key'=>str_repeat('b',32)];
    $wire=function(string $panel,array $input)use($clients,$states,$accounts,$lifecycle,$registry,$credentials): array{
        $input['account_password']??=$credentials[$panel]['password'];
        $id=$clients[$panel]->request($input,'admin',$accounts[$panel]['session_version']);$file=$states[$panel].'/control-request-'.$id.'.json';$envelope=HorusConnectProtocol::load($file);$decoded=$lifecycle->decode($envelope,$registry->controlKey($panel));return [$decoded,$envelope,$file];
    };

    // The tenant HTTP process may select IDs, never machine paths, keys or passwords.
    foreach([
        $valid+['operation_unused'=>'ignored'],
    ] as $input){
        $input['account_password']=$credentials['SER1']['password'];$input['ssh_password']='private-SSH-password-not-for-worker';$input['root']='/arbitrary/server/root';
        [$request,$envelope,$file]=$wire('SER1',$input);$raw=file_get_contents($file);$plain=HorusConnectProtocol::json($request);
        check(!str_contains($raw,$credentials['SER1']['password'])&&!str_contains($raw,'private-SSH-password')&&!str_contains($raw,'/arbitrary/server/root'),'Sealed queue leaked a submitted secret or server path');
        check(array_keys($request['data'])===['operation','release_id','idempotency_key'],'The maintenance queue forwarded unsupported fields');
        check(!str_contains($plain,$credentials['SER1']['password'])&&!str_contains($plain,'private-SSH-password'),'Unnecessary password entered the privileged worker payload');
    }
    rejects(fn()=>$lifecycle->decode($envelope,$registry->controlKey('SER2')),'INVALID_CONTROL_ENVELOPE');
    $tampered=$envelope;$tampered['mac']=str_repeat('0',64);rejects(fn()=>$lifecycle->decode($tampered,$registry->controlKey('SER1')),'INVALID_CONTROL_ENVELOPE');
    foreach([
        ['operation'=>'update','release_id'=>'../../etc/passwd','idempotency_key'=>str_repeat('b',32)],
        ['operation'=>'restore','checkpoint_id'=>'/root/snapshot','idempotency_key'=>str_repeat('b',32)],
        ['operation'=>'restore','checkpoint_id'=>str_repeat('c',32),'idempotency_key'=>'../bad'],
        ['operation'=>'shell','release_id'=>str_repeat('a',64),'idempotency_key'=>str_repeat('b',32)],
    ] as $input)rejects(fn()=>$clients['SER1']->request($input,'admin',$accounts['SER1']['session_version']),'INVALID_MAINTENANCE_REQUEST');

    // Genuine tenant envelope still cannot impersonate another panel or actor.
    rejects(fn()=>$engine->accept('SER2',$request),'ACCOUNT_OR_SUBSCRIPTION_REVOKED');
    $forged=$request;$forged['version']=$accounts['SER2']['session_version'];rejects(fn()=>$engine->accept('SER1',$forged),'ACCOUNT_OR_SUBSCRIPTION_REVOKED');
    $forged=$request;$forged['actor']='other-admin';rejects(fn()=>$engine->accept('SER1',$forged),'ACCOUNT_OR_SUBSCRIPTION_REVOKED');
    $forged=$request;$forged['data']['root']='/etc';rejects(fn()=>$engine->accept('SER1',$forged),'INVALID_MAINTENANCE_REQUEST');
    [$unconfigured]=$wire('SER4',$valid);rejects(fn()=>$engine->accept('SER4',$unconfigured),'MAINTENANCE_NOT_CONFIGURED');

    // A compromised tenant pool knows its MAC/public worker key and account
    // session version. Those fields are not permission to start root work.
    $poolForge=function(string $panel,array $request)use($states,$lifecycle):array{$config=HorusConnectProtocol::load($states[$panel].'/control.json');$cipher=sodium_crypto_box_seal(HorusConnectProtocol::json($request),base64_decode($config['worker_public'],true));return $lifecycle->decode(['sealed'=>base64_encode($cipher),'mac'=>hash_hmac('sha256',$cipher,$config['request_key'])],$config['request_key']);};
    $missing=$request;$missing['id']=bin2hex(random_bytes(16));$missing['data']['idempotency_key']=bin2hex(random_bytes(16));unset($missing['confirmation']);$missing=$poolForge('SER1',$missing);rejects(fn()=>$engine->accept('SER1',$missing),'CONFIRM_PASSWORD_REQUIRED');
    [$wrongProof]=$wire('SER1',array_replace($valid,['idempotency_key'=>bin2hex(random_bytes(16)),'account_password'=>'pool-known-but-not-canonical']));rejects(fn()=>$engine->accept('SER1',$wrongProof),'CONFIRM_PASSWORD_REQUIRED');
    $rebound=$request;$rebound['id']=bin2hex(random_bytes(16));$rebound['data']['idempotency_key']=bin2hex(random_bytes(16));$rebound=$poolForge('SER1',$rebound);rejects(fn()=>$engine->accept('SER1',$rebound),'CONFIRM_PASSWORD_REQUIRED');
    $retargeted=$request;$retargeted['data']['release_id']=str_repeat('d',64);$retargeted=$poolForge('SER1',$retargeted);rejects(fn()=>$engine->accept('SER1',$retargeted),'CONFIRM_PASSWORD_REQUIRED');
    $crossOperation=$request;$crossOperation['operation']='account_password';$crossOperation=$poolForge('SER1',$crossOperation);rejects(fn()=>$lifecycle->confirmRequestPassword($crossOperation,$registry),'CONFIRM_PASSWORD_REQUIRED');
    $poolAccounts=HorusConnectProtocol::load($states['SER1'].'/accounts.json');$originalPoolAccounts=file_get_contents($states['SER1'].'/accounts.json');$poolAccounts['admin']['password_hash']=password_hash('pool-known-but-not-canonical',PASSWORD_DEFAULT);HorusConnectProtocol::write($states['SER1'].'/accounts.json',$poolAccounts);
    [$fakeSnapshot]=$wire('SER1',array_replace($valid,['idempotency_key'=>bin2hex(random_bytes(16)),'account_password'=>'pool-known-but-not-canonical']));rejects(fn()=>$engine->accept('SER1',$fakeSnapshot),'CONFIRM_PASSWORD_REQUIRED');file_put_contents($states['SER1'].'/accounts.json',$originalPoolAccounts);
    check((int)$db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'A pool-owned confirmation or account snapshot created root maintenance work');

    $engine->accept('SER1',$request);$originalId=$request['id'];
    $savedDocument=(string)$db->query('SELECT document FROM jobs')->fetchColumn();check(!str_contains($savedDocument,$request['confirmation'])&&!str_contains($savedDocument,'confirmation')&&!str_contains($savedDocument,$credentials['SER1']['password']),'Maintenance persisted an ephemeral password proof');
    [$repeat]=$wire('SER1',$valid);$engine->accept('SER1',$repeat);
    check((int)$db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'An idempotent retry created a second maintenance task');
    check($db->query('SELECT id FROM jobs')->fetchColumn()===$originalId,'An idempotent retry replaced the original task');
    [$conflict]=$wire('SER1',array_replace($valid,['release_id'=>str_repeat('c',64)]));rejects(fn()=>$engine->accept('SER1',$conflict),'IDEMPOTENCY_CONFLICT');
    [$newBusy]=$wire('SER1',array_replace($valid,['idempotency_key'=>str_repeat('d',32)]));rejects(fn()=>$engine->accept('SER1',$newBusy),'MAINTENANCE_BUSY');
    [$independent]=$wire('SER2',$valid);$engine->accept('SER2',$independent);check((int)$db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===2,'A different panel could not use its own idempotency key');

    // Lifecycle and maintenance tasks exclude each other for the same tenant.
    $setupId=bin2hex(random_bytes(16));$lifecycle->save(['id'=>$setupId,'panel'=>'SER3','state'=>'awaiting_confirmation','action'=>'install','ip'=>$hosts['SER3']]);
    [$setupBusy]=$wire('SER3',$valid);rejects(fn()=>$engine->accept('SER3',$setupBusy),'BUSY');
    $lifecycle->save(['id'=>$setupId,'panel'=>'SER3','state'=>'cancelled','action'=>'install','ip'=>$hosts['SER3']]);
    $registryDb=new PDO('sqlite:'.$root.'/registry/registry.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$expiry=$registryDb->prepare('UPDATE panels SET expires=? WHERE id=?');$expiry->execute([time()-10,'SER3']);
    rejects(fn()=>$engine->accept('SER3',$setupBusy),'ACCOUNT_OR_SUBSCRIPTION_REVOKED');$registry->subscription('SER3',30,true);
    $expiry=$registryDb->prepare('UPDATE panels SET starts=? WHERE id=?');$expiry->execute([time()+3600,'SER3']);rejects(fn()=>$engine->accept('SER3',$setupBusy),'ACCOUNT_OR_SUBSCRIPTION_REVOKED');$registry->subscription('SER3',30,true);

    // Only coarse MAIN backup state is public. Raw SQL locations and host/actor
    // credentials in private receipts must not cross into any tenant projection.
    HorusConnectProtocol::directory($root.'/maintenance/runs');
    $private=['id'=>$originalId,'panel'=>'SER1','state'=>'failed','phase'=>'failed','operation'=>'update','updated_at'=>time(),'rollback'=>true,'error'=>'MAINTENANCE_FAILED','actor_version'=>'private-account-session','ssh_secret'=>'private-SSH-token','main_checkpoint'=>['sql_file'=>'private-SQL-location'],'backup'=>['location'=>'main','verified'=>true,'sql_file'=>'private-SQL-location','key'=>'private-signing-key'],'progress'=>['completed'=>1,'total'=>3,'private'=>'private-progress-context']];
    HorusConnectProtocol::write($root.'/maintenance/runs/'.$originalId.'.json',$private);$engine->publish('SER1');$status=$clients['SER1']->status();$output=HorusConnectProtocol::json($status);
    foreach(['private-account-session','private-SSH-token','private-SQL-location','private-signing-key','private-progress-context','ssh_secret','sql_file','main_checkpoint'] as $secret)check(!str_contains($output,$secret),'Maintenance projection leaked private receipt field '.$secret);
    check($status['job']['id']===$originalId&&$status['job']['rollback']===true&&$status['job']['backup']['verified']===true,'Useful recovery results were lost from the public projection');
    $engine->publish('SER2');$other=$clients['SER2']->status();check($other['job']['id']===$independent['id']&&!str_contains(HorusConnectProtocol::json($other),$originalId),'Maintenance status crossed tenants');
    $public=HorusConnectProtocol::load($states['SER1'].'/maintenance-status.json');$public['server_private_key']='private-top-level-key';HorusConnectProtocol::write($states['SER1'].'/maintenance-status.json',$public);check(!str_contains(HorusConnectProtocol::json($clients['SER1']->status()),'private-top-level-key'),'Status exposed an unsupported top-level field');
    $key=file_get_contents($root.'/lifecycle/master.key');unlink($states['SER1'].'/maintenance-status.json');symlink($root.'/lifecycle/master.key',$states['SER1'].'/maintenance-status.json');check($clients['SER1']->status()['enabled']===false,'Client status followed a private worker symlink');$engine->publish('SER1');check(!is_link($states['SER1'].'/maintenance-status.json')&&file_get_contents($root.'/lifecycle/master.key')===$key,'Canonical status publication overwrote a private key through a tenant symlink');

    // Exercise the real PHP-to-process boundary using a disposable Python
    // coordinator fixture. A durable reconnect result is not a failed task,
    // and revocation must not prevent the coordinator from completing rollback.
    HorusConnectProtocol::directory($root.'/app/deployment');
    $coordinator=<<<'PY'
import json,sys,pathlib,time,os
root=pathlib.Path(__ROOT__)
request=json.loads(pathlib.Path(sys.argv[sys.argv.index('--request')+1]).read_text())
mode=json.loads((root/'process-mode.json').read_text())['state']
result={'id':request['id'],'panel':request['panel'],'operation':request['operation'],'state':mode,'phase':'updating_main' if mode=='recovering' else 'failed','updated_at':int(time.time())}
if mode=='recovering':result.update(error='MAINTENANCE_CONNECTION',retry_at=int(time.time())+120)
else:result.update(error='ACCOUNT_OR_SUBSCRIPTION_REVOKED',rollback=True)
target=root/'maintenance/runs'/(request['id']+'.json');target.write_text(json.dumps(result));target.chmod(0o600)
(root/'process-invocations.txt').open('a').write(mode+'\n')
PY;
    file_put_contents($root.'/app/deployment/maintenance_coordinator.py',str_replace('__ROOT__',json_encode($root,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$coordinator));chmod($root.'/app/deployment/maintenance_coordinator.py',0600);
    HorusConnectProtocol::write($root.'/process-mode.json',['state'=>'recovering']);[$reconnecting]=$wire('SER3',array_replace($valid,['idempotency_key'=>str_repeat('e',32)]));$engine->accept('SER3',$reconnecting);$engine->execute($reconnecting['id']);
    $recovering=$clients['SER3']->status()['job'];check($recovering['state']==='recovering'&&$recovering['error']==='MAINTENANCE_CONNECTION','A reconnect receipt was converted to permanent failure');check(!in_array($reconnecting['id'],$engine->pending(),true),'Reconnect backoff was not respected');
    $registry->subscription('SER3',1,false);HorusConnectProtocol::write($root.'/process-mode.json',['state'=>'failed']);$engine->execute($reconnecting['id']);
    $recovered=$clients['SER3']->status()['job'];check($recovered['state']==='failed'&&$recovered['rollback']===true,'Account revocation stopped reconciliation before completed hosts could be rolled back');check(count(file($root.'/process-invocations.txt'))===2,'Revoked task never returned to the coordinator for cleanup');

    // Root-private throttling is shared across worker instances and does not
    // rely on any file a tenant pool can replace.
    for($attempt=0;$attempt<10;$attempt++){[$guess]=$wire('SER2',array_replace($valid,['idempotency_key'=>bin2hex(random_bytes(16)),'account_password'=>'wrong-worker-proof']));rejects(fn()=>$engine->accept('SER2',$guess),'CONFIRM_PASSWORD_REQUIRED');}
    $secondWorker=new Store($root.'/lifecycle');[$blocked]=$wire('SER2',array_replace($valid,['idempotency_key'=>bin2hex(random_bytes(16))]));rejects(fn()=>$secondWorker->confirmRequestPassword($blocked,$registry),'CONFIRM_PASSWORD_RATE_LIMIT');
    $rootDb=new PDO('sqlite:'.$root.'/lifecycle/jobs.sqlite');$limits=$rootDb->query('SELECT scope,failures FROM confirmation_limits')->fetchAll(PDO::FETCH_ASSOC);check(count($limits)===1&&(int)$limits[0]['failures']===10&&strlen($limits[0]['scope'])===64,'Root confirmation throttling is not bounded or exposes account identifiers');
    $rootDb->exec('UPDATE confirmation_limits SET started='.(time()-901));$secondWorker->confirmRequestPassword($blocked,$registry);check((int)$rootDb->query('SELECT COUNT(*) FROM confirmation_limits')->fetchColumn()===0,'A valid proof did not recover after the root rate-limit window');

    echo "PASS Maintenance root password proofs, forged-pool rejection, bounded root rate limits, encrypted queue, tenant authorization, idempotency and durable reconnect/rollback handoff\n";
}finally{
    unset($engine,$registry,$lifecycle,$db,$registryDb);
    check(str_starts_with($root,sys_get_temp_dir().'/horus-maintenance-client-'),'Unsafe test cleanup target');
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $file){if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($root);
}
