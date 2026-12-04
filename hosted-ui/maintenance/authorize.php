<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||posix_geteuid()!==0)exit(1);
require dirname(__DIR__).'/server/RegistryStore.php';require dirname(__DIR__).'/lifecycle/Configuration.php';
$args=getopt('',['config:','request:']);
try{
    foreach(['config','request'] as $name)\Horus\Lifecycle\Configuration::privatePath((string)$args[$name]);
    $config=HorusConnectProtocol::load($args['config']);$job=HorusConnectProtocol::load($args['request']);
    $registry=new HorusUiRegistry($config['registry']);
    if(!$registry->controlAccount($job['panel'],$job['actor'],$job['actor_version']))exit(1);
    $binding=$registry->controlBinding($job['panel']);if(!$binding||$binding['main_url']!==$job['main_url']||(int)$binding['revision']!==(int)$job['binding_revision'])exit(1);
    exit(0);
}catch(Throwable){exit(1);}
