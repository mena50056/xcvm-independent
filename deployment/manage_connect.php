<?php
declare(strict_types=1);
require dirname(__DIR__).'/runtime/ConnectProtocol.php';
if(PHP_SAPI!=='cli')exit(1);
$a=getopt('',['state:','actor:','label:','export:','revoke:','read-only']);
$state=rtrim((string)($a['state']??getenv('XCVM_LAB_STATE')),'/');
if(!$state||!is_dir($state)){fwrite(STDERR,"Specify the existing MAIN --state directory.\n");exit(1);}
$dir=$state.'/connect';HorusConnectProtocol::directory($dir);$lock=fopen($dir.'/config.lock','c');chmod($dir.'/config.lock',0600);flock($lock,LOCK_EX);
try {
    $file=$dir.'/grants.json';$grants=is_file($file)?HorusConnectProtocol::load($file):[];
    if(isset($a['revoke'])){
        if(!isset($grants[$a['revoke']]))throw new RuntimeException('Unknown integration');
        $grants[$a['revoke']]['enabled']=false;HorusConnectProtocol::write($file,$grants);echo "Integration revoked.\n";exit;
    }
    $actor=filter_var($a['actor']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $export=$a['export']??'';
    if(!$actor||!str_starts_with($export,'/')||file_exists($export))throw new RuntimeException('Use --actor ID --label NAME --export /private/new-file.json');
    putenv('XCVM_LAB_STATE='.$state);require dirname(__DIR__).'/runtime/bootstrap.php';require dirname(__DIR__).'/panel/src/bootstrap.php';XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
    $pdo=XC_VM::db_connect();$query=$pdo->prepare('SELECT u.status,g.is_admin FROM users u JOIN users_groups g ON g.group_id=u.member_group_id WHERE u.id=?');$query->execute([$actor]);$row=$query->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)$row['status']!==1||empty($row['is_admin']))throw new RuntimeException('An enabled MAIN admin is required');
    $id=bin2hex(random_bytes(12));$ops=HorusConnectProtocol::OPERATIONS;
    if(isset($a['read-only']))$ops=array_values(array_diff($ops,HorusConnectProtocol::WRITES,['sources.probe']));
    $grants[$id]=['actor_id'=>$actor,'enabled'=>true,'label'=>substr((string)($a['label']??'Horus MAIN'),0,100),'secret'=>bin2hex(random_bytes(32)),'operations'=>$ops,'created'=>time()];
    HorusConnectProtocol::write($export,['key_id'=>$id]+$grants[$id]);HorusConnectProtocol::write($file,$grants);
    echo "Integration created: $id\nPrivate export written; transfer securely, then remove it after pairing.\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}finally{flock($lock,LOCK_UN);fclose($lock);}
