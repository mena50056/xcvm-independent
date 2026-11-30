<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/runtime/ConnectProtocol.php';
require __DIR__.'/PanelPath.php';
if(PHP_SAPI!=='cli')exit(1);
$a=getopt('',['state:','origin:','username:','main:','grant:','expires:','ca:','disable:','trusted-proxy:','base-path:']);
try{
    $state=$a['state']??'';if(!str_starts_with($state,'/'))throw new RuntimeException('Use a private absolute --state outside the document root');
    HorusConnectProtocol::directory($state);$lock=fopen($state.'/config.lock','c');chmod($state.'/config.lock',0600);flock($lock,LOCK_EX);
    $accounts=is_file($state.'/accounts.json')?HorusConnectProtocol::load($state.'/accounts.json'):[];
    if(isset($a['disable'])){if(!isset($accounts[$a['disable']]))throw new RuntimeException('Unknown account');$accounts[$a['disable']]['enabled']=false;HorusConnectProtocol::write($state.'/accounts.json',$accounts);echo "Account disabled; active sessions revoked.\n";exit;}
    $username=$a['username']??'';$origin=$a['origin']??'';$main=$a['main']??'';$expires=strtotime($a['expires']??'');
    if(!preg_match('/^[A-Za-z0-9_.@-]{1,80}$/D',$username)||!preg_match('~^https://[^/]+$~D',$origin)||!str_starts_with($main,'https://')||!$expires||$expires<=time())throw new RuntimeException('Required: --state --origin https://ui.example --username NAME --main https://main.example --grant PRIVATE.json --expires YYYY-MM-DD');
    $grant=HorusConnectProtocol::load($a['grant']??'');
    if(!preg_match('/^[a-f0-9]{24}$/D',(string)($grant['key_id']??''))||!preg_match('/^[a-f0-9]{64}$/D',(string)($grant['secret']??'')))throw new RuntimeException('Invalid integration export');
    fwrite(STDERR,"Read the new UI password from stdin (minimum 14 characters):\n");$password=rtrim((string)fgets(STDIN),"\r\n");if(strlen($password)<14||strlen($password)>1024)throw new RuntimeException('Password length must be 14..1024');
    $accounts[$username]=['password_hash'=>password_hash($password,PASSWORD_DEFAULT),'session_version'=>bin2hex(random_bytes(16)),'enabled'=>true,'expires'=>$expires,'main_url'=>rtrim($main,'/'),'ca_file'=>$a['ca']??null,'key_id'=>$grant['key_id'],'secret'=>$grant['secret'],'operations'=>$grant['operations']];unset($password);
    $config=['origin'=>$origin,'trusted_proxies'=>isset($a['trusted-proxy'])?[(string)$a['trusted-proxy']]:[]];
    $base=HorusPanelPath::normalize((string)($a['base-path']??''));if($base!=='')$config['base_path']=$base;
    if(is_file($state.'/config.json')&&HorusConnectProtocol::load($state.'/config.json')!==$config)throw new RuntimeException('Existing origin/proxy config differs; update it explicitly');
    HorusConnectProtocol::write($state.'/config.json',$config);HorusConnectProtocol::write($state.'/accounts.json',$accounts);echo "Hosted UI account provisioned; no customer database copied.\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}finally{if(isset($lock)){flock($lock,LOCK_UN);fclose($lock);}}
