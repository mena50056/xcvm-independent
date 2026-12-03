<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** MAIN-local jobs. Only data and bounded status cross the GUI connection. */
final class Center {
    public function __construct(private JobStore $store,private \Closure $target,private \Closure $backup,private \Closure $launch,private ?\Closure $applyLock=null) {}
    private static function text(array $data,string $key,int $limit=200): string {$v=$data[$key]??'';if(!is_string($v)||strlen($v)>$limit)throw new \RuntimeException('MIGRATION_REQUEST');return $v;}
    private function queue(array $job,string $action,array $input=[]): array {
        $queue=$this->store->queueLock();try{$job['state']='queued';$job['phase']=$action;$job['action']=$action;$job['input']=$input;$job['error']=null;$job['progress']=[];$job['attempts']=0;$job['launch_attempts']=1;$job['launched']=time();$this->store->save($job);
        ($this->launch)($job['scope'],$job['id']);return JobStore::public($job);}finally{flock($queue,LOCK_UN);fclose($queue);}
    }
    private function resume(array $job): array {
        if(in_array($job['state'],['queued','analyzing','planning','applying'],true)&&($job['launched']??0)<time()-15){
            try{$this->store->locked($job['scope'],$job['id'],function($current){if(!in_array($current['state'],['queued','analyzing','planning','applying'],true))return;
                $worker=fopen($this->store->root.'/worker.lock','c');chmod($this->store->root.'/worker.lock',0600);if(!flock($worker,LOCK_EX|LOCK_NB)){fclose($worker);return;}flock($worker,LOCK_UN);fclose($worker);
                $current['launched']=time();$current['launch_attempts']=($current['launch_attempts']??1)+1;if($current['launch_attempts']>12){$current['state']='failed';$current['error']='MIGRATION_WORKER_UNAVAILABLE';unset($current['input']);$this->store->save($current);return;}$this->store->save($current);($this->launch)($current['scope'],$current['id']);});}catch(\RuntimeException $e){if($e->getMessage()!=='MIGRATION_BUSY')throw $e;}
        }return $this->store->read($job['scope'],$job['id']);
    }
    public function request(string $scope,string $operation,array $data=[]): array {
        JobStore::scope($scope);
        if($operation==='features')return ['version'=>1,'profiles'=>['xtream','xtream_master','xui','xcvm','horus','custom'],'formats'=>['sql','sql.gz','zip-sql','horus-encrypted'],'max_bytes'=>SourceArchive::MAX_UPLOAD,'chunk_bytes'=>524288,'policy'=>'additive-new-ids'];
        if($operation==='list')return ['jobs'=>array_map(static fn($j)=>JobStore::public($j,false),$this->store->list($scope))];
        if($operation==='create'){if(!is_int($data['size']??null))throw new \RuntimeException('MIGRATION_REQUEST');return JobStore::public($this->store->create($scope,self::text($data,'name'),$data['size']));}
        $id=JobStore::id(self::text($data,'id'));$job=$this->store->read($scope,$id);
        if($operation==='status')return JobStore::public($this->resume($job));
        return $this->store->locked($scope,$id,function($job)use($operation,$data){
            $dir=$this->store->folder($job['scope'],$job['id']);
            if($operation==='chunk'){if(!is_int($data['offset']??null))throw new \RuntimeException('MIGRATION_REQUEST');return $this->store->append($job,$data['offset'],self::text($data,'bytes',699052),self::text($data,'sha256',64));}
            if($operation==='seal')return JobStore::public($this->store->seal($job));
            if($operation==='analyze'){
                if(!in_array($job['state'],['uploaded','review','planned','failed'],true))throw new \RuntimeException('MIGRATION_UPLOAD_STATE');
                $encoding=self::text($data,'encoding')?:'utf8';if(!in_array($encoding,['utf8','latin1'],true))throw new \RuntimeException('MIGRATION_ENCODING');
                $secret=self::text($data,'passphrase',1024);$input=['encoding'=>$encoding];if($secret!=='')$input['passphrase']=$this->store->secret($secret);unset($job['analysis'],$job['plan'],$job['result']);return $this->queue($job,'analyze',$input);
            }
            if($operation==='plan'){
                if(!isset($job['analysis'])||!in_array($job['state'],['review','planned','failed'],true))throw new \RuntimeException('MIGRATION_PLAN_REQUIRED');$profile=self::text($data,'profile');if(!in_array($profile,['xtream','xtream_master','xui','xcvm','horus','custom'],true))throw new \RuntimeException('MIGRATION_PROFILE');
                $options=$data['master_options']??[];if(!is_array($options)||$profile!=='xtream_master'&&$options)throw new \RuntimeException('MIGRATION_MASTER_POLICY');if($profile==='xtream_master'){require_once __DIR__.'/MasterAdapter.php';$options=MasterAdapter::policies($options);}$mapping=$data['mapping']??null;$links=$data['links']??[];if($mapping!==null&&!is_array($mapping)||!is_array($links))throw new \RuntimeException('MIGRATION_MAPPING');unset($job['plan']);return $this->queue($job,'plan',['profile'=>$profile,'mapping'=>$mapping,'links'=>$links,'master_options'=>$options]);
            }
            if($operation==='apply'){
                if(!in_array($job['state'],['planned','failed','succeeded'],true)||empty($job['plan']['can_apply'])||!hash_equals($job['plan']['hash'],self::text($data,'hash',64))||self::text($data,'confirmation')!=='IMPORT '.$job['id'])throw new \RuntimeException('MIGRATION_CONFIRMATION');
                if($job['state']==='succeeded')return JobStore::public($job);return $this->queue($job,'apply');
            }
            if($operation==='cancel'){
                if(in_array($job['state'],['analyzing','planning','applying','succeeded'],true))throw new \RuntimeException('MIGRATION_BUSY');$job['state']='cancelled';$job['phase']='cancelled';unset($job['input']);$this->store->save($job);return JobStore::public($job);
            }
            if($operation==='remove'){$this->store->remove($job);return ['removed'=>true];}
            throw new \RuntimeException('MIGRATION_OPERATION');
        });
    }
    private static function clear(string $dir,array $files): void {foreach($files as $name){$p=$dir.'/'.$name;if(is_link($p))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');if(is_file($p)&&!unlink($p))throw new \RuntimeException('MIGRATION_WRITE');}}
    /** Fixed CLI worker entry, not exported by the runtime service allowlist. */
    public function work(string $scope,string $id): void {
        $lock=fopen($this->store->root.'/worker.lock','c');chmod($this->store->root.'/worker.lock',0600);if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return;}
        $held=true;
        try{do{
            try{$this->process($scope,$id);}catch(\RuntimeException $e){if($e->getMessage()!=='MIGRATION_JOB')throw $e;}
            // Enqueue and coordinator shutdown share this short lock, so a queued job cannot lose its wakeup.
            $queue=$this->store->queueLock();try{$next=$this->store->pending();if(!$next){flock($lock,LOCK_UN);$held=false;}else [$scope,$id]=$next;}finally{flock($queue,LOCK_UN);fclose($queue);}
        }while($next!==null);}finally{if($held)flock($lock,LOCK_UN);fclose($lock);}
    }
    private function process(string $scope,string $id): void {
        $this->store->locked($scope,$id,function($job){
            if(!in_array($job['state'],['queued','analyzing','planning','applying'],true))return;$dir=$this->store->folder($job['scope'],$job['id']);$action=$job['action']??'';$job['attempts']++;
            if($job['attempts']>12){$job['state']='failed';$job['error']='MIGRATION_RETRY_LIMIT';unset($job['input']);$this->store->save($job);return;}
            $job['state']=match($action){'analyze'=>'analyzing','plan'=>'planning','apply'=>'applying',default=>throw new \RuntimeException('MIGRATION_OPERATION')};$this->store->save($job);$last=0;
            $progress=function(array $counts)use(&$job,&$last){if(time()-$last<1)return;$last=time();$job['progress']=$counts;$this->store->save($job);};$applyLock=null;
            try{
                if($action==='analyze'){
                    self::clear($dir,['source.sql','stage.sqlite','stage.sqlite-wal','stage.sqlite-shm','converted.sqlite','converted.sqlite-wal','converted.sqlite-shm','converted.sqlite.master-stage','converted.sqlite.master-stage-wal','converted.sqlite.master-stage-shm','converted.sqlite.master-stage.index','converted.sqlite.master-stage.index-wal','converted.sqlite.master-stage.index-shm']);
                    if(!hash_equals($job['sha256'],hash_file('sha256',$dir.'/upload.bin')))throw new \RuntimeException('MIGRATION_UPLOAD_MISMATCH');
                    $input=$job['input'];$secret=isset($input['passphrase'])?$this->store->open($input['passphrase']):'';$archive=SourceArchive::prepare($dir.'/upload.bin',$dir.'/source.sql',$secret);if($secret!=='')sodium_memzero($secret);
                    $stage=new Stage($dir.'/stage.sqlite');$counts=(new SqlDumpReader($input['encoding']))->read($dir.'/source.sql',$stage,$progress);$inventory=$stage->inventory();$target=($this->target)();$schema=$target->schema();$profile=Profiles::detect($inventory);$safe=[];
                    foreach($schema as $table=>$s){$columns=[];foreach($s['columns'] as $field=>$d)if(Profiles::allowedColumn($table,$field))$columns[$field]=['type'=>$d['type'],'required'=>!$d['nullable']&&$d['default']===null&&$field!==$s['primary']];$safe[$table]=['primary'=>$s['primary'],'columns'=>$columns];}
                    $job['analysis']=['inventory'=>$inventory,'detected'=>$profile,'mapping'=>Profiles::automatic($inventory,$schema,$profile),'targets'=>$safe,'counts'=>$counts];$job['format']=$archive['format'];$job['profile']=$profile;$job['state']='review';
                }elseif($action==='plan'){
                    self::clear($dir,['converted.sqlite','converted.sqlite-wal','converted.sqlite-shm']);$stage=new Stage($dir.'/stage.sqlite');$target=($this->target)();$input=$job['input'];$profile=$input['profile'];$mapping=$input['mapping']??Profiles::automatic($stage->inventory(),$target->schema(),$profile);
                    $job['plan']=(new Conversion($stage,$target,$dir.'/converted.sqlite'))->prepare($profile,$mapping,$input['links'],$progress,$input['master_options']??[]);$job['profile']=$profile;$job['state']='planned';
                }elseif($action==='apply'){
                    $applyLock=$this->applyLock?->__invoke();if($this->applyLock&&!is_resource($applyLock))throw new \RuntimeException('MIGRATION_BACKUP_BUSY');
                    $stage=new Stage($dir.'/stage.sqlite');$target=($this->target)();$receipt=hash('sha256',$job['scope'].':'.$job['id']);$job['result']=(new Conversion($stage,$target,$dir.'/converted.sqlite'))->apply($receipt,$job['plan'],$this->backup,$progress);$job['state']='succeeded';
                }
                $job['phase']=$job['state'];$job['error']=null;
            }catch(\Throwable $e){$job['state']='failed';$job['error']=preg_match('/^MIGRATION_[A-Z0-9_]{1,65}$/D',$e->getMessage())?$e->getMessage():'MIGRATION_JOB_FAILED';}
            finally{if(is_resource($applyLock)){flock($applyLock,LOCK_UN);fclose($applyLock);}}
            unset($job['input']);$this->store->save($job);
        },true);
    }
}
