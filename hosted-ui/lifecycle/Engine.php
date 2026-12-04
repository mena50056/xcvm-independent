<?php
declare(strict_types=1);
namespace Horus\Lifecycle;
require_once __DIR__.'/Store.php';require_once __DIR__.'/Driver.php';require_once __DIR__.'/RemoteFailure.php';

/** One worker lock protects planning, confirmation and activation across tenants. */
final class Engine {
    public function __construct(private Store $store,private \HorusUiRegistry $registry,private Driver $driver,private array $policy,private string $snapshots) {}
    private function panel(string $id): array {foreach($this->registry->listing() as $p)if($p['id']===$id)return $p;throw new \RuntimeException('PANEL_NOT_FOUND');}
    private function actor(array $job): void {if(!$this->registry->controlAccount($job['panel'],$job['actor'],$job['actor_version']))throw new \RuntimeException('ACCOUNT_OR_SUBSCRIPTION_REVOKED');}
    private function finish(array &$job,array $result): void {
        $this->store->bind($job['panel'],['ip'=>$job['ip'],'fingerprint'=>$job['fingerprint'],'instance'=>$result['instance'],'main_url'=>$result['main_url']]);
        $job['main_url']=$result['main_url'];$job['backup']=$result['backup']??null;$job['rollback']=$result['rollback']??false;
        if(isset($result['credentials']))$job['credentials_sealed']=base64_encode(sodium_crypto_box_seal(\HorusConnectProtocol::json($result['credentials']),base64_decode($job['result_key'],true)));
        $job['state']='succeeded';$job['phase']='succeeded';unset($job['ssh_secret'],$job['pending_result']);
    }
    private function reserve(string $panel,string $ip): void {
        $this->store->reserve($panel,$ip);
        foreach($this->registry->listing() as $p)if($p['id']!==$panel&&parse_url($p['main_url']??'',PHP_URL_HOST)===$ip)throw new \RuntimeException('SERVER_ALREADY_ASSIGNED');
        foreach($this->store->pending(true) as $j)if($j['panel']!==$panel&&$j['ip']===$ip&&($j['state']!=='awaiting_confirmation'||$j['expires']>=time()))throw new \RuntimeException('SERVER_ALREADY_ASSIGNED');
    }
    public function request(string $panel,array $request): void {
        if(($request['panel']??null)!==$panel||!$this->registry->controlAccount($panel,(string)($request['actor']??''),(string)($request['version']??'')))throw new \RuntimeException('ACCOUNT_OR_SUBSCRIPTION_REVOKED');
        if(!$this->store->once($request['id']))return;
        $op=$request['operation']??'';$data=$request['data']??[];$latest=$this->store->latest($panel);
        if(!is_array($data))throw new \InvalidArgumentException('INVALID_REQUEST');
        if($op==='prepare'){
            if($latest&&in_array($latest['state'],['queued','running','recovering','needs_attention'],true))throw new \RuntimeException('BUSY');
            if($latest&&$latest['state']==='awaiting_confirmation'){$latest['state']='cancelled';$latest['phase']='cancelled';unset($latest['ssh_secret']);$this->store->save($latest);}
            $target=Types::target($data,$this->policy);$this->reserve($panel,$target['ip']);$p=$this->panel($panel);
            if($target['action']==='reinstall'&&parse_url($p['main_url']??'',PHP_URL_HOST)!==$target['ip'])throw new \RuntimeException('CURRENT_MAIN_REQUIRED');
            $password=$data['ssh_password']??'';
            if(!is_string($password)||strlen($password)<1||strlen($password)>1024||str_contains($password,"\0"))throw new \InvalidArgumentException('SSH_AUTHENTICATION');
            $resultKey=base64_decode($request['result_key']??'',true);if($resultKey===false||strlen($resultKey)!==32)throw new \RuntimeException('INVALID_CLIENT_KEY');
            $binding=$this->store->binding($panel);
            $job=$target+['id'=>$request['id'],'panel'=>$panel,'actor'=>$request['actor'],'actor_version'=>$request['version'],'result_key'=>$request['result_key'],'ssh_secret'=>$this->store->seal($password),'state'=>'queued','phase'=>'preflight','created'=>time(),'expires'=>time()+3600,'revision'=>(int)$p['revision'],'known_fingerprint'=>$binding&&$binding['ip']===$target['ip']?$binding['fingerprint']:null];
            sodium_memzero($password);$this->store->save($job);$this->publish($panel,'');return;
        }
        $jobId=Types::id($data['id']??null);$jobLock=fopen($this->store->directory.'/job-'.$jobId.'.lock','c');chmod($this->store->directory.'/job-'.$jobId.'.lock',0600);
        if(!$jobLock||!flock($jobLock,LOCK_EX|LOCK_NB))throw new \RuntimeException('BUSY');
        // Held until this request returns, excluding a concurrent job transition.
        $job=$this->store->job($jobId);
        if($job['panel']!==$panel||$job['actor']!==$request['actor']||$op!=='ack'&&$job['actor_version']!==$request['version'])throw new \RuntimeException('JOB_NOT_FOUND');
        if($op==='ack'){unset($job['credentials_sealed']);$this->store->save($job);$this->publish($panel,'');return;}
        if($op==='cancel'){
            if(!in_array($job['state'],['queued','awaiting_confirmation'],true)||!in_array($job['phase'],['preflight','host_key','plan','inspect'],true))throw new \RuntimeException('BUSY');
            $job['state']='cancelled';$job['phase']='cancelled';unset($job['ssh_secret']);$this->store->save($job);$this->publish($panel,'');return;
        }
        if($op!=='confirm'||$job['state']!=='awaiting_confirmation'||$job['expires']<time())throw new \RuntimeException('PLAN_EXPIRED');
        if(empty($data['trust'])||!hash_equals(Types::confirmation($job),(string)($data['confirmation']??''))||!hash_equals($job['fingerprint'],(string)($data['fingerprint']??'')))throw new \RuntimeException('CONFIRMATION_REQUIRED');
        if((int)$this->panel($panel)['revision']!==$job['revision'])throw new \RuntimeException('PANEL_CHANGED');
        $this->store->confirmRequestPassword($request,$this->registry);
        $job['state']='queued';$job['phase']=!empty($job['needs_host_confirmation'])?'inspect':'installing';$job['needs_host_confirmation']=false;$this->store->save($job);$this->publish($panel,'');
    }
    public function tick(array $job): void {
        $password='';
        try{
            $this->actor($job);$this->reserve($job['panel'],$job['ip']);
            if($job['phase']==='binding'&&isset($job['pending_result'])){
                $result=json_decode($this->store->open($job['pending_result']),true,24,JSON_THROW_ON_ERROR);$this->driver->activate($job,$result);$this->finish($job,$result);$this->store->save($job);$this->publish($job['panel']);return;
            }
            if($job['expires']<time()&&in_array($job['phase'],['preflight','inspect'],true))throw new \RuntimeException('PLAN_EXPIRED');
            if((int)$this->panel($job['panel'])['revision']!==$job['revision'])throw new \RuntimeException('PANEL_CHANGED');
            if($job['phase']==='preflight'){
                $job['fingerprint']=$this->driver->fingerprint($job);
                if(empty($job['known_fingerprint'])||!hash_equals($job['known_fingerprint'],$job['fingerprint'])){
                    $job['state']='awaiting_confirmation';$job['phase']='host_key';$job['needs_host_confirmation']=true;$job['fingerprint_changed']=!empty($job['known_fingerprint']);if($job['fingerprint_changed'])$job['previous_fingerprint']=$job['known_fingerprint'];$job['plan']=['summary'=>'لم تُرسل كلمة مرور SSH بعد. طابق البصمة مع سيرفرك ثم أكمل الفحص.'];
                    $this->store->save($job);$this->publish($job['panel']);return;
                }
                $job['phase']='inspect';
            }
            $password=$this->store->open($job['ssh_secret']);
            if($job['phase']==='inspect'){
                $job['plan']=$this->driver->inspect($job,$password);$job['state']='awaiting_confirmation';$job['phase']='plan';
                $owner=$job['plan']['owner']??null;
                if($owner&&(($owner['panel']??null)!==$job['panel']||($owner['origin']??null)!==$this->panel($job['panel'])['origin']))throw new \RuntimeException('SERVER_ALREADY_ASSIGNED');
                if($job['action']==='reinstall'){
                    $current=$this->registry->controlBinding($job['panel']);
                    if(!$current||parse_url($current['main_url'],PHP_URL_HOST)!==$job['ip']||empty($job['plan']['instance']))throw new \RuntimeException('CURRENT_MAIN_REQUIRED');
                }
                $this->store->save($job);$this->publish($job['panel']);return;
            }
            $job['state']='running';$job['phase']='installing';$this->store->save($job);$this->publish($job['panel']);
            $lastCheckpoint=0;$checkpoint=function(string $phase)use(&$job,&$lastCheckpoint):void{if($job['phase']===$phase&&time()-$lastCheckpoint<15)return;$this->actor($job);$lastCheckpoint=time();$job['phase']=$phase;$this->store->save($job);$this->publish($job['panel']);};
            $result=$this->driver->execute($job,$password,$checkpoint);
            $this->actor($job);if((int)$this->panel($job['panel'])['revision']!==$job['revision'])throw new \RuntimeException('PANEL_CHANGED');
            $job['phase']='binding';$job['pending_result']=$this->store->seal(\HorusConnectProtocol::json($result));$this->store->save($job);$this->publish($job['panel']);
            $this->driver->activate($job,$result);
            $this->finish($job,$result);
        }catch(\Throwable $e){
            $allowed=['ACCOUNT_OR_SUBSCRIPTION_REVOKED','PANEL_CHANGED','PLAN_EXPIRED','SERVER_ALREADY_ASSIGNED','SSH_CONNECTION','SSH_FINGERPRINT','SSH_AUTHENTICATION','FRESH_SERVER_REQUIRED','CURRENT_MAIN_REQUIRED','CURRENT_MAIN_VERSION_REQUIRED','OS_UNSUPPORTED','BACKUP_FAILED','INSTALLER_FAILED','PACKAGE_UNAVAILABLE','MAIN_HEALTH_FAILED','DEDICATED_SERVER_REQUIRED'];
            $allowed[]='BUSY';if(isset($job['pending_result'])&&!in_array($e->getMessage(),['ACCOUNT_OR_SUBSCRIPTION_REVOKED','PANEL_CHANGED','SERVER_ALREADY_ASSIGNED'],true)){$job['state']='recovering';$job['phase']='binding';$job['retry_at']=time()+15;$this->store->save($job);$this->publish($job['panel']);return;}
            if($e->getMessage()==='SSH_CONNECTION'&&$job['state']==='running'){$job['state']='recovering';$job['phase']='recovering';$job['retry_at']=time()+15;$this->store->save($job);$this->publish($job['panel']);return;}
            $job['state']='failed';$job['phase']='failed';$job['error']=in_array($e->getMessage(),$allowed,true)?$e->getMessage():'INSTALLER_FAILED';
            if($e instanceof RemoteFailure){$job['rollback']=$e->restored;if($e->attention){$job['state']='needs_attention';$job['phase']='needs_attention';}}
            unset($job['ssh_secret'],$job['pending_result']);
            error_log('Horus lifecycle '.json_encode(['id'=>$job['id'],'panel'=>$job['panel'],'error'=>$job['error']]));
        }finally{if($password!=='')sodium_memzero($password);}
        $this->store->save($job);$this->publish($job['panel']);
    }
    public function publish(string $panel,?string $error=null,?string $requestId=null): void {
        $state=rtrim($this->snapshots,'/').'/'.$panel;$job=$this->store->latest($panel);$p=$this->panel($panel);$out=['ready'=>(bool)$p['main_url'],'main_url'=>$p['main_url'],'job'=>$job?Types::projection($job):null,'history'=>$this->store->history($panel)];
        if($job&&$job['state']==='awaiting_confirmation'&&$job['expires']<time()){$job['state']='cancelled';$job['phase']='cancelled';$job['error']='PLAN_EXPIRED';unset($job['ssh_secret']);$this->store->save($job);$out['job']=Types::projection($job);}
        $previous=[];if(is_file($state.'/control-status.json')&&!is_link($state.'/control-status.json')){try{$previous=json_decode((string)file_get_contents($state.'/control-status.json',false,null,0,262144),true,16,JSON_THROW_ON_ERROR);}catch(\Throwable){}}
        if($error===null&&is_array($previous)&&is_string($previous['error']??null)&&preg_match('/^[A-Z0-9_]{1,80}$/D',$previous['error']))$out['error']=$previous['error'];
        if($requestId!==null)$out['last_request']=['id'=>Types::id($requestId),'error'=>$error?:null];elseif(is_array($previous['last_request']??null)&&preg_match('/^[a-f0-9]{32}$/D',$previous['last_request']['id']??''))$out['last_request']=array_intersect_key($previous['last_request'],array_flip(['id','error']));
        if($error)$out['error']=$error;if(!empty($job['credentials_sealed']))$out['credentials_sealed']=$job['credentials_sealed'];
        $body=\HorusConnectProtocol::json($out);$owner=stat($state);$path=$state.'/control-status.json';if(is_file($path)&&!is_link($path)&&filesize($path)===strlen($body)&&file_get_contents($path,false,null,0,262144)===$body)return;$tmp=$state.'/.control-'.bin2hex(random_bytes(8));$f=fopen($tmp,'x');chmod($tmp,0600);
        try{fwrite($f,$body);fflush($f);fsync($f);chown($tmp,$owner['uid']);chgrp($tmp,$owner['gid']);fclose($f);$f=null;if(!rename($tmp,$path))throw new \RuntimeException('CONTROL_STATUS');}
        finally{if(is_resource($f))fclose($f);if(is_file($tmp))unlink($tmp);}
    }
}
