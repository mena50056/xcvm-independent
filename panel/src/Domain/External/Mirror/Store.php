<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** MAIN-only private state. Content mappings themselves commit with MySQL writes. */
final class Store {
    public readonly \PDO $db;
    private string $key;
    public function __construct(public readonly string $directory) {
        if(is_link($directory))throw new \RuntimeException('MIRROR_STATE');
        if(!is_dir($directory)&&!mkdir($directory,0700,true))throw new \RuntimeException('MIRROR_STATE');chmod($directory,0700);
        $keyFile=$directory.'/source.key';if(is_link($keyFile)||(!is_file($keyFile)&&is_file($directory.'/sources.recovery.json')))throw new \RuntimeException('MIRROR_RECOVERY_PAIR');
        if(!is_file($keyFile)){$handle=@fopen($keyFile,'x');if($handle){chmod($keyFile,0600);fwrite($handle,random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));fflush($handle);fclose($handle);}}
        $this->key=(string)file_get_contents($keyFile);if(strlen($this->key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES)throw new \RuntimeException('MIRROR_STATE');
        $file=$directory.'/state.sqlite';if(is_link($file))throw new \RuntimeException('MIRROR_STATE');
        $this->db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($file,0600);$this->db->exec('PRAGMA busy_timeout=5000');$this->db->exec('PRAGMA journal_mode=WAL');$this->db->exec('PRAGMA foreign_keys=ON');
        $this->db->exec('CREATE TABLE IF NOT EXISTS sources (id INTEGER PRIMARY KEY AUTOINCREMENT,uuid TEXT NOT NULL UNIQUE,name TEXT NOT NULL,url TEXT NOT NULL,sealed TEXT NOT NULL,revision INTEGER NOT NULL DEFAULT 1,refresh_minutes INTEGER NOT NULL DEFAULT 60,enabled INTEGER NOT NULL DEFAULT 1,last_synced INTEGER,counts TEXT NOT NULL DEFAULT "{}",latest_plan TEXT,active_job TEXT,next_attempt INTEGER NOT NULL DEFAULT 0,updated INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS jobs (id TEXT PRIMARY KEY,source_id INTEGER NOT NULL,operation TEXT NOT NULL,state TEXT NOT NULL,phase TEXT NOT NULL,done INTEGER NOT NULL DEFAULT 0,total INTEGER NOT NULL DEFAULT 0,cursor TEXT NOT NULL DEFAULT "{}",counts TEXT NOT NULL DEFAULT "{}",source_meta TEXT NOT NULL DEFAULT "{}",revision INTEGER NOT NULL,snapshot TEXT NOT NULL,token TEXT,error TEXT,created INTEGER NOT NULL,updated INTEGER NOT NULL,FOREIGN KEY(source_id) REFERENCES sources(id))');
        $this->db->exec('CREATE TABLE IF NOT EXISTS records (job_id TEXT NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,position INTEGER NOT NULL,data TEXT NOT NULL,PRIMARY KEY(job_id,kind,external_id))');
        $this->db->exec('CREATE INDEX IF NOT EXISTS records_order ON records(job_id,kind,position)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS jobs_state ON jobs(state,created)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS metadata(name TEXT PRIMARY KEY,value TEXT NOT NULL)');
        if(!$this->db->query('SELECT value FROM metadata WHERE name="initialized"')->fetchColumn()){$this->restoreRecovery();$this->db->exec('INSERT INTO metadata(name,value) VALUES("initialized","1")');}
        if(!is_file($directory.'/sources.recovery.json'))$this->exportRecovery();
    }
    public function secret(array $source): array {
        $raw=base64_decode($source['sealed'],true);if(!is_string($raw)||strlen($raw)<SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)throw new \RuntimeException('MIRROR_STATE');
        $plain=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$this->key);if($plain===false)throw new \RuntimeException('MIRROR_STATE');
        $data=json_decode($plain,true,16,JSON_THROW_ON_ERROR);if(($data['uuid']??null)!==$source['uuid'])throw new \RuntimeException('MIRROR_STATE');foreach(['username','password'] as $field)if(!is_string($data[$field]??null)||$data[$field]===''||strlen($data[$field])>512||preg_match('/[\x00-\x1f\x7f]/',$data[$field]))throw new \RuntimeException('MIRROR_STATE');return ['url'=>$source['url'],'username'=>$data['username'],'password'=>$data['password']];
    }
    private function seal(string $uuid,string $username,string $password): string {$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return base64_encode($nonce.sodium_crypto_secretbox(json_encode(compact('uuid','username','password'),JSON_THROW_ON_ERROR),$nonce,$this->key));}
    public function source(int $id): array {$q=$this->db->prepare('SELECT * FROM sources WHERE id=?');$q->execute([$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);if(!$row)throw new \RuntimeException('MIRROR_SOURCE_NOT_FOUND');return $row;}
    public function save(array $input): array {
        $this->db->exec('BEGIN IMMEDIATE');try{$result=$this->saveLocked($input);$this->db->exec('COMMIT');}catch(\Throwable $error){try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $error;}$this->exportRecovery();return $result;
    }
    private function saveLocked(array $input): array {
        $id=(int)($input['id']??0);$old=$id?$this->source($id):null;if($old&&$this->active($old))throw new \RuntimeException('MIRROR_JOB_BUSY');
        $name=Normalizer::text($input['name']??'',120);if(trim($name)==='')throw new \RuntimeException('MIRROR_SOURCE_NAME');if(!is_string($input['url']??null))throw new \RuntimeException('MIRROR_SOURCE_URL');$url=Client::url($input['url']);
        $previous=$old?$this->secret($old):[];if(!is_string($input['username']??'')||!is_string($input['password']??''))throw new \RuntimeException('MIRROR_SOURCE_CREDENTIALS');$username=$input['username']??'';$password=$input['password']??'';if($old&&$username==='')$username=$previous['username'];if($old&&$password==='')$password=$previous['password'];
        foreach([$username,$password] as $value)if($value===''||strlen($value)>512||preg_match('/[\x00-\x1f\x7f]/',$value))throw new \RuntimeException('MIRROR_SOURCE_CREDENTIALS');
        $refresh=$input['refresh_minutes']??60;if(!is_numeric($refresh)||!in_array((int)$refresh,[0,15,60,360,1440],true))throw new \RuntimeException('MIRROR_SOURCE_INTERVAL');$refresh=(int)$refresh;
        $enabled=($input['enabled']??true)?1:0;$uuid=$old['uuid']??bin2hex(random_bytes(16));$sealed=$this->seal($uuid,$username,$password);$now=time();
        if(!$old){foreach($this->db->query('SELECT * FROM sources')->fetchAll(\PDO::FETCH_ASSOC) as $candidate)if($candidate['name']===$name&&$candidate['url']===$url){$secret=$this->secret($candidate);if(hash_equals($secret['username'],$username)&&hash_equals($secret['password'],$password))return $this->publicSource($candidate);throw new \RuntimeException('MIRROR_SOURCE_EXISTS');}if((int)$this->db->query('SELECT COUNT(*) FROM sources')->fetchColumn()>=1000)throw new \RuntimeException('MIRROR_SOURCE_LIMIT');}
        if($old){$q=$this->db->prepare('UPDATE sources SET name=?,url=?,sealed=?,revision=revision+1,refresh_minutes=?,enabled=?,latest_plan=NULL,updated=? WHERE id=?');$q->execute([$name,$url,$sealed,$refresh,$enabled,$now,$id]);}
        else{$q=$this->db->prepare('INSERT INTO sources(uuid,name,url,sealed,refresh_minutes,enabled,updated) VALUES(?,?,?,?,?,?,?)');$q->execute([$uuid,$name,$url,$sealed,$refresh,$enabled,$now]);$id=(int)$this->db->lastInsertId();}
        return $this->publicSource($this->source($id));
    }
    public function active(array $source): ?array {if(empty($source['active_job']))return null;$job=$this->rawJob($source['active_job']);return in_array($job['state'],['queued','running'],true)?$job:null;}
    public function queue(int $sourceId,string $operation,string $token=''): array {
        if(!in_array($operation,['preview','import','sync'],true))throw new \RuntimeException('MIRROR_OPERATION');
        $this->db->exec('BEGIN IMMEDIATE');try{
            $source=$this->source($sourceId);$active=$this->active($source);if($active){$this->db->exec('COMMIT');return $this->publicJob($active);}
            $id=bin2hex(random_bytes(16));$snapshot=$id;$phase='discover';$counts=[];
            if($operation==='import'){$preview=$source['latest_plan']?$this->rawJob($source['latest_plan']):null;if(!$preview||$token===''||!hash_equals((string)$preview['token'],$token)||$preview['state']!=='succeeded'||(int)$preview['revision']!==(int)$source['revision'])throw new \RuntimeException('MIRROR_PLAN_STALE');$snapshot=$preview['snapshot'];$phase='content';$counts=json_decode($preview['counts'],true,16,JSON_THROW_ON_ERROR);}
            $q=$this->db->prepare('INSERT INTO jobs(id,source_id,operation,state,phase,revision,snapshot,counts,source_meta,created,updated) VALUES(?,?,?,"queued",?,?,?,?,?,?,?)');$q->execute([$id,$sourceId,$operation,$phase,$source['revision'],$snapshot,self::json($counts),$operation==='import'?$preview['source_meta']:'{}',time(),time()]);
            $q=$this->db->prepare('UPDATE sources SET active_job=?,updated=? WHERE id=?');$q->execute([$id,time(),$sourceId]);$this->db->exec('COMMIT');return $this->publicJob($this->rawJob($id));
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();else try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $e;}
    }
    public function rawJob(string $id): array {if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \RuntimeException('MIRROR_JOB_NOT_FOUND');$q=$this->db->prepare('SELECT * FROM jobs WHERE id=?');$q->execute([$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);if(!$row)throw new \RuntimeException('MIRROR_JOB_NOT_FOUND');return $row;}
    public function change(string $id,array $values): void {$allowed=['state','phase','done','total','cursor','counts','source_meta','token','error'];$sql=[];$args=[];foreach($values as $key=>$value){if(!in_array($key,$allowed,true))throw new \RuntimeException('MIRROR_STATE');$sql[]=$key.'=?';$args[]=is_array($value)?self::json($value):$value;}$sql[]='updated=?';$args[]=time();$args[]=$id;$q=$this->db->prepare('UPDATE jobs SET '.implode(',',$sql).' WHERE id=?');$q->execute($args);}
    public function record(string $snapshot,array $item): void {$q=$this->db->prepare('INSERT INTO records(job_id,kind,external_id,position,data) VALUES(?,?,?,?,?)');try{$q->execute([$snapshot,$item['kind'],$item['id'],$item['position'],self::json($item)]);}catch(\PDOException $e){if(str_contains($e->getMessage(),'UNIQUE'))throw new \RuntimeException('MIRROR_SOURCE_DUPLICATE_ID');throw $e;}}
    public function records(string $snapshot,string $kind,int $offset=0,int $limit=200): array {$q=$this->db->prepare('SELECT data FROM records WHERE job_id=? AND kind=? ORDER BY position,external_id LIMIT ? OFFSET ?');$q->bindValue(1,$snapshot);$q->bindValue(2,$kind);$q->bindValue(3,$limit,\PDO::PARAM_INT);$q->bindValue(4,$offset,\PDO::PARAM_INT);$q->execute();return array_map(static fn($s)=>json_decode($s,true,32,JSON_THROW_ON_ERROR),$q->fetchAll(\PDO::FETCH_COLUMN));}
    public function count(string $snapshot,string $kind): int {$q=$this->db->prepare('SELECT COUNT(*) FROM records WHERE job_id=? AND kind=?');$q->execute([$snapshot,$kind]);return (int)$q->fetchColumn();}
    public function recordById(string $snapshot,string $kind,string $id): ?array {$q=$this->db->prepare('SELECT data FROM records WHERE job_id=? AND kind=? AND external_id=?');$q->execute([$snapshot,$kind,$id]);$s=$q->fetchColumn();return $s===false?null:json_decode($s,true,32,JSON_THROW_ON_ERROR);}
    public function overview(): array {return array_map(fn($s)=>$this->publicSource($s),$this->db->query('SELECT * FROM sources ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));}
    public function publicSource(array $s): array {$secret=$this->secret($s);$username=$secret['username'];return ['id'=>(int)$s['id'],'name'=>$s['name'],'url'=>$s['url'],'username_masked'=>mb_substr($username,0,1).'••••','has_password'=>$secret['password']!=='','revision'=>(int)$s['revision'],'enabled'=>(bool)$s['enabled'],'refresh_minutes'=>(int)$s['refresh_minutes'],'last_synced'=>$s['last_synced']===null?null:(int)$s['last_synced'],'counts'=>json_decode($s['counts'],true)?:[],'job'=>$s['active_job']?$this->publicJob($this->rawJob($s['active_job'])):null,'plan'=>$s['latest_plan']?$this->plan($this->rawJob($s['latest_plan'])):null];}
    public function publicJob(array $j): array {$out=['id'=>$j['id'],'source_id'=>(int)$j['source_id'],'operation'=>$j['operation'],'state'=>$j['state'],'phase'=>$j['phase'],'progress'=>['done'=>(int)$j['done'],'total'=>(int)$j['total']],'counts'=>json_decode($j['counts'],true)?:[],'source_meta'=>json_decode($j['source_meta'],true)?:[],'error'=>$j['error'],'created'=>(int)$j['created'],'updated'=>(int)$j['updated']];if($j['token'])$out['plan']=$this->plan($j);return $out;}
    private function plan(array $job): array {$categories=[];foreach(['live','movie','series'] as $kind)foreach($this->records($job['snapshot'],'category_'.$kind,0,5000) as $row)$categories[]=['kind'=>$kind,'name'=>$row['name'],'position'=>$row['position']];return ['token'=>$job['token'],'counts'=>json_decode($job['counts'],true)?:[],'categories'=>$categories,'order'=>'source','artwork'=>'tmdb_only','created'=>(int)$job['created']];}
    public function planReady(array $job,array $counts): string {$token=bin2hex(random_bytes(24));$this->change($job['id'],['counts'=>$counts,'token'=>$token]);if($job['operation']==='preview'){$this->change($job['id'],['state'=>'succeeded','phase'=>'completed']);$q=$this->db->prepare('UPDATE sources SET latest_plan=? WHERE id=?');$q->execute([$job['id'],$job['source_id']]);$this->prune((int)$job['source_id']);}return $token;}
    public function finish(array $job,array $counts): void {$this->change($job['id'],['state'=>'succeeded','phase'=>'completed','counts'=>$counts]);$q=$this->db->prepare('UPDATE sources SET counts=?,last_synced=?,next_attempt=0,updated=? WHERE id=?');$q->execute([self::json($counts),time(),time(),$job['source_id']]);$this->prune((int)$job['source_id']);}
    public function fail(array $job,string $error): void {$this->change($job['id'],['state'=>'failed','error'=>$error]);$q=$this->db->prepare('UPDATE sources SET next_attempt=? WHERE id=?');$q->execute([time()+900,$job['source_id']]);$this->prune((int)$job['source_id']);}
    public function next(): ?array {
        $row=$this->db->query('SELECT * FROM jobs WHERE state IN ("queued","running") ORDER BY created,id LIMIT 1')->fetch(\PDO::FETCH_ASSOC);if($row)return $row;
        $q=$this->db->prepare('SELECT * FROM sources WHERE enabled=1 AND refresh_minutes>0 AND last_synced IS NOT NULL AND last_synced+refresh_minutes*60<=? AND next_attempt<=? ORDER BY last_synced,id LIMIT 1');$q->execute([time(),time()]);$source=$q->fetch(\PDO::FETCH_ASSOC);if(!$source)return null;$job=$this->queue((int)$source['id'],'sync');return $this->rawJob($job['id']);
    }
    public function exportRecovery(): string {
        $lockPath=$this->directory.'/recovery.lock';if(is_link($lockPath))throw new \RuntimeException('MIRROR_STATE');$lock=fopen($lockPath,'c');if(!$lock||!flock($lock,LOCK_EX))throw new \RuntimeException('MIRROR_STATE');chmod($lockPath,0600);
        try{
        $rows=$this->db->query('SELECT id,uuid,name,url,sealed,revision,refresh_minutes,enabled FROM sources ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);$raw=self::json(['schema'=>1,'sources'=>$rows]);if(strlen($raw)>8*1024*1024)throw new \RuntimeException('MIRROR_RECOVERY_SIZE');
        $target=$this->directory.'/sources.recovery.json';if(is_link($target))throw new \RuntimeException('MIRROR_STATE');$temp=$target.'.'.bin2hex(random_bytes(6));$stream=fopen($temp,'x');if(!$stream)throw new \RuntimeException('MIRROR_STATE');chmod($temp,0600);try{if(fwrite($stream,$raw)!==strlen($raw)||!fflush($stream))throw new \RuntimeException('MIRROR_STATE');if(function_exists('fsync'))fsync($stream);}finally{fclose($stream);}if(!rename($temp,$target))throw new \RuntimeException('MIRROR_STATE');return $raw;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function restoreRecovery(): void {
        $file=$this->directory.'/sources.recovery.json';if(!is_file($file))return;if(is_link($file)||filesize($file)>8*1024*1024)throw new \RuntimeException('MIRROR_RECOVERY');
        try{$data=json_decode((string)file_get_contents($file),true,16,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new \RuntimeException('MIRROR_RECOVERY');}
        if(!is_array($data)||($data['schema']??null)!==1||!is_array($data['sources']??null)||!array_is_list($data['sources'])||count($data['sources'])>1000)throw new \RuntimeException('MIRROR_RECOVERY');
        $rows=[];foreach($data['sources'] as $row){if(!is_array($row)||count($row)!==8||!is_int($row['id']??null)||$row['id']<1||!preg_match('/^[a-f0-9]{32}$/D',(string)($row['uuid']??''))||!is_string($row['name']??null)||!is_string($row['url']??null)||!is_string($row['sealed']??null)||strlen($row['sealed'])>4096||!is_int($row['revision']??null)||$row['revision']<1||!in_array($row['refresh_minutes']??null,[0,15,60,360,1440],true)||!in_array($row['enabled']??null,[0,1],true))throw new \RuntimeException('MIRROR_RECOVERY');Normalizer::text($row['name'],120);if(Client::url($row['url'])!==$row['url'])throw new \RuntimeException('MIRROR_RECOVERY');$this->secret($row);$rows[]=$row;}
        $this->db->beginTransaction();try{$q=$this->db->prepare('INSERT INTO sources(id,uuid,name,url,sealed,revision,refresh_minutes,enabled,updated) VALUES(?,?,?,?,?,?,?,?,?)');foreach($rows as $row)$q->execute([$row['id'],$row['uuid'],$row['name'],$row['url'],$row['sealed'],$row['revision'],$row['refresh_minutes'],$row['enabled'],time()]);$this->db->commit();}catch(\Throwable){if($this->db->inTransaction())$this->db->rollBack();throw new \RuntimeException('MIRROR_RECOVERY');}
    }
    public static function json(mixed $value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
    private function prune(int $sourceId): void {
        $source=$this->source($sourceId);$q=$this->db->prepare('SELECT * FROM jobs WHERE source_id=? ORDER BY created DESC,rowid DESC');$q->execute([$sourceId]);$jobs=$q->fetchAll(\PDO::FETCH_ASSOC);$keepJobs=[];$snapshots=[];$finished=[];
        foreach($jobs as $index=>$job){if($index<20)$keepJobs[$job['id']]=true;if(in_array($job['state'],['queued','running'],true)||$job['id']===$source['latest_plan']){$keepJobs[$job['id']]=true;$keepJobs[$job['snapshot']]=true;$snapshots[$job['snapshot']]=true;}if(in_array($job['state'],['succeeded','failed'],true)&&count($finished)<2){$finished[$job['snapshot']]=true;$snapshots[$job['snapshot']]=true;$keepJobs[$job['snapshot']]=true;}}
        $this->db->beginTransaction();try{$dropRecords=$this->db->prepare('DELETE FROM records WHERE job_id=?');$dropJob=$this->db->prepare('DELETE FROM jobs WHERE id=?');foreach($jobs as $job){if(!isset($snapshots[$job['id']]))$dropRecords->execute([$job['id']]);if(!isset($keepJobs[$job['id']]))$dropJob->execute([$job['id']]);}$this->db->commit();}catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
        $this->db->query('PRAGMA wal_checkpoint(PASSIVE)')->fetchAll();
    }
}
