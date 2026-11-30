<?php
declare(strict_types=1);
require __DIR__.'/../runtime/OriginalPanelPeer.php';
require __DIR__.'/../runtime/ConnectProtocol.php';
$dir=sys_get_temp_dir().'/horus-original-'.bin2hex(random_bytes(6));HorusConnectProtocol::directory($dir);
$key=bin2hex(random_bytes(32));$config=['enabled'=>true,'peer_ips'=>['192.0.2.10'],'secret'=>$key,'ui_origin'=>'https://panel.example:444'];
HorusConnectProtocol::write($dir.'/original-ui.json',$config);
$server=['REQUEST_URI'=>'/horus_xc/streams?filter=1','REMOTE_ADDR'=>'192.0.2.10','HTTP_HOST'=>'main.example','HTTP_X_HORUS_ORIGINAL_KEY'=>$key,'HTTP_X_HORUS_ORIGINAL_VIEWER'=>'198.51.100.5','HTTP_X_HORUS_ORIGINAL_HOST'=>'panel.example:444'];
$resolved=HorusOriginalPanelPeer::resolve($server,$dir);
require __DIR__.'/../runtime/ManagementMode.php';HorusConnectProtocol::write($dir.'/management.json',['mode'=>'hosted','ui_origin'=>'https://panel.example:444']);
$prior=$_SERVER;$_SERVER=$resolved;if(HorusManagementMode::handle('/horus_xc/streams',$dir)!==false)throw new RuntimeException('Verified original relay was blocked');$_SERVER=$prior;
if($resolved['REMOTE_ADDR']!=='198.51.100.5'||$resolved['HTTP_HOST']!=='panel.example:444'||empty($resolved['HORUS_ORIGINAL_RELAY'])||isset($resolved['HTTP_X_HORUS_ORIGINAL_KEY'])||isset($_SESSION['hash']))throw new RuntimeException('Relay must preserve viewer context without signing the user in');
foreach(['REMOTE_ADDR'=>'198.51.100.5','HTTP_X_HORUS_ORIGINAL_KEY'=>bin2hex(random_bytes(32)),'HTTP_X_HORUS_ORIGINAL_VIEWER'=>'not-an-ip','HTTP_X_HORUS_ORIGINAL_HOST'=>'attacker.example'] as $field=>$value){$bad=array_replace($server,[$field=>$value]);try{HorusOriginalPanelPeer::resolve($bad,$dir);throw new RuntimeException('Forged context accepted');}catch(HorusConnectError $e){if($e->status!==403)throw $e;}}
$local=$server;unset($local['HTTP_X_HORUS_ORIGINAL_KEY']);if(HorusOriginalPanelPeer::resolve($local,$dir)!==$local)throw new RuntimeException('Local requests changed');
foreach(['/get.php','/play/token.ts','/cluster/v1/status','/horus-connect/v1/rpc'] as $path){$media=array_replace($server,['REQUEST_URI'=>$path]);if(HorusOriginalPanelPeer::resolve($media,'/missing')!==$media)throw new RuntimeException('Non-admin route depends on UI');}
unlink($dir.'/original-ui.json');unlink($dir.'/management.json');rmdir($dir);echo "PASS Original-panel relay context, peer/key/host validation, native login preserved and media independence\n";
