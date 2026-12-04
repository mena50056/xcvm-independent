<?php
declare(strict_types=1);
namespace Horus\Maintenance;
require_once dirname(__DIR__).'/lifecycle/Configuration.php';
require_once dirname(__DIR__).'/lifecycle/Types.php';

/** Durable customer authorization and projections around the root maintenance coordinator. */
final class Engine {
    private \PDO $db;
    private array $config;
    public function __construct(private string $configPath,private \HorusUiRegistry $registry,private \Horus\Lifecycle\Store $lifecycle) {
        \Horus\Lifecycle\Configuration::privatePath($configPath);
        $this->config=\HorusConnectProtocol::load($configPath);
        foreach(['state','snapshots','app_root','python'] as $name)if(!is_string($this->config[$name]??null)||!str_starts_with($this->config[$name],'/')||in_array('..',explode('/',$this->config[$name]),true))throw new \RuntimeException('MAINTENANCE_CONFIGURATION');
        \Horus\Lifecycle\Configuration::privatePath($this->config['state'],true);
        $file=$this->config['state'].'/jobs.sqlite';if(is_link($file))throw new \RuntimeException('MAINTENANCE_CONFIGURATION');
        $this->db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($file,0600);
        $this->db->exec('PRAGMA journal_mode=WAL;PRAGMA synchronous=FULL;PRAGMA busy_timeout=5000;CREATE TABLE IF NOT EXISTS jobs(id TEXT PRIMARY KEY,panel TEXT NOT NULL,idem TEXT NOT NULL,digest TEXT NOT NULL,state TEXT NOT NULL,document TEXT NOT NULL,UNIQUE(panel,idem))');
    }
    public function barrier(string $panel): void {
        $q=$this->db->prepare("SELECT 1 FROM jobs WHERE panel=? AND state IN ('queued','running','recovering','needs_attention') LIMIT 1");$q->execute([$panel]);if($q->fetchColumn())throw new \RuntimeException('MAINTENANCE_BUSY');
    }
    private function authorized(array $job): void {
        if(!$this->registry->controlAccount($job['panel'],$job['actor'],$job['actor_version']))throw new \RuntimeException('ACCOUNT_OR_SUBSCRIPTION_REVOKED');
        $binding=$this->registry->controlBinding($job['panel']);if(!$binding||!hash_equals($job['main_url'],(string)$binding['main_url'])||(int)$binding['revision']!==(int)$job['binding_revision'])throw new \RuntimeException('PANEL_CHANGED');
    }
    public function accept(string $panel,array $request): void {
        if(($request['operation']??null)!=='maintenance')throw new \RuntimeException('INVALID_MAINTENANCE_REQUEST');
        if(($request['panel']??null)!==$panel||!$this->registry->controlAccount($panel,(string)($request['actor']??''),(string)($request['version']??'')))throw new \RuntimeException('ACCOUNT_OR_SUBSCRIPTION_REVOKED');
        $data=$request['data']??[];$op=$data['operation']??null;$idem=$data['idempotency_key']??'';
        if(!in_array($op,['update','restore'],true)||!is_string($idem)||!preg_match('/^[a-f0-9]{32,64}$/D',$idem))throw new \RuntimeException('INVALID_MAINTENANCE_REQUEST');
        $key=$op==='update'?'release_id':'checkpoint_id';$target=$data[$key]??'';
        if(!is_string($target)||!preg_match($op==='update'?'/^[a-f0-9]{64}$/D':'/^[a-f0-9]{32}$/D',$target)||array_diff(array_keys($data),['operation','idempotency_key',$key]))throw new \RuntimeException('INVALID_MAINTENANCE_REQUEST');
        if(!isset($this->config['panels'][$panel]))throw new \RuntimeException('MAINTENANCE_NOT_CONFIGURED');
        $binding=$this->registry->controlBinding($panel);if(!$binding)throw new \RuntimeException('CURRENT_MAIN_REQUIRED');
        $configured=$this->config['panels'][$panel]['main']['host']??'';if(parse_url($binding['main_url'],PHP_URL_HOST)!==$configured)throw new \RuntimeException('PANEL_CHANGED');
        $digest=hash('sha256',\HorusConnectProtocol::json([$panel,$request['actor'],$request['version'],$op,$target]));
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            $q=$this->db->prepare('SELECT digest FROM jobs WHERE panel=? AND idem=?');$q->execute([$panel,$idem]);$old=$q->fetchColumn();
            if($old!==false){if(!hash_equals($old,$digest))throw new \RuntimeException('IDEMPOTENCY_CONFLICT');$this->db->exec('COMMIT');$this->publish($panel,['id'=>$request['id'],'idempotency_key'=>$idem,'error'=>null]);return;}
            $this->lifecycle->confirmRequestPassword($request,$this->registry);
            $this->barrier($panel);
            foreach($this->lifecycle->pending(true) as $pending)if($pending['panel']===$panel)throw new \RuntimeException('BUSY');
            $job=['id'=>\Horus\Lifecycle\Types::id($request['id']),'panel'=>$panel,'actor'=>$request['actor'],'actor_version'=>$request['version'],'operation'=>$op,$key=>$target,'idempotency_key'=>$idem,'state'=>'queued','phase'=>'verifying','created'=>time(),'updated_at'=>time(),'main_url'=>$binding['main_url'],'binding_revision'=>$binding['revision']];
            $q=$this->db->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?)');$q->execute([$job['id'],$panel,$idem,$digest,'queued',\HorusConnectProtocol::json($job)]);$this->db->exec('COMMIT');
        }catch(\Throwable $e){try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $e;}
        $this->publish($panel,['id'=>$request['id'],'idempotency_key'=>$idem,'error'=>null]);
    }
    public function pending(): array {
        $out=[];foreach($this->db->query("SELECT document FROM jobs WHERE state IN ('queued','running','recovering') ORDER BY rowid")->fetchAll(\PDO::FETCH_COLUMN) as $raw){$j=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(($j['retry_at']??0)<=time())$out[]=$j['id'];}return $out;
    }
    public function refreshCommand(string $panel): ?array {
        if(!isset($this->config['panels'][$panel]))return null;$path=$this->config['state'].'/views/'.$panel.'.json';
        if(is_file($path)&&filemtime($path)>time()-30)return null;
        return [$this->config['python'],$this->config['app_root'].'/deployment/maintenance_coordinator.py','--config',$this->configPath,'refresh','--panel',$panel];
    }
    private function job(string $id): array {$q=$this->db->prepare('SELECT document FROM jobs WHERE id=?');$q->execute([\Horus\Lifecycle\Types::id($id)]);$v=$q->fetchColumn();if(!$v)throw new \RuntimeException('JOB_NOT_FOUND');return json_decode($v,true,32,JSON_THROW_ON_ERROR);}
    private function save(array $job): void {$q=$this->db->prepare('UPDATE jobs SET state=?,document=? WHERE id=?');$q->execute([$job['state'],\HorusConnectProtocol::json($job),$job['id']]);}
    public function execute(string $id): void {
        $job=$this->job($id);$lock=fopen($this->config['state'].'/job-'.$id.'.lock','c');chmod($this->config['state'].'/job-'.$id.'.lock',0600);if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))return;
        try{
            if(!in_array($job['state'],['queued','running','recovering'],true))return;if($job['state']==='queued')$this->authorized($job);
            $job['state']='running';$this->save($job);$this->publish($job['panel']);
            $path=$this->config['state'].'/request-'.$id.'.json';\HorusConnectProtocol::write($path,$job);
            $command=[$this->config['python'],$this->config['app_root'].'/deployment/maintenance_coordinator.py','--config',$this->configPath,'run','--request',$path];
            $p=proc_open($command,[0=>['file','/dev/null','r'],1=>['file',$this->config['state'].'/coordinator.log','a'],2=>['file',$this->config['state'].'/coordinator.log','a']],$pipes);
            if(!is_resource($p)||proc_close($p)!==0){$result=$this->result($job);if(!$result||!in_array($result['state']??'', ['failed','recovering','needs_attention'],true))throw new \RuntimeException('MAINTENANCE_WORKER_FAILED');}
            $result=$this->result($job);if(!$result||!in_array($result['state']??'', ['succeeded','failed','recovering','needs_attention'],true))throw new \RuntimeException('MAINTENANCE_WORKER_FAILED');
            $job=array_replace($job,$this->projection($result));$this->save($job);
        }catch(\Throwable $e){$job['state']='failed';$job['phase']='failed';$safe=['ACCOUNT_OR_SUBSCRIPTION_REVOKED','PANEL_CHANGED','MAINTENANCE_WORKER_FAILED'];$job['error']=in_array($e->getMessage(),$safe,true)?$e->getMessage():'MAINTENANCE_WORKER_FAILED';$this->save($job);}
        finally{$this->publish($job['panel']);flock($lock,LOCK_UN);fclose($lock);}
    }
    private function result(array $job): ?array {$path=$this->config['state'].'/runs/'.$job['id'].'.json';if(!is_file($path)||is_link($path))return null;$value=\HorusConnectProtocol::load($path);return ($value['id']??null)===$job['id']&&($value['panel']??null)===$job['panel']?$value:null;}
    private function projection(array $value): array {
        $out=array_intersect_key($value,array_flip(['id','operation','state','phase','created','updated_at','error','rollback','release_id','checkpoint_id','request_id','retry_at']));
        if(isset($value['backup']))$out['backup']=['location'=>'main','verified'=>($value['backup']['verified']??false)===true];
        if(isset($value['progress']))$out['progress']=['completed'=>max(0,min(1000,(int)($value['progress']['completed']??0))),'total'=>max(1,min(1000,(int)($value['progress']['total']??1)))];
        return $out;
    }
    private function view(string $panel): array {
        $path=$this->config['state'].'/views/'.$panel.'.json';$v=is_file($path)&&!is_link($path)?\HorusConnectProtocol::load($path):[];
        return array_intersect_key($v,array_flip(['enabled','paired','current','release','checkpoints','error']));
    }
    public function publish(string $panel,?array $last=null): void {
        $out=$this->view($panel)+['enabled'=>isset($this->config['panels'][$panel]),'paired'=>(bool)$this->registry->controlBinding($panel),'current'=>['main'=>null,'ui'=>null,'nodes'=>[]],'release'=>null,'checkpoints'=>[]];
        $q=$this->db->prepare('SELECT document FROM jobs WHERE panel=? ORDER BY rowid DESC LIMIT 12');$q->execute([$panel]);$out['history']=[];$out['job']=null;
        foreach($q->fetchAll(\PDO::FETCH_COLUMN) as $raw){$j=json_decode($raw,true,32,JSON_THROW_ON_ERROR);$j=array_replace($j,$this->result($j)??[]);$safe=$this->projection($j);$out['job']??=$safe;$out['history'][]=$safe;}
        $directory=rtrim($this->config['snapshots'],'/').'/'.$panel;if(!is_dir($directory)||is_link($directory))return;$dest=$directory.'/maintenance-status.json';
        if($last)$out['last_request']=$last;elseif(is_file($dest)&&!is_link($dest)){try{$previous=\HorusConnectProtocol::load($dest);if(isset($previous['last_request']))$out['last_request']=array_intersect_key($previous['last_request'],array_flip(['id','idempotency_key','error']));}catch(\Throwable){}}
        $owner=stat($directory);$temp=$directory.'/.maintenance-'.bin2hex(random_bytes(8));$f=fopen($temp,'x');chmod($temp,0600);
        try{fwrite($f,\HorusConnectProtocol::json($out));fflush($f);fsync($f);chown($temp,$owner['uid']);chgrp($temp,$owner['gid']);fclose($f);$f=null;rename($temp,$dest);}finally{if(is_resource($f))fclose($f);if(is_file($temp))unlink($temp);}
    }
}
