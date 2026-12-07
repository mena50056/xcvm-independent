<?php
declare(strict_types=1);
require dirname(__DIR__) . '/panel/src/Domain/Backup/IndependentRecovery.php';
use XcVm\Domain\Backup\IndependentRecovery;
function mirrorRecoveryCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
$root=sys_get_temp_dir().'/catalog-recovery-'.bin2hex(random_bytes(5));mkdir($root,0700);mkdir($root.'/state',0700);mkdir($root.'/config',0700);mkdir($root.'/state/catalog-mirror',0700);
try {
    foreach(['master.key'=>random_bytes(32),'identity.json'=>'{}','config.enc'=>'sealed config'] as $name=>$bytes)file_put_contents($root.'/state/'.$name,$bytes);
    $mirror=$root.'/state/catalog-mirror';$key=random_bytes(32);$export=json_encode(['schema'=>1,'sources'=>[['id'=>4,'uuid'=>str_repeat('a',32),'secret'=>'SEALED_SOURCE_SENTINEL']]],JSON_THROW_ON_ERROR);
    file_put_contents($mirror.'/source.key',$key);file_put_contents($mirror.'/sources.recovery.json',$export);file_put_contents($mirror.'/state.sqlite','ACTIVE_QUEUE_SENTINEL');
    $files=IndependentRecovery::files($root.'/state',$root.'/config');
    mirrorRecoveryCheck($files['independent/state/catalog-mirror/source.key']===$key&&$files['independent/state/catalog-mirror/sources.recovery.json']===$export,'Recovery preserves the paired source key and source identities');
    mirrorRecoveryCheck(!str_contains(implode('', $files),'ACTIVE_QUEUE_SENTINEL'),'Recovery does not replay imports or copy catalog staging records');
    $manifest=json_decode($files['independent/manifest.json'],true,32,JSON_THROW_ON_ERROR);
    mirrorRecoveryCheck($manifest['files']['independent/state/catalog-mirror/sources.recovery.json']===hash('sha256',$export),'Source recovery file is covered by the encrypted bundle manifest');
    unlink($mirror.'/source.key');
    try {IndependentRecovery::files($root.'/state',$root.'/config');throw new LogicException('Missing source key accepted');}catch(RuntimeException $error){mirrorRecoveryCheck(!($error instanceof LogicException),'Incomplete source recovery is refused');}
} finally {
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($root);
}
