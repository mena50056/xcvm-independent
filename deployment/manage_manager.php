<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||posix_geteuid()!==0)exit(1);
require dirname(__DIR__).'/hosted-ui/manager/Store.php';
use Horus\Manager\Common;
$a=getopt('',['state:','web-state:','username:','receipt:','owner:','reset','reset-mfa']);
try{
    foreach(['state','web-state','receipt'] as $key)if(!preg_match('~^/[A-Za-z0-9_./-]+$~D',(string)($a[$key]??''))||in_array('..',explode('/',$a[$key]),true))throw new RuntimeException('PRIVATE_ABSOLUTE_PATH_REQUIRED');
    $user=posix_getpwnam($a['owner']??'horus_manager');if(!$user||$user['uid']===0)throw new RuntimeException('ISOLATED_MANAGER_USER_REQUIRED');$state=$a['web-state'];$owner=lstat($state);
    if(!$owner||is_link($state)||$owner['uid']!==$user['uid']||($owner['mode']&0077)!==0)throw new RuntimeException('PRIVATE_STATE_REQUIRED');
    $out=$a['receipt'];if(file_exists($out)||is_link($out))throw new RuntimeException('NEW_RECEIPT_REQUIRED');$dir=dirname($out);Common::directory($dir);if(lstat($dir)['uid']!==0)throw new RuntimeException('ROOT_RECEIPT_REQUIRED');
    $username=$a['username']??'owner';if(!preg_match('/^[A-Za-z0-9_.@-]{1,80}$/D',$username))throw new RuntimeException('INVALID_USERNAME');
    if(isset($a['reset-mfa'])&&!isset($a['reset']))throw new RuntimeException('RESET_REQUIRED');
    $lock=fopen($state.'/owner.lock','c');chmod($state.'/owner.lock',0600);chown($state.'/owner.lock',$user['uid']);chgrp($state.'/owner.lock',$user['gid']);flock($lock,LOCK_EX);
    try{
        if(is_file($state.'/owner.json')&&!isset($a['reset']))throw new RuntimeException('OWNER_ALREADY_EXISTS');
        $previous=is_file($state.'/owner.json')?Common::read($state.'/owner.json',8192):[];
        $password=rtrim(strtr(base64_encode(random_bytes(24)),'+/','-_'),'=');$account=['username'=>$username,'password_hash'=>password_hash($password,PASSWORD_DEFAULT),'version'=>bin2hex(random_bytes(16)),'enabled'=>true];
        if(!empty($previous['mfa'])&&!isset($a['reset-mfa']))$account['mfa']=$previous['mfa'];
        Common::write($out,['username'=>$username,'password'=>$password]);Common::write($state.'/owner.json',$account,['uid'=>$user['uid'],'gid'=>$user['gid']]);
    }finally{flock($lock,LOCK_UN);fclose($lock);}
    $store=new \Horus\Manager\Store($a['state']);
    echo json_encode(['worker_public'=>$store->publicKey(),'receipt_written'=>true]).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
