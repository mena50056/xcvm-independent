<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/hosted-ui/server/RegistryStore.php';require dirname(__DIR__).'/hosted-ui/lifecycle/Store.php';
require dirname(__DIR__).'/hosted-ui/lifecycle/Configuration.php';
$args=getopt('',['registry:','state:','snapshots:','app-root:','php:','catalog:','peer:','plan']);
try{
    $config=[];foreach(['registry','state','snapshots','app-root','php','catalog'] as $key){$value=(string)($args[$key]??'');if(!preg_match('~^/[A-Za-z0-9_./-]+$~D',$value)||in_array('..',explode('/',$value),true))throw new RuntimeException('ABSOLUTE_PRIVATE_PATHS_REQUIRED');$config[str_replace('-','_',$key)]=$value;}
    $peer=$args['peer']??'';if(!filter_var($peer,FILTER_VALIDATE_IP))throw new RuntimeException('PUBLIC_GUI_PEER_REQUIRED');$config['peer']=$peer;$config['policy']=['denied_addresses'=>[$peer]];
    $unit='[Unit]' . "\nDescription=Horus customer MAIN provisioning\nAfter=network-online.target\nWants=network-online.target\n[Service]\nType=simple\nExecStart=".$config['php'].' '.$config['app_root'].'/hosted-ui/lifecycle/worker.php --config '.$config['state']."/config.json\nRestart=on-failure\nRestartSec=5\nTimeoutStopSec=4000\nKillMode=process\nUMask=0077\nNice=10\n[Install]\nWantedBy=multi-user.target\n";
    if(isset($args['plan'])){echo json_encode(['config'=>$config,'service'=>$unit,'requires'=>['root-only worker','SSH2 + sodium + PDO SQLite CLI profile','verified hosted-full MAIN catalog'],'services_restarted'=>false],JSON_PRETTY_PRINT).PHP_EOL;exit;}
    if(posix_geteuid()!==0)throw new RuntimeException('ROOT_WORKER_SETUP_REQUIRED');
    if(!is_file($config['php'])||!is_file($config['app_root'].'/hosted-ui/lifecycle/worker.php'))throw new RuntimeException('VERIFIED_WORKER_AND_PHP_REQUIRED');
    \Horus\Lifecycle\Configuration::privatePath($config['php'],false,false);
    \Horus\Lifecycle\Configuration::privatePath($config['app_root'],true,false);
    \Horus\Lifecycle\Configuration::privatePath($config['registry'],true);
    \Horus\Lifecycle\Configuration::privatePath($config['snapshots'],true,false);
    \Horus\Lifecycle\Configuration::catalog($config['catalog']);
    $p=proc_open([$config['php'],'-r','require '.var_export(dirname(__DIR__).'/hosted-ui/lifecycle/Configuration.php',true).'; \\Horus\\Lifecycle\\Configuration::dependencies();'],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
    if(!is_resource($p)||proc_close($p)!==0)throw new RuntimeException('CONTROL_CLI_EXTENSION_REQUIRED');
    $path='/etc/systemd/system/horus-ui-lifecycle.service';if(is_file($path)&&file_get_contents($path)!==$unit)throw new RuntimeException('PRESERVE_AND_REVIEW_EXISTING_WORKER_UNIT');
    $store=new \Horus\Lifecycle\Store($config['state']);$registry=new HorusUiRegistry($config['registry']);$registry->configureLifecycle($store->publicKey());
    HorusConnectProtocol::write($config['state'].'/config.json',$config);
    foreach($registry->listing() as $panel){$user='horusui_'.strtolower($panel['id']);$registry->export($panel['id'],$config['snapshots'],posix_getpwnam($user)?$user:null);}
    file_put_contents($path,$unit);chmod($path,0644);
    echo "Customer MAIN lifecycle configured for all current and future panels. Validate the dedicated CLI PHP extensions, then enable horus-ui-lifecycle. No MAIN or AI service was restarted.\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
