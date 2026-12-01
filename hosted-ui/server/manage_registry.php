<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/RegistryStore.php';
$a=getopt('',['state:','command:','panel:','origin:','days:','username:','credentials-out:','main:','grant:','ca:','disabled','snapshots:','owner:','out:','from:','key-file:']);
try {
    $state=$a['state']??'';if(!str_starts_with($state,'/'))throw new RuntimeException('PRIVATE_ABSOLUTE_STATE_REQUIRED');$command=$a['command']??'list';$id=$a['panel']??'';
    if($command==='restore'){HorusUiRegistry::restore($a['from']??'',$a['key-file']??'',$state);echo "Registry restored into a new directory. Export snapshots before switching traffic.\n";exit;}
    $registry=new HorusUiRegistry($state);
    if(in_array($command,['create','reset'],true)){
        $out=$a['credentials-out']??'';if(!str_starts_with($out,'/')||file_exists($out))throw new RuntimeException('Use --credentials-out /private/new-receipt.json; passwords are never printed');
        $parent=dirname($out);if(!is_dir($parent)&&!mkdir($parent,0700,true))throw new RuntimeException('CREDENTIAL_DIRECTORY_FAILED');
        if(is_link($parent)||(fileperms($parent)&0077)!==0)throw new RuntimeException('Use a private 0700 directory for login receipts');
        $login=$command==='create'?$registry->create($id,$a['origin']??'',(int)($a['days']??30),$a['username']??'admin'):$registry->reset($id,$a['username']??'admin');HorusConnectProtocol::write($out,$login);unset($login);echo "Private one-time login receipt written.\n";
    }elseif($command==='subscription')$registry->subscription($id,(int)($a['days']??30),!isset($a['disabled']));
    elseif($command==='rehost')$registry->rehost($id,$a['origin']??'');
    elseif($command==='pair')$registry->pair($id,$a['main']??'',HorusConnectProtocol::load($a['grant']??''),isset($a['ca'])?(string)file_get_contents($a['ca']):'');
    elseif($command==='pair-runtime')$registry->pairRuntime($id,$a['main']??'',HorusConnectProtocol::load($a['grant']??''),isset($a['ca'])?(string)file_get_contents($a['ca']):'');
    elseif($command==='list'){echo HorusConnectProtocol::json($registry->listing()).PHP_EOL;exit;}
    elseif($command==='audit'){echo HorusConnectProtocol::json($registry->auditLog($id)).PHP_EOL;exit;}
    elseif($command==='backup'){$registry->backup($a['out']??'');echo "Private registry and separate master-key backup written.\n";exit;}
    elseif($command!=='export')throw new RuntimeException('UNKNOWN_REGISTRY_COMMAND');
    $snapshots=$a['snapshots']??dirname($state).'/panels';
    $owner=$a['owner']??null;$defaultOwner='horusui_'.strtolower($id);
    if($owner===null&&function_exists('posix_getpwnam')&&posix_getpwnam($defaultOwner))$owner=$defaultOwner;
    echo 'Panel snapshot exported: '.$registry->export($id,$snapshots,$owner).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}
