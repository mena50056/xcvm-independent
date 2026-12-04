<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Store.php';
require_once __DIR__.'/Operations.php';
require_once dirname(__DIR__).'/server/RegistryStore.php';

interface PoolDriver {public function prepare(string $panel): void;public function activate(string $panel): void;}
final class SystemPoolDriver implements PoolDriver {
    public function __construct(private array $config) {}
    private function run(string $panel,string $mode): void {
        $args=['/usr/bin/timeout','--signal=TERM','--kill-after=5','90',$this->config['python'],$this->config['app_root'].'/deployment/manager_pool.py','--config',$this->config['state'].'/config.json','--panel',$panel,'--mode',$mode];
        $p=proc_open($args,[0=>['file','/dev/null','r'],1=>['file',$this->config['state'].'/pool-worker.log','a'],2=>['file',$this->config['state'].'/pool-worker.log','a']],$pipes);
        if(!is_resource($p)||proc_close($p)!==0)throw new \RuntimeException('POOL_CONFIGURATION_FAILED');
    }
    public function prepare(string $panel): void {$this->run($panel,'prepare');}
    public function activate(string $panel): void {$this->run($panel,'activate');}
}

final class Engine {
    private string $snapshotHash='';
    private array $detailRevisions=[];
    private ?Operations $operations=null;
    private int $operationsErrorAt=0;
    public function __construct(private Store $store,private \HorusUiRegistry $registry,private PoolDriver $pools,private array $config) {}
    private function actor(array $job): void {$a=Common::read($this->config['web_state'].'/owner.json',8192);if(empty($a['enabled'])||!hash_equals($a['username'],(string)($job['actor']??''))||!hash_equals($a['version'],(string)($job['version']??'')))throw new \RuntimeException('OWNER_SESSION_CHANGED');}
    private function idle(string $panel): void {
        $pointer=$this->config['lifecycle_state'].'/maintenance-state.json';
        if(file_exists($pointer)){
            $info=lstat($pointer);if(is_link($pointer)||!$info||$info['uid']!==0||($info['mode']&0022))throw new \RuntimeException('CUSTOMER_SETUP_UNAVAILABLE');
            $ledger=\HorusConnectProtocol::load($pointer);$state=$ledger['state']??'';
            if(!is_string($state)||!preg_match('~^/[A-Za-z0-9_./-]+$~D',$state)||in_array('..',explode('/',$state),true)||is_link($state)||fileowner($state)!==0||(fileperms($state)&0077))throw new \RuntimeException('CUSTOMER_SETUP_UNAVAILABLE');
            if(is_file($state.'/jobs.sqlite')){$maintenance=new \PDO('sqlite:'.$state.'/jobs.sqlite',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::SQLITE_ATTR_OPEN_FLAGS=>\PDO::SQLITE_OPEN_READONLY]);$check=$maintenance->prepare("SELECT 1 FROM jobs WHERE panel=? AND state IN ('queued','running','recovering','needs_attention') LIMIT 1");$check->execute([$panel]);if($check->fetchColumn())throw new \RuntimeException('CUSTOMER_SETUP_BUSY');}
        }
        $path=$this->config['lifecycle_state'].'/jobs.sqlite';if(!is_file($path))throw new \RuntimeException('CUSTOMER_SETUP_UNAVAILABLE');
        $db=new \PDO('sqlite:'.$path,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::SQLITE_ATTR_OPEN_FLAGS=>\PDO::SQLITE_OPEN_READONLY]);$q=$db->prepare("SELECT 1 FROM jobs WHERE panel=? AND state IN ('queued','running','recovering','awaiting_confirmation','needs_attention') LIMIT 1");$q->execute([$panel]);if($q->fetchColumn())throw new \RuntimeException('CUSTOMER_SETUP_BUSY');
    }
    public function tick(array $job): void {
        try{
            $this->actor($job);$op=$job['operation'];$data=$job['data']??[];if(!is_array($data))throw new \RuntimeException('INVALID_REQUEST');unset($data['origin']);if($op==='create')$data['origin']=$this->config['origin'];
            if(in_array($op,['ack','retry'],true)){
                $old=$this->store->job(Common::id($data['job_id']??null));
                $job['panel']=$old['panel']??($old['data']['panel']??null);
                if($op==='ack'){
                    if($old['state']!=='succeeded'||!in_array($old['operation'],['create','reset'],true))throw new \RuntimeException('INVALID_REQUEST');
                    $this->registry->managerAcknowledge($old['id']);unset($old['credentials_sealed']);$old['acknowledged']=true;$this->store->save($old);$this->publishJob($old);
                }else{
                    if($old['state']!=='needs_attention')throw new \RuntimeException('INVALID_REQUEST');
                    $old['state']='queued';$old['version']=$job['version'];$old['result_key']=$job['result_key'];unset($old['error']);$this->store->save($old);$this->publishJob($old);
                    $job['retry_job']=$old['id'];
                }
            }elseif(in_array($op,['monitor_policy','monitor_ack'],true)){
                (new MonitorStore($this->config['state']??$this->store->directory))->action($job['id'],$op,$data,$job['actor']);
            }else{
                $panel=$data['panel']??null;if(!is_string($panel)||!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$panel))throw new \RuntimeException('INVALID_PANEL_ID');$job['panel']=$panel;
                if(!in_array($op,['create','renew','period','suspend','activate','reset','customer'],true))throw new \RuntimeException('INVALID_OPERATION');
                $this->idle($panel);$job['state']='running';$job['phase']='preparing';$this->store->save($job);$this->publishJob($job);
                $resultKey=base64_decode($job['result_key']??'',true);if($resultKey===false||strlen($resultKey)!==32)throw new \RuntimeException('INVALID_REQUEST');
                if($op==='create'){
                    if(!is_int($data['days']??null)||$data['days']<1||$data['days']>3650)throw new \RuntimeException('SUBSCRIPTION_DAYS_1_TO_3650');
                    if(!preg_match('/^[A-Za-z0-9_.@-]{1,80}$/D',(string)($data['username']??'admin')))throw new \RuntimeException('INVALID_USERNAME');
                    foreach(['customer'=>240,'contact'=>320,'notes'=>4000] as $field=>$limit)if(!is_string($data[$field]??'')||strlen($data[$field]??'')>$limit)throw new \RuntimeException('INVALID_CUSTOMER');
                    foreach($this->registry->listing() as $p)if($p['id']===$panel&&empty($job['registry_applied'])){
                        // Registry receipts distinguish this job's partial creation from another panel.
                        $receipt=$this->registry->managerApply($job['id'],$op,$panel,$data,$job['actor']);$job['registry_applied']=true;
                    }
                    $this->pools->prepare($panel);
                }
                $backup=$this->store->directory.'/backups';Common::directory($backup);$file=$backup.'/'.$job['id'].'.sqlite';if(!is_file($file))$this->registry->backup($file);
                // Only the trusted root configuration determines the hosting origin.
                $this->actor($job);
                $result=$this->registry->managerApply($job['id'],$op,$panel,$data,$job['actor']);$job['registry_applied']=true;$job['phase']='publishing';$this->store->save($job);$this->publishJob($job);
                $user='horusui_'.strtolower($panel);$owner=function_exists('posix_getpwnam')&&posix_getpwnam($user)?$user:null;
                $this->registry->export($panel,$this->config['snapshots'],$owner);
                if($op==='create')$this->pools->activate($panel);
                if(isset($result['credentials']))$job['credentials_sealed']=base64_encode(sodium_crypto_box_seal(\HorusConnectProtocol::json($result['credentials']),$resultKey));
            }
            $job['state']='succeeded';$job['phase']='succeeded';unset($job['error']);
        }catch(\Throwable $e){
            $safe=['INVALID_REQUEST','INVALID_OPERATION','INVALID_PANEL_ID','INVALID_CUSTOMER','PANEL_EXISTS','PANEL_NOT_FOUND','PANEL_CHANGED','SUBSCRIPTION_DAYS_1_TO_3650','INVALID_USERNAME','OWNER_SESSION_CHANGED','IDEMPOTENCY_CONFLICT','CUSTOMER_SETUP_BUSY','CUSTOMER_SETUP_UNAVAILABLE','POOL_CONFIGURATION_FAILED','INVALID_MONITOR_POLICY','MONITOR_POLICY_CHANGED','MONITOR_ALERT_CHANGED'];$job['error']=in_array($e->getMessage(),$safe,true)?$e->getMessage():'MANAGER_OPERATION_FAILED';$job['state']=!empty($job['registry_applied'])?'needs_attention':'failed';$job['phase']=$job['state'];
            error_log('Horus manager '.json_encode(['id'=>$job['id'],'error'=>$job['error']]));
        }
        $this->store->save($job);$this->publish();
    }
    public function publishJob(array $job): void {
        $path=$this->config['web_state'].'/result-'.Common::id($job['id']).'.json';$body=\HorusConnectProtocol::json(Store::projection($job));$owner=stat($this->config['web_state']);
        if(is_file($path)&&!is_link($path)){clearstatcache(true,$path);$s=lstat($path);if($s['uid']===$owner['uid']&&($s['mode']&0077)===0&&$s['size']===strlen($body)&&file_get_contents($path,false,null,0,65536)===$body)return;}
        Common::write($path,Store::projection($job),$owner);
    }
    public function publish(): void {
        $recent=$this->store->recent();$jobs=$recent;foreach($jobs as &$job)unset($job['credentials_sealed']);unset($job);
        $panels=$this->registry->managerListing();$owner=stat($this->config['web_state']);
        foreach($panels as $p){if(!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$p['id']))throw new \RuntimeException('INVALID_PANEL_ID');if(($this->detailRevisions[$p['id']]??null)!==$p['revision']){Common::write($this->config['web_state'].'/panel-'.$p['id'].'.json',$this->registry->managerDetail($p['id']),$owner);$this->detailRevisions[$p['id']]=$p['revision'];}}
        $out=['panels'=>$panels,'audit'=>$this->registry->managerAudit(),'jobs'=>$jobs,'worker_ready'=>true];$hash=hash('sha256',\HorusConnectProtocol::json($out));
        if($hash!==$this->snapshotHash){Common::write($this->config['web_state'].'/snapshot.json',$out+['updated_at'=>time()],$owner);$this->snapshotHash=$hash;}
        Common::write($this->config['web_state'].'/heartbeat.json',['heartbeat'=>time()],$owner);
        try{$this->operations??=new Operations(new MonitorStore($this->config['state']??$this->store->directory),$this->config);$this->operations->publish($this->registry->monitorListing());}
        catch(\Throwable $error){
            $this->operations=null;if(time()-$this->operationsErrorAt>=60){error_log('Horus operations projection unavailable: '.get_class($error));$this->operationsErrorAt=time();}
            try{Common::write($this->config['web_state'].'/operations.json',['ready'=>false,'error'=>'OPERATIONS_UNAVAILABLE','generated_at'=>time()],$owner,false);}catch(\Throwable){}
        }
        // Republish durable terminal results after restart, and only expose
        // completion after the overview and detail projections are up to date.
        foreach($recent as $job)$this->publishJob($job);
    }
}
