<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||posix_geteuid()!==0)exit(1);
require dirname(__DIR__).'/server/RegistryStore.php';require dirname(__DIR__).'/lifecycle/Store.php';require __DIR__.'/Engine.php';
$args=getopt('',['config:','lifecycle:','id:']);
try{$l=\HorusConnectProtocol::load((string)$args['lifecycle']);$engine=new \Horus\Maintenance\Engine((string)$args['config'],new HorusUiRegistry($l['registry']),new \Horus\Lifecycle\Store($l['state']));$engine->execute((string)$args['id']);}
catch(Throwable $e){error_log('Horus maintenance worker stopped: '.get_class($e));exit(1);}
