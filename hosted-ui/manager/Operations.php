<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/MonitorStore.php';

/** Publishes a bounded overview plus on-demand per-client projections. No network calls. */
final class Operations {
    private array $hashes=[];
    public function __construct(private MonitorStore $store,private array $config) {}
    private function lifecycle(int $now): array {
        $file=$this->config['lifecycle_state'].'/jobs.sqlite';if(!is_file($file)||is_link($file))return [];
        try{$db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::SQLITE_ATTR_OPEN_FLAGS=>\PDO::SQLITE_OPEN_READONLY]);$db->exec('PRAGMA busy_timeout=1000');$rows=$db->query('SELECT j.panel,j.document FROM jobs j JOIN(SELECT panel,MAX(rowid) AS latest FROM jobs GROUP BY panel) x ON j.rowid=x.latest');$out=[];
            foreach($rows as $row){if(strlen($row['document'])>262144)continue;$j=json_decode($row['document'],true,24,JSON_THROW_ON_ERROR);$value=[];
                foreach(['id','action','state','phase','error'] as $key)if(is_string($j[$key]??null)&&preg_match('/^[a-zA-Z0-9_]{1,80}$/D',$j[$key]))$value[$key]=$j[$key];
                foreach(['created','updated','expires','retry_at'] as $key)if(is_int($j[$key]??null))$value[$key]=$j[$key];
                if(filter_var($j['ip']??'',FILTER_VALIDATE_IP))$value['ip']=$j['ip'];if(is_bool($j['rollback']??null))$value['rollback']=$j['rollback'];if(($value['state']??'')==='awaiting_confirmation'&&($value['expires']??0)<$now){$value['state']='cancelled';$value['phase']='cancelled';$value['error']='PLAN_EXPIRED';}$out[$row['panel']]=$value;
            }return $out;
        }catch(\Throwable){return [];}
    }
    public function publish(array $panels,?int $now=null): array {
        $now??=time();$policy=$this->store->policy();$samples=$this->store->samples();$jobs=$this->lifecycle($now);$generation=$this->store->generation();$heartbeat=$this->store->lastHeartbeat();$workerStale=$policy['enabled']&&($heartbeat<$now-20||$heartbeat>$now+30);$conditions=[];$details=[];$flags=[];$counts=['total'=>count($panels),'online'=>0,'attention'=>0,'setup'=>0,'unknown'=>0];$owner=stat($this->config['web_state']);
        $condition=static function(string $panel,string $kind,string $signature,string $severity,int $observed)use(&$conditions):void{$conditions[]=['panel'=>$panel,'kind'=>$kind,'signature'=>$signature,'severity'=>$severity,'observed'=>$observed];};
        if($workerStale)$condition('*','worker_stale','worker','critical',$heartbeat);
        foreach($panels as $p){
            $id=$p['id'];if(!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$id))continue;$sample=$samples[$id]??null;if($sample&&$sample['binding']!==$p['connection_version'])$sample=null;
            $checked=$sample['checked']??null;$value=$sample['value']??[];$generationMatches=($value['generation']??0)===$generation;$stale=!$generationMatches||$workerStale||$checked===null||$checked>$now+30||$checked<$now-max(120,2*$policy['interval_seconds']+$policy['timeout_seconds']);$fresh=!$stale&&$policy['enabled'];
            $days=(int)ceil(((int)$p['expires']-$now)/86400);$subscription=['status'=>!$p['enabled']?'suspended':($p['expires']<=$now?'expired':'active'),'expires'=>(int)$p['expires'],'days'=>$days];
            $main=$value['main']??['status'=>$p['main_url']?'unknown':'not_paired','reason'=>null,'last_success'=>null,'failures'=>0,'latency_ms'=>null];$gui=$value['gui']??['status'=>'unknown','reason'=>null,'last_success'=>null,'failures'=>0,'latency_ms'=>null];
            foreach(['main','gui'] as $part){$data=&$$part;$raw=$data['status'];if(!$policy['enabled'])$data['status']='paused';elseif($stale&&$raw!=='not_paired')$data['status']='unknown';elseif($raw==='error')$data['status']=$data['failures']>=$policy['failure_threshold']?'offline':'retrying';unset($data);}
            $backup=$value['backup']??['state'=>'unknown','timestamp'=>null,'last_run_at'=>null,'observed_at'=>null];$backup['stale']=$backup['timestamp']!==null&&$backup['timestamp']<$now-$policy['backup_max_hours']*3600;$backup['current']=$fresh&&$main['status']==='online'&&!empty($backup['available']);
            $job=$jobs[$id]??null;$jobActive=$job&&in_array($job['state']??'', ['queued','running','recovering','awaiting_confirmation','needs_attention'],true);
            if($p['expires']<=$now)$condition($id,'subscription_expired',(string)$p['expires'],'critical',(int)$p['expires']);
            elseif($p['enabled']){foreach(array_reverse($policy['subscription_days']) as $threshold)if($days<=$threshold){$condition($id,'subscription_expiring',$p['expires'].':'.$threshold,$threshold<=1?'critical':'warning',(int)$p['expires']);break;}}
            if($policy['enabled']&&$generationMatches){
                foreach(['main','gui'] as $part){$data=$value[$part]??[];if(($data['status']??'')==='error'&&($data['failures']??0)>=$policy['failure_threshold'])$condition($id,$part.'_unreachable',$p['connection_version'],'critical',(int)$checked);}
                if(isset($value['health']['disk_free_percent'])&&$value['health']['disk_free_percent']<$policy['disk_free_percent'])$condition($id,'disk_low',$p['connection_version'],'warning',(int)($value['main']['last_success']??0));
                if($backup['state']==='failed'||$backup['state']==='partial')$condition($id,'backup_failed',$p['connection_version'].':'.($backup['last_run_at']??0),'warning',(int)($backup['observed_at']??0));
                elseif($backup['stale']||$backup['state']==='none')$condition($id,'backup_old',$p['connection_version'].':'.($backup['timestamp']??0),'warning',(int)($backup['observed_at']??0));
            }
            if($job&&in_array($job['state']??'', ['failed','needs_attention'],true))$condition($id,'setup_failed',(string)($job['id']??''),'warning',(int)($job['updated']??$job['created']??0));
            $diagnosis=$subscription['status']!=='active'?$subscription['status']:($gui['status']==='offline'?'gui_unreachable':(!$p['main_url']?'awaiting_main':($main['status']==='offline'?'main_unreachable':($main['status']==='online'&&$gui['status']==='online'?'ready':'unverified'))));
            $setup=$jobActive||!$p['main_url'];$online=$main['status']==='online'&&$gui['status']==='online';$unknown=in_array($main['status'],['unknown','paused','retrying','unsupported'],true)||in_array($gui['status'],['unknown','paused','retrying'],true);if($setup)$counts['setup']++;if($online)$counts['online']++;if($unknown)$counts['unknown']++;$flags[$id]=($online?1:0)|($setup?2:0)|($unknown?4:0);
            $details[$id]=['id'=>$id,'main_url'=>$p['main_url'],'checked_at'=>$checked,'stale'=>$stale,'diagnosis'=>$diagnosis,'subscription'=>$subscription,'main'=>$main,'gui'=>$gui,'backup'=>$backup,'health'=>$value['health']??[],'lifecycle'=>$job,'alerts'=>[],'history'=>[]];
        }
        $this->store->reconcile($conditions,$now);$incidents=$this->store->incidents();$active=[];$history=[];$attention=[];$unacknowledged=0;
        foreach($incidents as $alert){$id=$alert['panel'];if($id!=='*'&&!isset($details[$id]))continue;$open=$alert['resolved']===null;
            if($open){$active[]=$alert;if($alert['acknowledged']===null)$unacknowledged++;$attention[$id]=true;if(isset($details[$id]))$details[$id]['alerts'][]=$alert;}
            else{if(count($history)<50)$history[]=$alert;if(isset($details[$id])&&count($details[$id]['history'])<20)$details[$id]['history'][]=$alert;}
        }
        unset($attention['*']);foreach(array_keys($attention) as $id)$flags[$id]|=8;$counts['attention']=count($attention);usort($active,static fn($a,$b)=>[(int)($a['acknowledged']!==null),$a['severity']==='critical'?0:1,-(int)$a['opened']]<=>[(int)($b['acknowledged']!==null),$b['severity']==='critical'?0:1,-(int)$b['opened']]);
        foreach($details as $id=>$body){$this->write('operations-'.$id.'.json',$body,$owner);$this->clientHealth($id,$body,$policy['interval_seconds']);}
        $overview=['ready'=>true,'generated_at'=>$now,'heartbeat'=>$heartbeat,'worker_stale'=>$workerStale,'policy'=>$policy,'summary'=>$counts,'panel_flags'=>$flags,'alert_count'=>count($active),'unacknowledged'=>$unacknowledged,'alerts'=>array_slice($active,0,100),'history'=>$history,'policy_audit'=>$this->store->audit()];
        // generated_at is a publication timestamp, not an instruction to rewrite every client file.
        $this->write('operations.json',$overview,$owner);return $overview;
    }
    // These atomic projections are rebuilt from durable SQLite/registry state on restart.
    // Queue envelopes, credentials and account writes retain Common's durable default.
    private function write(string $name,array $body,array $owner): void {$hash=hash('sha256',\HorusConnectProtocol::json($body));if(($this->hashes[$name]??'')!==$hash){Common::write($this->config['web_state'].'/'.$name,$body,$owner,false);$this->hashes[$name]=$hash;}}
    private function clientHealth(string $id,array $body,int $interval): void {
        if(empty($this->config['snapshots']))return;$dir=$this->config['snapshots'].'/'.$id;if(!is_dir($dir)||is_link($dir))return;
        $out=array_intersect_key($body,array_flip(['main_url','checked_at','stale','main','gui','backup','health']));$out+=['panel'=>$id,'interval_seconds'=>$interval];
        $key='client:'.$id;$hash=hash('sha256',\HorusConnectProtocol::json($out));if(($this->hashes[$key]??'')===$hash)return;
        try{Common::write($dir.'/client-health.json',$out,stat($dir),false);$this->hashes[$key]=$hash;}catch(\Throwable){/* Missing customer cache must not block owner operations. */}
    }
}
