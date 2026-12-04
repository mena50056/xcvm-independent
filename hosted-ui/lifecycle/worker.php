<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/server/RegistryStore.php';require __DIR__.'/Engine.php';require __DIR__.'/SshDriver.php';
require __DIR__.'/Configuration.php';
require __DIR__.'/AccountChanges.php';
$args=getopt('',['config:','once']);
try{
    $config=\Horus\Lifecycle\Configuration::load((string)($args['config']??''));$store=new \Horus\Lifecycle\Store($config['state']);$registry=new HorusUiRegistry($config['registry']);
    $lock=fopen($config['state'].'/worker.lock','c');chmod($config['state'].'/worker.lock',0600);if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
    $driver=new \Horus\Lifecycle\SshDriver($config,$registry);$engine=new \Horus\Lifecycle\Engine($store,$registry,$driver,$config['policy']??[],$config['snapshots']);
    $accounts=new \Horus\Lifecycle\AccountChanges($config['state'],$registry,$config['snapshots']);
    $maintenance=null;if(isset($config['maintenance_config'])){require dirname(__DIR__).'/maintenance/Engine.php';$maintenance=new \Horus\Maintenance\Engine($config['maintenance_config'],$registry,$store);}
    $children=[];
    do{
        foreach($children as $id=>$process){if(!proc_get_status($process)['running']){proc_close($process);unset($children[$id]);}}
        foreach($registry->listing() as $panel){
            $state=rtrim($config['snapshots'],'/').'/'.$panel['id'];if(!is_dir($state)||is_link($state))continue;
            $owner=stat($state);
            foreach(glob($state.'/control-request-*.json')?:[] as $file){
                if(!preg_match('/^control-request-([a-f0-9]{32})\.json$/D',basename($file),$match)||is_link($file))continue;
                $info=lstat($file);if(!$info||($info['mode']&0170000)!==0100000||$info['uid']!==$owner['uid']||$info['size']>262144)continue;
                $request=null;
                try{
                    $raw=(string)file_get_contents($file,false,null,0,262145);if(strlen($raw)>262144)throw new RuntimeException('INVALID_REQUEST');
                    $request=$store->decode(json_decode($raw,true,20,JSON_THROW_ON_ERROR),$registry->controlKey($panel['id']));
                    if($request['id']!==$match[1])throw new RuntimeException('INVALID_REQUEST');
                    if(($request['operation']??null)==='maintenance'){
                        if(!$maintenance)throw new RuntimeException('MAINTENANCE_NOT_CONFIGURED');$maintenance->accept($panel['id'],$request);
                    }else{
                        if($maintenance&&in_array($request['operation']??'', ['prepare','confirm','account_password'],true))$maintenance->barrier($panel['id']);
                        if(($request['operation']??null)==='account_password')$accounts->accept($panel['id'],$request);else{$engine->request($panel['id'],$request);$engine->publish($panel['id'],'',$request['id']);}
                    }
                }catch(Throwable $e){
                    $safe=['BUSY','INVALID_SERVER','SERVER_ADDRESS_NOT_ALLOWED','SERVER_ALREADY_ASSIGNED','CURRENT_MAIN_REQUIRED','CONFIRMATION_REQUIRED','PLAN_EXPIRED','PANEL_CHANGED','MAINTENANCE_BUSY','MAINTENANCE_NOT_CONFIGURED','IDEMPOTENCY_CONFLICT','INVALID_MAINTENANCE_REQUEST','CONFIRM_PASSWORD_REQUIRED','CONFIRM_PASSWORD_RATE_LIMIT'];
                    $code=in_array($e->getMessage(),$safe,true)?$e->getMessage():'CONTROL_REQUEST_FAILED';
                    if(($request['operation']??null)==='maintenance'&&$maintenance)$maintenance->publish($panel['id'],['id'=>$match[1],'idempotency_key'=>$request['data']['idempotency_key']??'','error'=>$code]);
                    else $engine->publish($panel['id'],$code,$match[1]);
                    error_log('Horus control request '.json_encode(['panel'=>$panel['id'],'code'=>$code]));
                }finally{unlink($file);}
            }
            $engine->publish($panel['id']);
            if($maintenance){
                $maintenance->publish($panel['id']);$key='maintenance-refresh-'.$panel['id'];$command=$maintenance->refreshCommand($panel['id']);
                if($command&&!isset($children[$key])&&count($children)<(int)($config['max_workers']??2)){
                    $p=proc_open($command,[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file',$config['state'].'/worker-errors.log','a']],$pipes);if(is_resource($p))$children[$key]=$p;
                }
            }
        }
        $accounts->process();
        foreach($store->pending() as $job){
            if(($job['retry_at']??0)>time()||isset($children[$job['id']])||count($children)>=(int)($config['max_workers']??2))continue;
            if(array_key_exists('once',$args)){$engine->tick($job);continue;}
            $process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file(),__DIR__.'/job_worker.php','--config',(string)$args['config'],'--id',$job['id']],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file',$config['state'].'/worker-errors.log','a']],$pipes);
            if(is_resource($process))$children[$job['id']]=$process;
        }
        if($maintenance)foreach($maintenance->pending() as $id){
            if(isset($children[$id])||count($children)>=(int)($config['max_workers']??2))continue;
            if(array_key_exists('once',$args)){$maintenance->execute($id);continue;}
            $process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file(),dirname(__DIR__).'/maintenance/job_worker.php','--config',$config['maintenance_config'],'--lifecycle',(string)$args['config'],'--id',$id],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file',$config['state'].'/worker-errors.log','a']],$pipes);
            if(is_resource($process))$children[$id]=$process;
        }
        if(!array_key_exists('once',$args))sleep(2);
    }while(!array_key_exists('once',$args));
}catch(Throwable $e){error_log('Horus control worker stopped: '.get_class($e));exit(1);}
