<?php
declare(strict_types=1);
require __DIR__.'/../panel/src/vendor/autoload.php';
use XcVm\Domain\Backup\IndependentRecovery;
use XcVm\Domain\Backup\RecoveryBundle;
$root=sys_get_temp_dir().'/horus-main-recovery-'.bin2hex(random_bytes(8));mkdir($root,0700);mkdir($root.'/state',0700);mkdir($root.'/state/ui-runtime',0700);mkdir($root.'/config',0700);
try {
    $grant=json_encode(['application-key'=>['secret'=>bin2hex(random_bytes(32))]],JSON_THROW_ON_ERROR);
    foreach(['master.key'=>random_bytes(32),'identity.json'=>'{}','config.enc'=>'main-db-only','management.json'=>'{"mode":"hosted"}','ui-runtime/grants.json'=>$grant,'registry.sqlite'=>'vendor-registry-must-not-travel'] as $name=>$data)file_put_contents($root.'/state/'.$name,$data);
    $files=IndependentRecovery::files($root.'/state',$root.'/config');
    if(($files['independent/state/ui-runtime/grants.json']??null)!==$grant||!isset($files['independent/state/management.json'])||isset($files['independent/state/registry.sqlite']))throw new RuntimeException('MAIN recovery scope mismatch');
    $pass=bin2hex(random_bytes(32));$bundle=RecoveryBundle::seal($files,$pass,time());
    if(str_contains($bundle,$grant))throw new RuntimeException('Private runtime grant leaked from encrypted backup');
    RecoveryBundle::extract(RecoveryBundle::open($bundle,$pass),$root.'/restored');
    if(file_get_contents($root.'/restored/independent/state/ui-runtime/grants.json')!==$grant)throw new RuntimeException('MAIN runtime grant was lost on restore');
} finally {
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($walk as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());rmdir($root);
}
echo "PASS Encrypted MAIN management recovery includes its grants and excludes vendor registry\n";
