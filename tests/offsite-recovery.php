<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/vendor/autoload.php';
use XcVm\Domain\Backup\{BackupArchive,RecoveryBundle,IndependentRecovery,OffsiteBackup};
function checkRecovery(bool $ok,string $message):void { if(!$ok)throw new RuntimeException($message); }
function deniedRecovery(callable $call,string $destination):void {
    try{$call();throw new LogicException('Unsafe operation accepted');}catch(LogicException $e){throw $e;}catch(Throwable $e){}
    checkRecovery(!file_exists($destination),'Failed authentication published plaintext');
}
$dir=sys_get_temp_dir().'/horus-recovery-'.bin2hex(random_bytes(5));mkdir($dir,0700);$pass='test-only-recovery-passphrase-'.bin2hex(random_bytes(16));
$oldMasterEnvironment=getenv('HORUS_MASTER_ACTIVATION_CONFIG');
try {
    $sql=$dir.'/backup_fixture.sql';$f=fopen($sql,'wb');for($i=0;$i<128;$i++)fwrite($f,random_bytes(65536));fclose($f);
    $meta=BackupArchive::encrypt($sql,$sql.'.horus',$pass);
    checkRecovery($meta['bytes']===8388608,'Streaming file size');
    BackupArchive::decrypt($sql.'.horus',$dir.'/restored.sql',$pass);
    checkRecovery(hash_file('sha256',$sql)===hash_file('sha256',$dir.'/restored.sql'),'SQL round trip');
    deniedRecovery(fn()=>BackupArchive::decrypt($sql.'.horus',$dir.'/wrong.sql','wrong-recovery-passphrase-000000'),$dir.'/wrong.sql');
    $cipher=file_get_contents($sql.'.horus');$changed=$cipher;$changed[100]=chr(ord($changed[100])^1);file_put_contents($dir.'/changed.horus',$changed);
    deniedRecovery(fn()=>BackupArchive::decrypt($dir.'/changed.horus',$dir.'/tampered.sql',$pass),$dir.'/tampered.sql');
    foreach(['truncated'=>substr($cipher,0,-20),'appended'=>$cipher.'x','no-final'=>substr($cipher,0,-200)] as $name=>$bytes){file_put_contents($dir.'/'.$name.'.horus',$bytes);deniedRecovery(fn()=>BackupArchive::decrypt($dir.'/'.$name.'.horus',$dir.'/'.$name.'.sql',$pass),$dir.'/'.$name.'.sql');}
    try{BackupArchive::decrypt($sql.'.horus',$dir.'/restored.sql',$pass);throw new LogicException('Existing destination replaced');}catch(RuntimeException $e){}
    checkRecovery(hash_file('sha256',$sql)===hash_file('sha256',$dir.'/restored.sql'),'Existing plaintext protected');
    file_put_contents($dir.'/empty.sql','');BackupArchive::encrypt($dir.'/empty.sql',$dir.'/empty.horus',$pass);BackupArchive::decrypt($dir.'/empty.horus',$dir.'/empty-open.sql',$pass);checkRecovery(filesize($dir.'/empty-open.sql')===0,'Empty authenticated stream');
    mkdir($dir.'/state');mkdir($dir.'/config');mkdir($dir.'/config/horus_proxy');
    foreach(['master.key'=>random_bytes(32),'identity.json'=>'{"id":"test"}','config.enc'=>'config-state','root.enc'=>'signing-state','admin-login.json'=>'never-back-up-this'] as $name=>$data)file_put_contents($dir.'/state/'.$name,$data);
    file_put_contents($dir.'/config/proxy_secret','test-proxy-key');file_put_contents($dir.'/config/assistant.json','{"token":"test-key"}');file_put_contents($dir.'/config/horus_proxy/2.json','{"profile":{}}');file_put_contents($dir.'/config/horus_proxy/2.operation.json','{"state":"queued"}');
    $files=IndependentRecovery::files($dir.'/state',$dir.'/config');
    checkRecovery(isset($files['independent/state/master.key'],$files['independent/state/config.enc'],$files['independent/state/root.enc'],$files['independent/config/proxy_secret'],$files['independent/config/assistant.json']),'Independent identity, DB, signing, proxy and AI configuration');
    checkRecovery(!isset($files['independent/state/admin-login.json'],$files['independent/config/horus_proxy/2.operation.json']),'Login credentials and queued commands excluded');
    $masterName='independent/state/master-activation/config.json';
    checkRecovery(!isset($files[$masterName]),'MAIN without imported Master configuration remains recoverable');
    $master=$dir.'/state/master-activation';mkdir($master,0700);
    $masterConfig=json_encode(['schema'=>1,'enabled'=>true,'path'=>'/api/active','profile'=>'master_v1','context_id'=>str_repeat('a',32),'wire_key'=>'synthetic-master-application-key'],JSON_THROW_ON_ERROR);
    file_put_contents($master.'/config.json',$masterConfig);chmod($master.'/config.json',0600);file_put_contents($master.'/debug.json','UNRELATED_MASTER_DEBUG_MUST_NOT_TRAVEL');
    $files=IndependentRecovery::files($dir.'/state',$dir.'/config');
    checkRecovery(($files[$masterName]??null)===$masterConfig&&!str_contains(implode('', $files),'UNRELATED_MASTER_DEBUG_MUST_NOT_TRAVEL'),'Only the known private Master compatibility file is included exactly');
    $manifest=json_decode($files['independent/manifest.json'],true,32,JSON_THROW_ON_ERROR);
    checkRecovery(($manifest['files'][$masterName]??'')===hash('sha256',$masterConfig)&&str_contains($manifest['restore']['master_activation']??'','HORUS_MASTER_ACTIVATION_CONFIG'),'Master state has an integrity entry and explicit MAIN environment restore instructions');
    file_put_contents($master.'/config.json',$masterConfig.str_repeat(' ',32768-strlen($masterConfig)));
    checkRecovery(strlen(IndependentRecovery::files($dir.'/state',$dir.'/config')[$masterName])===32768,'Master recovery accepts its exact runtime size boundary');
    file_put_contents($master.'/config.json',str_repeat('x',32769));
    try{IndependentRecovery::files($dir.'/state',$dir.'/config');throw new LogicException('Oversized Master configuration accepted');}catch(RuntimeException $e){checkRecovery($e->getMessage()==='RECOVERY_MASTER_CONFIGURATION_LIMIT','Oversized Master configuration is refused');}
    file_put_contents($master.'/config.json',$masterConfig);
    if(DIRECTORY_SEPARATOR==='/'){
        chmod($master.'/config.json',0644);
        try{IndependentRecovery::files($dir.'/state',$dir.'/config');throw new LogicException('Public Master configuration accepted');}catch(RuntimeException $e){checkRecovery($e->getMessage()==='RECOVERY_MASTER_CONFIGURATION_PERMISSIONS','Master application key must have owner-only permissions');}
        chmod($master.'/config.json',0600);
        rename($master,$dir.'/state/master-real');symlink($dir.'/state/master-real',$master);
        try{IndependentRecovery::files($dir.'/state',$dir.'/config');throw new LogicException('Linked Master directory accepted');}catch(RuntimeException $e){checkRecovery($e->getMessage()==='INVALID_RECOVERY_DIRECTORY','Master parent symlink is refused even within the state root');}
        unlink($master);rename($dir.'/state/master-real',$master);
        rename($master.'/config.json',$master.'/real.json');symlink($master.'/real.json',$master.'/config.json');
        try{IndependentRecovery::files($dir.'/state',$dir.'/config');throw new LogicException('Linked Master file accepted');}catch(RuntimeException $e){checkRecovery($e->getMessage()==='INVALID_RECOVERY_DIRECTORY','Master file symlink is refused');}
        unlink($master.'/config.json');symlink($master.'/missing.json',$master.'/config.json');
        try{IndependentRecovery::files($dir.'/state',$dir.'/config');throw new LogicException('Broken Master link silently omitted');}catch(RuntimeException $e){checkRecovery($e->getMessage()==='INVALID_RECOVERY_DIRECTORY','Broken Master file symlink is not silently omitted');}
        unlink($master.'/config.json');rename($master.'/real.json',$master.'/config.json');
    }
    $files=IndependentRecovery::files($dir.'/state',$dir.'/config');
    $bundle=RecoveryBundle::seal($files,$pass,time());checkRecovery(!str_contains($bundle,'test-proxy-key')&&!str_contains($bundle,'synthetic-master-application-key'),'Bundle secrets encrypted');$opened=RecoveryBundle::open($bundle,$pass);checkRecovery($opened!==null,'Bundle authenticates');RecoveryBundle::extract($opened,$dir.'/unpacked');
    checkRecovery(file_get_contents($dir.'/unpacked/independent/state/master.key')===file_get_contents($dir.'/state/master.key'),'Recovery identity restored');
    $restoredMaster=realpath($dir.'/unpacked/'.$masterName);
    checkRecovery(is_string($restoredMaster)&&file_get_contents($restoredMaster)===$masterConfig,'Master context and application key survive encrypted bundle extraction byte-for-byte');
    if(DIRECTORY_SEPARATOR==='/')checkRecovery((fileperms($restoredMaster)&0077)===0,'Restored Master configuration retains owner-only permissions');
    putenv('HORUS_MASTER_ACTIVATION_CONFIG');checkRecovery(\XcVm\Domain\Migration\MasterActivationRuntime::configuration()===null,'Restoring SQL or files alone does not silently select the imported backend');
    putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$restoredMaster);checkRecovery(\XcVm\Domain\Migration\MasterActivationRuntime::configuration()===json_decode($masterConfig,true),'Explicit recovered MAIN environment reopens the saved compatibility context');
    deniedRecovery(fn()=>RecoveryBundle::extract(['files'=>['../escape'=>'x']],$dir.'/bad-extract'),$dir.'/bad-extract');
    $targets=[['id'=>1],['id'=>2]];$pruned=[];$uploaded=[];
    $rows=OffsiteBackup::deliver(['backup_1.sql.horus'=>$sql.'.horus','recovery_1.bundle'=>$dir.'/empty.horus'],$targets,
        static function($t,$f,$n)use(&$uploaded){$uploaded[]=[$t['id'],$n];return null;},static fn($t,$f,$n)=>$t['id']===1?'corrupt':null,static function($t)use(&$pruned){$pruned[]=$t['id'];});
    checkRecovery($rows[0]['state']==='failed'&&$rows[1]['state']==='verified'&&$pruned===[2],'Only fully verified targets are pruned');
    checkRecovery(count($uploaded)===3,'Independent targets continue after a failed read back');
    echo "PASS: encrypted SQL, wrong key, tampering, truncation, final tag, exclusive output, independent and Master compatibility state, private path limits, safe extraction and retention after verification\n";
} finally {
    $oldMasterEnvironment===false?putenv('HORUS_MASTER_ACTIVATION_CONFIG'):putenv('HORUS_MASTER_ACTIVATION_CONFIG='.$oldMasterEnvironment);
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($walk as $p){$p->isDir()&&!$p->isLink()?rmdir($p->getPathname()):unlink($p->getPathname());}rmdir($dir);
}
