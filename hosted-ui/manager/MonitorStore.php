<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Common.php';

/** Root-only operational metadata; never contains an integration grant or SQL backup. */
final class MonitorStore {
    private \PDO $db;
    public const DEFAULTS=['enabled'=>true,'interval_seconds'=>60,'timeout_seconds'=>8,'concurrency'=>4,'failure_threshold'=>3,'backup_max_hours'=>48,'disk_free_percent'=>10,'subscription_days'=>[7,3,1]];
    public function __construct(string $directory) {
        Common::directory($directory);$file=$directory.'/monitor.sqlite';if(is_link($file))throw new \RuntimeException('PRIVATE_STATE_REQUIRED');$mask=umask(0077);
        try{$this->db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($file,0600);$this->db->exec("PRAGMA busy_timeout=3000;PRAGMA journal_mode=WAL;PRAGMA synchronous=FULL;
          CREATE TABLE IF NOT EXISTS monitor_policy(id INTEGER PRIMARY KEY,revision INTEGER NOT NULL,document TEXT NOT NULL);
          CREATE TABLE IF NOT EXISTS monitor_samples(panel TEXT PRIMARY KEY,binding TEXT NOT NULL,checked INTEGER NOT NULL,document TEXT NOT NULL);
          CREATE TABLE IF NOT EXISTS monitor_meta(name TEXT PRIMARY KEY,value INTEGER NOT NULL);
          CREATE TABLE IF NOT EXISTS monitor_actions(id TEXT PRIMARY KEY,hash TEXT NOT NULL,result TEXT NOT NULL);
          CREATE TABLE IF NOT EXISTS monitor_alerts(id TEXT PRIMARY KEY,panel TEXT NOT NULL,kind TEXT NOT NULL,signature TEXT NOT NULL,severity TEXT NOT NULL,opened INTEGER NOT NULL,observed INTEGER NOT NULL,resolved INTEGER,acknowledged INTEGER,actor TEXT);
          CREATE INDEX IF NOT EXISTS monitor_alert_state ON monitor_alerts(resolved,panel);
          CREATE TABLE IF NOT EXISTS monitor_audit(id INTEGER PRIMARY KEY AUTOINCREMENT,at INTEGER NOT NULL,actor TEXT NOT NULL,action TEXT NOT NULL);");
          $this->db->prepare('INSERT OR IGNORE INTO monitor_policy VALUES(1,1,?)')->execute([\HorusConnectProtocol::json(self::DEFAULTS)]);
          $this->db->exec("INSERT OR IGNORE INTO monitor_meta VALUES('check_generation',1)");
        }finally{umask($mask);}
    }
    public function policy(): array {$row=$this->db->query('SELECT revision,document FROM monitor_policy WHERE id=1')->fetch(\PDO::FETCH_ASSOC);return json_decode($row['document'],true,16,JSON_THROW_ON_ERROR)+['revision'=>(int)$row['revision']];}
    public static function validate(array $data): array {
        $allowed=array_keys(self::DEFAULTS);if(array_diff(array_keys($data),[...$allowed,'revision'])||!is_bool($data['enabled']??null))throw new \RuntimeException('INVALID_MONITOR_POLICY');$result=['enabled'=>$data['enabled']];
        foreach(['interval_seconds'=>[30,3600],'timeout_seconds'=>[2,15],'concurrency'=>[1,8],'failure_threshold'=>[1,10],'backup_max_hours'=>[1,720],'disk_free_percent'=>[1,50]] as $key=>[$min,$max]){if(!is_int($data[$key]??null)||$data[$key]<$min||$data[$key]>$max)throw new \RuntimeException('INVALID_MONITOR_POLICY');$result[$key]=$data[$key];}
        $days=$data['subscription_days']??null;if(!is_array($days)||!array_is_list($days)||count($days)>10)throw new \RuntimeException('INVALID_MONITOR_POLICY');foreach($days as $day)if(!is_int($day)||$day<1||$day>90)throw new \RuntimeException('INVALID_MONITOR_POLICY');$days=array_values(array_unique($days));rsort($days);$result['subscription_days']=$days;return $result;
    }
    public function action(string $id,string $operation,array $data,string $actor): array {
        Common::id($id);$hash=hash('sha256',\HorusConnectProtocol::json([$operation,$data,$actor]));$this->db->exec('BEGIN IMMEDIATE');
        try{
            $q=$this->db->prepare('SELECT hash,result FROM monitor_actions WHERE id=?');$q->execute([$id]);$old=$q->fetch(\PDO::FETCH_ASSOC);
            if($old){if(!hash_equals($hash,$old['hash']))throw new \RuntimeException('IDEMPOTENCY_CONFLICT');$result=json_decode($old['result'],true,16,JSON_THROW_ON_ERROR);$this->db->exec('COMMIT');return $result;}
            if($operation==='monitor_policy'){$policy=self::validate($data);$previous=$this->policy();if(($data['revision']??null)!==$previous['revision'])throw new \RuntimeException('MONITOR_POLICY_CHANGED');$this->db->prepare('UPDATE monitor_policy SET revision=revision+1,document=? WHERE id=1')->execute([\HorusConnectProtocol::json($policy)]);if($policy['enabled']&&!$previous['enabled'])$this->db->exec("UPDATE monitor_meta SET value=value+1 WHERE name='check_generation'");$result=$this->policy();}
            elseif($operation==='monitor_ack'){$alert=Common::id($data['alert_id']??null);$q=$this->db->prepare('SELECT resolved FROM monitor_alerts WHERE id=?');$q->execute([$alert]);$row=$q->fetch(\PDO::FETCH_ASSOC);if(!$row||$row['resolved']!==null)throw new \RuntimeException('MONITOR_ALERT_CHANGED');$this->db->prepare('UPDATE monitor_alerts SET acknowledged=COALESCE(acknowledged,?),actor=COALESCE(actor,?) WHERE id=?')->execute([time(),$actor,$alert]);$result=['alert_id'=>$alert];}
            else throw new \RuntimeException('INVALID_OPERATION');
            $this->db->prepare('INSERT INTO monitor_actions VALUES(?,?,?)')->execute([$id,$hash,\HorusConnectProtocol::json($result)]);$this->db->prepare('INSERT INTO monitor_audit(at,actor,action) VALUES(?,?,?)')->execute([time(),$actor,$operation]);$this->db->exec('DELETE FROM monitor_audit WHERE id NOT IN(SELECT id FROM monitor_audit ORDER BY id DESC LIMIT 100)');$this->db->exec('COMMIT');return $result;
        }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    public function samples(): array {$out=[];foreach($this->db->query('SELECT panel,binding,checked,document FROM monitor_samples') as $row)$out[$row['panel']]=['binding'=>$row['binding'],'checked'=>(int)$row['checked'],'value'=>json_decode($row['document'],true,16,JSON_THROW_ON_ERROR)];return $out;}
    public function record(string $panel,string $binding,array $value,int $now): void {
        if(!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$panel)||!preg_match('/^[a-f0-9]{64}$/D',$binding))throw new \RuntimeException('INVALID_PANEL_ID');
        $q=$this->db->prepare('SELECT binding,document FROM monitor_samples WHERE panel=?');$q->execute([$panel]);$row=$q->fetch(\PDO::FETCH_ASSOC);$old=$row&&hash_equals($binding,$row['binding'])?json_decode($row['document'],true,16,JSON_THROW_ON_ERROR):[];
        $out=['generation'=>is_int($value['generation']??null)?$value['generation']:$this->generation()];foreach(['main','gui'] as $part){$data=is_array($value[$part]??null)?$value[$part]:[];$status=in_array($data['status']??null,['online','error','not_paired','unsupported'],true)?$data['status']:'error';$reason=in_array($data['reason']??null,['tls','denied','protocol','backend','timeout','transport','http','unsupported','configuration'],true)?$data['reason']:null;$out[$part]=['status'=>$status,'reason'=>$reason,'latency_ms'=>isset($data['latency_ms'])?max(0,min(60000,(int)$data['latency_ms'])):null,'failures'=>$status==='error'?min(1000,(int)($old[$part]['failures']??0)+1):0,'last_success'=>$status==='online'?$now:($old[$part]['last_success']??null)];}
        $health=$value['health']??[];$out['health']=[];if($out['main']['status']==='online'){
            if(is_string($health['php']??null)&&preg_match('/^\d{1,2}\.\d{1,2}\.\d{1,3}$/D',$health['php']))$out['health']['php']=$health['php'];
            if(is_numeric($health['disk_free_percent']??null))$out['health']['disk_free_percent']=max(0,min(100,(float)$health['disk_free_percent']));
            $backup=$value['backup']??[];$out['backup']=['state'=>in_array($backup['state']??'', ['success','failed','partial','running','none','unknown'],true)?$backup['state']:'unknown','timestamp'=>is_int($backup['timestamp']??null)&&$backup['timestamp']>0&&$backup['timestamp']<=$now+300?$backup['timestamp']:null,'last_run_at'=>is_int($backup['last_run_at']??null)&&$backup['last_run_at']>0&&$backup['last_run_at']<=$now+300?$backup['last_run_at']:null,'observed_at'=>$now];
            $out['backup']['available']=$out['backup']['state']!=='unknown';if(!$out['backup']['available']&&isset($old['backup']))$out['backup']=array_replace($old['backup'],['available'=>false]);
        }else{$out['backup']=$old['backup']??['state'=>'unknown','timestamp'=>null,'last_run_at'=>null,'observed_at'=>null];$out['health']=$old['health']??[];}
        $this->db->prepare('INSERT INTO monitor_samples VALUES(?,?,?,?) ON CONFLICT(panel) DO UPDATE SET binding=excluded.binding,checked=excluded.checked,document=excluded.document')->execute([$panel,$binding,$now,\HorusConnectProtocol::json($out)]);
    }
    public function heartbeat(int $now): void {$this->db->prepare("INSERT INTO monitor_meta VALUES('heartbeat',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value")->execute([$now]);}
    public function lastHeartbeat(): int {return (int)$this->db->query("SELECT value FROM monitor_meta WHERE name='heartbeat'")->fetchColumn();}
    public function generation(): int {return (int)$this->db->query("SELECT value FROM monitor_meta WHERE name='check_generation'")->fetchColumn();}
    /** Desired incidents are derived from trusted metadata, never browser-supplied severity/text. */
    public function reconcile(array $conditions,int $now): void {
        $this->db->exec('BEGIN IMMEDIATE');try{
            $active=[];foreach($this->db->query('SELECT * FROM monitor_alerts WHERE resolved IS NULL') as $row)$active[$row['panel'].':'.$row['kind']]=$row;
            foreach($conditions as $c){$key=$c['panel'].':'.$c['kind'];$old=$active[$key]??null;
                if($old&&$old['signature']===$c['signature']){if((int)$old['observed']!==$c['observed'])$this->db->prepare('UPDATE monitor_alerts SET observed=? WHERE id=?')->execute([$c['observed'],$old['id']]);unset($active[$key]);continue;}
                if($old)$this->db->prepare('UPDATE monitor_alerts SET resolved=? WHERE id=?')->execute([$now,$old['id']]);
                $this->db->prepare('INSERT INTO monitor_alerts(id,panel,kind,signature,severity,opened,observed) VALUES(?,?,?,?,?,?,?)')->execute([bin2hex(random_bytes(16)),$c['panel'],$c['kind'],$c['signature'],$c['severity'],$now,$c['observed']]);unset($active[$key]);
            }
            foreach($active as $row)$this->db->prepare('UPDATE monitor_alerts SET resolved=? WHERE id=?')->execute([$now,$row['id']]);$this->db->exec('COMMIT');
        }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    public function incidents(): array {return $this->db->query('SELECT id,panel,kind,severity,opened,observed,resolved,acknowledged FROM(SELECT *,ROW_NUMBER() OVER(PARTITION BY panel ORDER BY opened DESC,rowid DESC) AS rank FROM monitor_alerts) WHERE resolved IS NULL OR rank<=20 ORDER BY opened DESC')->fetchAll(\PDO::FETCH_ASSOC);}
    public function audit(): array {return $this->db->query('SELECT at,actor,action FROM monitor_audit ORDER BY id DESC LIMIT 20')->fetchAll(\PDO::FETCH_ASSOC);}
}
