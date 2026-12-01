<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/server/RegistryStore.php';require __DIR__.'/Engine.php';require __DIR__.'/SshDriver.php';
require __DIR__.'/Configuration.php';
$args=getopt('',['config:','id:']);
try{
    $config=\Horus\Lifecycle\Configuration::load((string)$args['config']);$store=new \Horus\Lifecycle\Store($config['state']);$registry=new HorusUiRegistry($config['registry']);$job=$store->job((string)$args['id']);
    $handles=[];
    foreach(['job-'.$job['id'],'panel-'.$job['panel'],'target-'.hash('sha256',$job['ip'])] as $name){$f=fopen($config['state'].'/'.$name.'.lock','c');chmod($config['state'].'/'.$name.'.lock',0600);if(!$f||!flock($f,LOCK_EX|LOCK_NB))exit;$handles[]=$f;}
    if(!in_array($job['state'],['queued','running','recovering'],true))exit;
    $engine=new \Horus\Lifecycle\Engine($store,$registry,new \Horus\Lifecycle\SshDriver($config,$registry),$config['policy']??[],$config['snapshots']);$engine->tick($job);
}catch(Throwable $e){error_log('Horus lifecycle job stopped: '.get_class($e));exit(1);}
