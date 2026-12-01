<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/Configuration.php';require __DIR__.'/Engine.php';
$args=getopt('',['config:','once']);
try{
    $c=\Horus\Manager\Configuration::load((string)($args['config']??''));$store=new \Horus\Manager\Store($c['state']);$registry=new HorusUiRegistry($c['registry']);$lock=fopen($c['state'].'/worker.lock','c');chmod($c['state'].'/worker.lock',0600);if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
    $engine=new \Horus\Manager\Engine($store,$registry,new \Horus\Manager\SystemPoolDriver($c),$c);$owner=stat($c['web_state']);
    do{
        $files=glob($c['web_state'].'/request-*.json')?:[];sort($files);
        foreach(array_slice($files,0,20) as $file){
            if(!preg_match('/^request-([a-f0-9]{32})\.json$/D',basename($file),$m)||is_link($file))continue;$s=lstat($file);if(!$s||($s['mode']&0170000)!==0100000||$s['uid']!==$owner['uid']||$s['size']>131072)continue;
            try{$r=$store->decode(\Horus\Manager\Common::read($file,131072),$c['request_key']);if($r['id']!==$m[1])throw new RuntimeException('INVALID_REQUEST');$job=$store->accept($r);$engine->publishJob($job);}
            catch(Throwable $e){error_log('Horus manager rejected a queue envelope');}
            finally{unlink($file);}
        }
        foreach($store->pending() as $job)$engine->tick($job);
        $engine->publish();if(!array_key_exists('once',$args))sleep(3);
    }while(!array_key_exists('once',$args));
}catch(Throwable $e){$safe=['ROOT_WORKER_REQUIRED','WORKER_EXTENSION_REQUIRED','ROOT_CONFIG_REQUIRED','PRIVATE_STATE_REQUIRED','ISOLATED_MANAGER_POOL_REQUIRED','HTTPS_ORIGIN_REQUIRED','INVALID_MANAGER_PATH'];error_log('Horus manager worker stopped: '.(in_array($e->getMessage(),$safe,true)?$e->getMessage():get_class($e)));exit(1);}
