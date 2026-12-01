<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/Configuration.php';require __DIR__.'/MonitorStore.php';require dirname(__DIR__).'/server/RegistryStore.php';
$args=getopt('',['config:','peer:','once']);$children=[];
try{
    $path=(string)($args['config']??'');$c=\Horus\Manager\Configuration::load($path);if(!extension_loaded('curl'))throw new RuntimeException('WORKER_EXTENSION_REQUIRED');
    $peer=$args['peer']??parse_url($c['origin'],PHP_URL_HOST);if(!filter_var($peer,FILTER_VALIDATE_IP)){
        $lifecycle=$c['lifecycle_state'].'/config.json';$peer=is_file($lifecycle)?\Horus\Manager\Common::read($lifecycle,32768)['peer']??null:null;
    }
    if(!filter_var($peer,FILTER_VALIDATE_IP))throw new RuntimeException('MONITOR_PEER_REQUIRED');
    $lock=fopen($c['state'].'/monitor.lock','c');chmod($c['state'].'/monitor.lock',0600);if(!flock($lock,LOCK_EX|LOCK_NB))exit;
    $store=new \Horus\Manager\MonitorStore($c['state']);$registry=new HorusUiRegistry($c['registry']);$once=isset($args['once']);$seen=[];$beat=0;$cleaned=0;
    do{
        $now=time();if($now-$beat>=3){$store->heartbeat($now);$beat=$now;}$policy=$store->policy();$generation=$store->generation();
        if($now-$cleaned>=60){foreach(glob($c['state'].'/.monitor-ca-*')?:[] as $old)if(preg_match('/^\.monitor-ca-[a-f0-9]{24}$/D',basename($old))&&!is_link($old)&&is_file($old)&&fileowner($old)===0&&filemtime($old)<$now-60)unlink($old);$cleaned=$now;}
        foreach($children as $id=>&$child){
            $chunk=stream_get_contents($child['pipe']);if(is_string($chunk))$child['buffer'].=$chunk;
            if(strlen($child['buffer'])>65536)proc_terminate($child['process']);
            $state=proc_get_status($child['process']);if($state['running']&&microtime(true)<$child['deadline'])continue;
            if($state['running'])proc_terminate($child['process']);$extra=stream_get_contents($child['pipe']);if(is_string($extra))$child['buffer'].=$extra;fclose($child['pipe']);proc_close($child['process']);
            $value=['main'=>['status'=>'error','reason'=>'timeout'],'gui'=>['status'=>'error','reason'=>'timeout']];
            foreach(explode("\n",substr($child['buffer'],0,65536)) as $line){$out=json_decode($line,true,16);if(is_array($out)){if(is_array($out['gui']??null))$value['gui']=$out['gui'];if(!empty($out['complete']))$value=array_replace($value,$out);}}
            $value['generation']=$child['generation'];$store->record($id,$child['binding'],$value,$now);$seen[$id]=true;unset($children[$id]);
        }unset($child);
        $panels=$registry->monitorListing();$samples=$store->samples();
        usort($panels,static fn($a,$b)=>($samples[$a['id']]['checked']??0)<=>($samples[$b['id']]['checked']??0));
        if($policy['enabled'])foreach($panels as $panel){
            $id=$panel['id'];if(isset($children[$id])||$once&&isset($seen[$id]))continue;if(count($children)>=$policy['concurrency'])break;
            $sample=$samples[$id]??null;if(!$once&&$sample&&($sample['value']['generation']??0)===$generation&&$sample['binding']===$panel['connection_version']&&$sample['checked']<=$now+30&&$sample['checked']>$now-$policy['interval_seconds'])continue;
            $command=['/usr/bin/timeout','--signal=TERM','--kill-after=1',(string)($policy['timeout_seconds']+3),$c['php'],'-d','display_errors=0','-d','memory_limit=32M',$c['app_root'].'/hosted-ui/manager/monitor-probe.php','--config',$path,'--panel',$id,'--peer',$peer];
            $process=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
            if(!is_resource($process)){$store->record($id,$panel['connection_version'],['main'=>['status'=>'error','reason'=>'configuration']],$now);$seen[$id]=true;continue;}
            stream_set_blocking($pipes[1],false);$children[$id]=['process'=>$process,'pipe'=>$pipes[1],'buffer'=>'','binding'=>$panel['connection_version'],'generation'=>$generation,'deadline'=>microtime(true)+$policy['timeout_seconds']+5];
        }
        if($once&&(!$policy['enabled']||count($seen)>=count($panels))&&!$children)break;
        usleep(250000);
    }while(true);
}catch(Throwable $error){error_log('Horus monitor stopped: '.get_class($error));exit(1);}
finally{foreach($children as $child){proc_terminate($child['process']);fclose($child['pipe']);proc_close($child['process']);}}
