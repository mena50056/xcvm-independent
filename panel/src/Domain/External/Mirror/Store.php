<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** MAIN-only private state. Content mappings themselves commit with MySQL writes. */
final class Store {
    public readonly \PDO $db;
    private string $key;
    private ?AdditionStore $additionStore = null;
    public function addition(): AdditionStore {if(!class_exists(AdditionStore::class))require_once __DIR__.'/AdditionStore.php';return $this->additionStore??=new AdditionStore($this);}
    public function additionOptions(array $job,string $kind,string $id): array {return $this->addition()->options($job,$kind,$id);}
    public function additionConfigured(array $job): bool {return $this->addition()->configured($job);}
    public function additionPreflight(array $job,\PDO $target): void {$this->addition()->preflight($job,$target);}
    public function additionAssertProxy(array $job): void {$this->addition()->assertProxy($job);}
    public function additionSelection(array $job): array {return $this->addition()->summary($job);}
    public function additionCategoryRequired(array $job,array $category,?\PDO $target=null): bool {return $this->addition()->categoryRequired($job,$category,$target);}
    public function __construct(public readonly string $directory) {
        if(is_link($directory))throw new \RuntimeException('MIRROR_STATE');
        if(!is_dir($directory)&&!mkdir($directory,0700,true))throw new \RuntimeException('MIRROR_STATE');chmod($directory,0700);
        $keyFile=$directory.'/source.key';if(is_link($keyFile)||(!is_file($keyFile)&&is_file($directory.'/sources.recovery.json')))throw new \RuntimeException('MIRROR_RECOVERY_PAIR');
        if(!is_file($keyFile)){$handle=@fopen($keyFile,'x');if($handle){chmod($keyFile,0600);fwrite($handle,random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));fflush($handle);fclose($handle);}}
        $this->key=(string)file_get_contents($keyFile);if(strlen($this->key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES)throw new \RuntimeException('MIRROR_STATE');
        $file=$directory.'/state.sqlite';if(is_link($file))throw new \RuntimeException('MIRROR_STATE');
        $this->db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($file,0600);$this->db->exec('PRAGMA busy_timeout=5000');$this->db->exec('PRAGMA journal_mode=WAL');$this->db->exec('PRAGMA foreign_keys=ON');
        $this->db->exec('CREATE TABLE IF NOT EXISTS sources (id INTEGER PRIMARY KEY AUTOINCREMENT,uuid TEXT NOT NULL UNIQUE,name TEXT NOT NULL,url TEXT NOT NULL,sealed TEXT NOT NULL,revision INTEGER NOT NULL DEFAULT 1,refresh_minutes INTEGER NOT NULL DEFAULT 0,enabled INTEGER NOT NULL DEFAULT 1,last_synced INTEGER,counts TEXT NOT NULL DEFAULT "{}",latest_plan TEXT,active_job TEXT,next_attempt INTEGER NOT NULL DEFAULT 0,updated INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS jobs (id TEXT PRIMARY KEY,source_id INTEGER NOT NULL,operation TEXT NOT NULL,state TEXT NOT NULL,phase TEXT NOT NULL,done INTEGER NOT NULL DEFAULT 0,total INTEGER NOT NULL DEFAULT 0,cursor TEXT NOT NULL DEFAULT "{}",counts TEXT NOT NULL DEFAULT "{}",source_meta TEXT NOT NULL DEFAULT "{}",revision INTEGER NOT NULL,snapshot TEXT NOT NULL,token TEXT,error TEXT,created INTEGER NOT NULL,updated INTEGER NOT NULL,FOREIGN KEY(source_id) REFERENCES sources(id))');
        foreach(['sources','jobs'] as $table){$columns=$this->db->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC);$known=array_column($columns,'name');foreach(['name_rules'=>'[]','content_types'=>'["live","movie","series"]','category_filter'=>'{"live":null,"movie":null,"series":null}'] as $column=>$default)if(!in_array($column,$known,true)){
            try{$this->db->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' TEXT NOT NULL DEFAULT '. $this->db->quote($default));}catch(\PDOException $error){$now=array_column($this->db->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC),'name');if(!in_array($column,$now,true))throw $error;}
        }}
        $this->db->exec('CREATE TABLE IF NOT EXISTS records (job_id TEXT NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,position INTEGER NOT NULL,data TEXT NOT NULL,PRIMARY KEY(job_id,kind,external_id))');
        $this->db->exec('CREATE INDEX IF NOT EXISTS records_order ON records(job_id,kind,position)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS publication_members (job_id TEXT NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,position INTEGER NOT NULL,target_id INTEGER NOT NULL,preserve INTEGER NOT NULL,PRIMARY KEY(job_id,kind,external_id))');
        $this->db->exec('CREATE INDEX IF NOT EXISTS jobs_state ON jobs(state,created)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS metadata(name TEXT PRIMARY KEY,value TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS category_approvals(source_uuid TEXT NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,source_name TEXT NOT NULL,name TEXT NOT NULL,source_hash TEXT NOT NULL,approved_at INTEGER NOT NULL,PRIMARY KEY(source_uuid,kind,external_id))');
        $this->db->exec('CREATE TABLE IF NOT EXISTS category_reviews(job_id TEXT NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,source_name TEXT NOT NULL,name TEXT NOT NULL,status TEXT NOT NULL,position INTEGER NOT NULL,source_hash TEXT NOT NULL,PRIMARY KEY(job_id,kind,external_id))');
        $this->db->exec('CREATE TABLE IF NOT EXISTS category_review_jobs(job_id TEXT PRIMARY KEY,snapshot TEXT NOT NULL,revision INTEGER NOT NULL,token TEXT NOT NULL,resume_phase TEXT NOT NULL,resume_cursor TEXT NOT NULL,resume_done INTEGER NOT NULL,resume_total INTEGER NOT NULL)');
        if(!$this->db->query('SELECT value FROM metadata WHERE name="initialized"')->fetchColumn()){$this->restoreRecovery();$this->db->exec('INSERT INTO metadata(name,value) VALUES("initialized","1")');}
        if(!is_file($directory.'/sources.recovery.json'))$this->exportRecovery();
    }
    public function secret(array $source): array {
        $raw=base64_decode($source['sealed'],true);if(!is_string($raw)||strlen($raw)<SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)throw new \RuntimeException('MIRROR_STATE');
        $plain=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$this->key);if($plain===false)throw new \RuntimeException('MIRROR_STATE');
        $data=json_decode($plain,true,16,JSON_THROW_ON_ERROR);if(($data['uuid']??null)!==$source['uuid'])throw new \RuntimeException('MIRROR_STATE');foreach(['username','password'] as $field)if(!is_string($data[$field]??null)||$data[$field]===''||strlen($data[$field])>512||preg_match('/[\x00-\x1f\x7f]/',$data[$field]))throw new \RuntimeException('MIRROR_STATE');return ['url'=>$source['url'],'username'=>$data['username'],'password'=>$data['password']];
    }
    private function seal(string $uuid,string $username,string $password): string {$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return base64_encode($nonce.sodium_crypto_secretbox(json_encode(compact('uuid','username','password'),JSON_THROW_ON_ERROR),$nonce,$this->key));}
    public static function options(array $row): array {
        $decode=static function(string $key,mixed $default)use($row): mixed {if(!array_key_exists($key,$row))return $default;$value=$row[$key];return is_string($value)?json_decode($value,true,16,JSON_THROW_ON_ERROR):$value;};
        $out=['name_rules'=>NameRules::normalize($decode('name_rules',[])),'content_types'=>Selection::normalizeTypes($decode('content_types',Selection::TYPES)),'category_filter'=>Selection::normalizeFilter($decode('category_filter',[]))];
        foreach($out['content_types'] as $kind)if($out['category_filter'][$kind]===null||$out['category_filter'][$kind]!==[])return $out;
        throw new \RuntimeException('MIRROR_CATEGORY_FILTER');
    }
    public function source(int $id): array {$q=$this->db->prepare('SELECT * FROM sources WHERE id=?');$q->execute([$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);if(!$row)throw new \RuntimeException('MIRROR_SOURCE_NOT_FOUND');return $row;}
    public function save(array $input): array {
        $this->db->exec('BEGIN IMMEDIATE');try{$result=$this->saveLocked($input);$this->db->exec('COMMIT');}catch(\Throwable $error){try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $error;}$this->exportRecovery();return $result;
    }
    private function saveLocked(array $input): array {
        $id=(int)($input['id']??0);$old=$id?$this->source($id):null;if($old&&$this->active($old))throw new \RuntimeException('MIRROR_JOB_BUSY');
        $name=Normalizer::text($input['name']??'',120);if(trim($name)==='')throw new \RuntimeException('MIRROR_SOURCE_NAME');if(!is_string($input['url']??null))throw new \RuntimeException('MIRROR_SOURCE_URL');$url=Client::url($input['url']);
        $previous=$old?$this->secret($old):[];if(!is_string($input['username']??'')||!is_string($input['password']??''))throw new \RuntimeException('MIRROR_SOURCE_CREDENTIALS');$username=$input['username']??'';$password=$input['password']??'';if($old&&$username==='')$username=$previous['username'];if($old&&$password==='')$password=$previous['password'];
        foreach([$username,$password] as $value)if($value===''||strlen($value)>512||preg_match('/[\x00-\x1f\x7f]/',$value))throw new \RuntimeException('MIRROR_SOURCE_CREDENTIALS');
        $refresh=$input['refresh_minutes']??($old['refresh_minutes']??0);$refresh=self::interval($refresh);
        $options=self::options($old??[]);foreach(['name_rules','content_types','category_filter'] as $field)if(array_key_exists($field,$input))$options[$field]=match($field){'name_rules'=>NameRules::normalize($input[$field]),'content_types'=>Selection::normalizeTypes($input[$field]),'category_filter'=>Selection::normalizeFilter($input[$field])};$options=self::options($options);
        $enabled=($input['enabled']??true)?1:0;$uuid=$old['uuid']??bin2hex(random_bytes(16));$sealed=$this->seal($uuid,$username,$password);$now=time();
        if(!$old){foreach($this->db->query('SELECT * FROM sources')->fetchAll(\PDO::FETCH_ASSOC) as $candidate)if($candidate['name']===$name&&$candidate['url']===$url){$secret=$this->secret($candidate);if(hash_equals($secret['username'],$username)&&hash_equals($secret['password'],$password)&&self::options($candidate)===$options)return $this->publicSource($candidate);throw new \RuntimeException('MIRROR_SOURCE_EXISTS');}if((int)$this->db->query('SELECT COUNT(*) FROM sources')->fetchColumn()>=1000)throw new \RuntimeException('MIRROR_SOURCE_LIMIT');}
        $encoded=array_map([self::class,'json'],$options);
        if($old){$q=$this->db->prepare('UPDATE sources SET name=?,url=?,sealed=?,revision=revision+1,refresh_minutes=?,enabled=?,name_rules=?,content_types=?,category_filter=?,latest_plan=NULL,updated=? WHERE id=?');$q->execute([$name,$url,$sealed,$refresh,$enabled,$encoded['name_rules'],$encoded['content_types'],$encoded['category_filter'],$now,$id]);}
        else{$q=$this->db->prepare('INSERT INTO sources(uuid,name,url,sealed,refresh_minutes,enabled,name_rules,content_types,category_filter,updated) VALUES(?,?,?,?,?,?,?,?,?,?)');$q->execute([$uuid,$name,$url,$sealed,$refresh,$enabled,$encoded['name_rules'],$encoded['content_types'],$encoded['category_filter'],$now]);$id=(int)$this->db->lastInsertId();}
        return $this->publicSource($this->source($id));
    }
    private static function interval(mixed $value): int {if(!(is_int($value)||(is_string($value)&&preg_match('/^(0|15|60|360|1440)$/D',$value)))||!in_array((int)$value,[0,15,60,360,1440],true))throw new \RuntimeException('MIRROR_SOURCE_INTERVAL');return (int)$value;}
    /** Scheduling is independent of connection revisions and in-flight snapshots. */
    public function schedule(int $id,mixed $minutes): array {
        $refresh=self::interval($minutes);$this->db->exec('BEGIN IMMEDIATE');try{$this->source($id);$q=$this->db->prepare('UPDATE sources SET refresh_minutes=?,updated=? WHERE id=?');$q->execute([$refresh,time(),$id]);$this->db->exec('COMMIT');}catch(\Throwable $error){try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $error;}$this->exportRecovery();return $this->publicSource($this->source($id));
    }
    public function active(array $source): ?array {if(empty($source['active_job']))return null;$job=$this->rawJob($source['active_job']);return in_array($job['state'],['queued','running','awaiting_approval'],true)?$job:null;}
    public function queue(int $sourceId,string $operation,string $token='',?array $addition=null): array {
        if(!in_array($operation,['preview','import','sync'],true))throw new \RuntimeException('MIRROR_OPERATION');
        $this->db->exec('BEGIN IMMEDIATE');try{
            $context=null;
            if($addition!==null){
                if($operation!=='import'||!is_string($addition['draft']??null)||!is_int($addition['version']??null))throw new \RuntimeException('MIRROR_ADDITION_INVALID');
                $context=$this->addition()->prepareApply($addition['draft'],$addition['version']);
                if((int)$context['source']['id']!==$sourceId)throw new \RuntimeException('MIRROR_ADDITION_STALE');
                if($context['draft']['applied_job']){$previous=$this->rawJob($context['draft']['applied_job']);$this->db->exec('COMMIT');$this->exportRecovery();return $this->publicJob($previous);}
                $token=$context['preview']['token'];
            }
            $source=$this->source($sourceId);$active=$this->active($source);if($active){if($context!==null)throw new \RuntimeException('MIRROR_JOB_BUSY');$this->db->exec('COMMIT');return $this->publicJob($active);}
            $id=bin2hex(random_bytes(16));$snapshot=$id;$phase='discover';$counts=[];
            if($operation==='import'){$preview=$source['latest_plan']?$this->rawJob($source['latest_plan']):null;if(!$preview||$token===''||!hash_equals((string)$preview['token'],$token)||$preview['state']!=='succeeded'||(int)$preview['revision']!==(int)$source['revision'])throw new \RuntimeException('MIRROR_PLAN_STALE');$snapshot=$preview['snapshot'];$phase='content';$counts=json_decode($preview['counts'],true,16,JSON_THROW_ON_ERROR);}
            if($operation!=='preview')$counts['_incremental']=1;
            $options=array_map([self::class,'json'],self::options($operation==='import'?$preview:$source));
            $q=$this->db->prepare('INSERT INTO jobs(id,source_id,operation,state,phase,revision,snapshot,counts,source_meta,name_rules,content_types,category_filter,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$id,$sourceId,$operation,'queued',$phase,$source['revision'],$snapshot,self::json($counts),$operation==='import'?$preview['source_meta']:'{}',$options['name_rules'],$options['content_types'],$options['category_filter'],time(),time()]);
            if($context!==null)$this->addition()->publishAndFreeze($context,$id);else $this->addition()->freezePublished($sourceId,$id);
            $q=$this->db->prepare('UPDATE sources SET active_job=?,updated=? WHERE id=?');$q->execute([$id,time(),$sourceId]);$this->db->exec('COMMIT');if($context!==null)$this->exportRecovery();return $this->publicJob($this->rawJob($id));
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();else try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $e;}
    }
    public function rawJob(string $id): array {if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \RuntimeException('MIRROR_JOB_NOT_FOUND');$q=$this->db->prepare('SELECT * FROM jobs WHERE id=?');$q->execute([$id]);$row=$q->fetch(\PDO::FETCH_ASSOC);if(!$row)throw new \RuntimeException('MIRROR_JOB_NOT_FOUND');return $row;}
    public function change(string $id,array $values): void {$allowed=['state','phase','done','total','cursor','counts','source_meta','token','error'];$sql=[];$args=[];foreach($values as $key=>$value){if(!in_array($key,$allowed,true))throw new \RuntimeException('MIRROR_STATE');$sql[]=$key.'=?';$args[]=is_array($value)?self::json($value):$value;}$sql[]='updated=?';$args[]=time();$args[]=$id;$q=$this->db->prepare('UPDATE jobs SET '.implode(',',$sql).' WHERE id=?');$q->execute($args);}
    public function record(string $snapshot,array $item): void {$q=$this->db->prepare('INSERT INTO records(job_id,kind,external_id,position,data) VALUES(?,?,?,?,?)');try{$q->execute([$snapshot,$item['kind'],$item['id'],$item['position'],self::json($item)]);}catch(\PDOException $e){if(str_contains($e->getMessage(),'UNIQUE'))throw new \RuntimeException('MIRROR_SOURCE_DUPLICATE_ID');throw $e;}}
    public function records(string $snapshot,string $kind,int $offset=0,int $limit=200): array {$q=$this->db->prepare('SELECT data FROM records WHERE job_id=? AND kind=? ORDER BY position,external_id LIMIT ? OFFSET ?');$q->bindValue(1,$snapshot);$q->bindValue(2,$kind);$q->bindValue(3,$limit,\PDO::PARAM_INT);$q->bindValue(4,$offset,\PDO::PARAM_INT);$q->execute();return array_map(static fn($s)=>json_decode($s,true,32,JSON_THROW_ON_ERROR),$q->fetchAll(\PDO::FETCH_COLUMN));}
    public function count(string $snapshot,string $kind): int {$q=$this->db->prepare('SELECT COUNT(*) FROM records WHERE job_id=? AND kind=?');$q->execute([$snapshot,$kind]);return (int)$q->fetchColumn();}
    /** Private resumable bouquet scan; replaying a page cannot duplicate members. */
    public function publicationMembers(string $job,string $kind,array $members,array $pageIds): void {
        if(!preg_match('/^[a-f0-9]{32}$/D',$job)||!in_array($kind,Selection::TYPES,true)||count($members)>1000||count($pageIds)>1000)throw new \RuntimeException('MIRROR_STATE');
        $this->db->beginTransaction();try{if($pageIds){$drop=$this->db->prepare('DELETE FROM publication_members WHERE job_id=? AND kind=? AND external_id IN ('.implode(',',array_fill(0,count($pageIds),'?')).')');$drop->execute([$job,$kind,...$pageIds]);}$q=$this->db->prepare('INSERT INTO publication_members(job_id,kind,external_id,position,target_id,preserve) VALUES(?,?,?,?,?,?)');foreach($members as $row)$q->execute([$job,$kind,$row['id'],$row['position'],$row['target_id'],$row['preserve']?1:0]);$this->db->commit();}catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function publicationLists(string $job): array {
        $q=$this->db->prepare('SELECT kind,target_id,preserve FROM publication_members WHERE job_id=? ORDER BY kind,position,external_id');$q->execute([$job]);$lists=$preserve=array_fill_keys(Selection::TYPES,[]);while($row=$q->fetch(\PDO::FETCH_ASSOC)){if(!isset($lists[$row['kind']]))throw new \RuntimeException('MIRROR_STATE');if((int)$row['preserve'])$preserve[$row['kind']][]=(int)$row['target_id'];else $lists[$row['kind']][]=(int)$row['target_id'];}return [$lists,$preserve];
    }
    public function recordById(string $snapshot,string $kind,string $id): ?array {$q=$this->db->prepare('SELECT data FROM records WHERE job_id=? AND kind=? AND external_id=?');$q->execute([$snapshot,$kind,$id]);$s=$q->fetchColumn();return $s===false?null:json_decode($s,true,32,JSON_THROW_ON_ERROR);}
    /** Read-only target inspection happens before the writer can create its mapping table. */
    public function prepareCategoryReview(string $jobId,\PDO $target): bool {
        $job=$this->rawJob($jobId);$source=$this->source((int)$job['source_id']);
        if($job['operation']==='preview')throw new \RuntimeException('MIRROR_REVIEW_NOT_READY');
        if((int)$job['revision']!==(int)$source['revision']||$source['active_job']!==$jobId)throw new \RuntimeException('MIRROR_REVIEW_STALE');
        if($this->reviewMeta($jobId)){$this->reviewContext($jobId);$ready=$this->reviewSummary($jobId)['pending']===0;if(!$ready)$this->change($jobId,['state'=>'awaiting_approval','phase'=>'review_categories']);return $ready;}
        $existing=Importer::categoryMetadata($target,$source['uuid']);
        $q=$this->db->prepare('SELECT * FROM category_approvals WHERE source_uuid=?');$q->execute([$source['uuid']]);$approved=[];
        foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)$approved[$row['kind'].'/'.$row['external_id']]=$row;
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            $job=$this->rawJob($jobId);$source=$this->source((int)$job['source_id']);
            if((int)$job['revision']!==(int)$source['revision']||$source['active_job']!==$jobId)throw new \RuntimeException('MIRROR_REVIEW_STALE');
            if($this->reviewMeta($jobId)){$this->reviewContext($jobId);$ready=$this->reviewSummary($jobId)['pending']===0;if(!$ready)$this->change($jobId,['state'=>'awaiting_approval','phase'=>'review_categories']);$this->db->exec('COMMIT');return $ready;}
            $resume=$job['phase']==='review_categories'?'content':$job['phase'];
            $q=$this->db->prepare('INSERT INTO category_review_jobs(job_id,snapshot,revision,token,resume_phase,resume_cursor,resume_done,resume_total) VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$jobId,$job['snapshot'],$job['revision'],bin2hex(random_bytes(24)),$resume,$job['cursor'],$job['done'],$job['total']]);
            $insert=$this->db->prepare('INSERT INTO category_reviews(job_id,kind,external_id,source_name,name,status,position,source_hash) VALUES(?,?,?,?,?,?,?,?)');
            $ledger=$this->db->prepare('INSERT INTO category_approvals(source_uuid,kind,external_id,source_name,name,source_hash,approved_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(source_uuid,kind,external_id) DO UPDATE SET source_name=excluded.source_name,name=excluded.name,source_hash=excluded.source_hash,approved_at=excluded.approved_at');
            foreach(['live','movie','series'] as $kind){$offset=0;do{
                $rows=$this->records($job['snapshot'],'category_'.$kind,$offset,1000);
                foreach($rows as $item){if(!$this->additionCategoryRequired($job,$item,$target))continue;$key=$kind.'/'.$item['id'];$old=$approved[$key]??null;$mapped=$existing[$key]??null;$hash=Normalizer::hash($item);
                    $same=$old!==null&&$old['source_name']===$item['name'];
                    $legacy=$mapped!==null&&hash_equals($mapped['content_hash'],$hash);
                    $status=$same||$legacy?'approved':'pending';
                    // An approval may precede a failed content write. Preserve
                    // that new alias until its source identity reaches SQL;
                    // once it has, manual edits of the live name stay intact.
                    $committed=$mapped!==null&&$same&&hash_equals($mapped['content_hash'],$old['source_hash']);
                    $name=$status==='approved'?($legacy||$committed?$mapped['name']:$old['name']):$item['name'];
                    $insert->execute([$jobId,$kind,$item['id'],$item['name'],$name,$status,$item['position'],$hash]);
                    if($status==='approved')$ledger->execute([$source['uuid'],$kind,$item['id'],$item['name'],$name,$hash,time()]);
                }$offset+=count($rows);
            }while(count($rows)===1000);}
            $ready=$this->reviewSummary($jobId)['pending']===0;
            if($ready&&$job['phase']==='review_categories')$this->change($jobId,['phase'=>'content']);
            if(!$ready)$this->change($jobId,['state'=>'awaiting_approval','phase'=>'review_categories']);
            $this->db->exec('COMMIT');return $ready;
        }catch(\Throwable $error){try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $error;}
    }
    private function reviewMeta(string $jobId): ?array {$q=$this->db->prepare('SELECT * FROM category_review_jobs WHERE job_id=?');$q->execute([$jobId]);return $q->fetch(\PDO::FETCH_ASSOC)?:null;}
    private function reviewSummary(string $jobId): array {$q=$this->db->prepare('SELECT COUNT(*) AS total,COALESCE(SUM(status="pending"),0) AS pending FROM category_reviews WHERE job_id=?');$q->execute([$jobId]);$row=$q->fetch(\PDO::FETCH_ASSOC);$meta=$this->reviewMeta($jobId);return ['total'=>(int)$row['total'],'pending'=>(int)$row['pending'],'token'=>$meta['token']??null];}
    private function reviewContext(string $jobId,string $token=''): array {
        $job=$this->rawJob($jobId);$source=$this->source((int)$job['source_id']);$meta=$this->reviewMeta($jobId);
        if(!$meta||$job['operation']==='preview')throw new \RuntimeException('MIRROR_REVIEW_NOT_READY');
        if($source['active_job']!==$jobId||(int)$source['revision']!==(int)$job['revision']||(int)$meta['revision']!==(int)$job['revision']||$meta['snapshot']!==$job['snapshot']||$job['state']==='failed'||($token!==''&&!hash_equals($meta['token'],$token)))throw new \RuntimeException('MIRROR_REVIEW_STALE');
        return [$job,$source,$meta];
    }
    public function categoryReview(string $jobId,int $offset=0,int $limit=10): array {
        [$job]=$this->reviewContext($jobId);$offset=max(0,$offset);$limit=max(1,min(100,$limit));
        $q=$this->db->prepare('SELECT kind,external_id AS id,source_name,name,status,position FROM category_reviews WHERE job_id=? ORDER BY CASE kind WHEN "live" THEN 0 WHEN "movie" THEN 1 ELSE 2 END,position,external_id LIMIT ? OFFSET ?');
        $q->bindValue(1,$jobId);$q->bindValue(2,$limit,\PDO::PARAM_INT);$q->bindValue(3,$offset,\PDO::PARAM_INT);$q->execute();$items=$q->fetchAll(\PDO::FETCH_ASSOC);foreach($items as &$item){$item['id']=(string)$item['id'];$item['position']=(int)$item['position'];}unset($item);
        return ['job_id'=>$jobId]+$this->reviewSummary($jobId)+['offset'=>$offset,'limit'=>$limit,'items'=>$items];
    }
    public function approveCategories(string $jobId,array $decisions=[],bool $all=false,string $token='',?\PDO $target=null): array {
        if($target===null||$target->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')throw new \RuntimeException('MIRROR_MYSQL_REQUIRED');
        if($token==='')throw new \RuntimeException('MIRROR_REVIEW_STALE');
        if(!array_is_list($decisions)||count($decisions)>5000)throw new \RuntimeException('MIRROR_REVIEW_DECISION');
        $this->db->exec('BEGIN IMMEDIATE');try{
            [$job,$source,$meta]=$this->reviewContext($jobId,$token);$q=$this->db->prepare('SELECT * FROM category_reviews WHERE job_id=?');$q->execute([$jobId]);$rows=[];foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)$rows[$row['kind'].'/'.$row['external_id']]=$row;
            $names=[];foreach($decisions as $decision){
                if(!is_array($decision)||count($decision)!==3||!in_array($decision['kind']??null,['live','movie','series'],true)||!is_string($decision['id']??null)||!preg_match('/^(?:0|[1-9][0-9]{0,17})$/D',$decision['id'])||!is_string($decision['name']??null))throw new \RuntimeException('MIRROR_REVIEW_DECISION');
                $key=$decision['kind'].'/'.$decision['id'];if(!isset($rows[$key])||(isset($names[$key])&&$names[$key]!==$decision['name']))throw new \RuntimeException('MIRROR_REVIEW_DECISION');$names[$key]=$decision['name'];
            }
            if($all)foreach($rows as $key=>$row)if($row['status']==='pending'&&!isset($names[$key]))$names[$key]=$row['source_name'];
            $names=Importer::validateCategoryNames($target,$names);
            foreach($names as $key=>$name)if($rows[$key]['status']==='approved'&&$rows[$key]['name']!==$name)throw new \RuntimeException('MIRROR_REVIEW_DECISION');
            $update=$this->db->prepare('UPDATE category_reviews SET name=?,status="approved" WHERE job_id=? AND kind=? AND external_id=?');
            $ledger=$this->db->prepare('INSERT INTO category_approvals(source_uuid,kind,external_id,source_name,name,source_hash,approved_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(source_uuid,kind,external_id) DO UPDATE SET source_name=excluded.source_name,name=excluded.name,source_hash=excluded.source_hash,approved_at=excluded.approved_at');
            foreach($names as $key=>$name){$row=$rows[$key];$update->execute([$name,$jobId,$row['kind'],$row['external_id']]);$ledger->execute([$source['uuid'],$row['kind'],$row['external_id'],$row['source_name'],$name,$row['source_hash'],time()]);}
            if($job['state']==='awaiting_approval'&&$this->reviewSummary($jobId)['pending']===0)$this->change($jobId,['state'=>'queued','phase'=>$meta['resume_phase'],'cursor'=>$meta['resume_cursor'],'done'=>$meta['resume_done'],'total'=>$meta['resume_total'],'error'=>null]);
            $this->db->exec('COMMIT');return $this->publicJob($this->rawJob($jobId));
        }catch(\Throwable $error){try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $error;}
    }
    public function approvedItem(string $jobId,array $item): array {
        if(!str_starts_with($item['kind'],'category_'))return $item;
        $q=$this->db->prepare('SELECT * FROM category_reviews WHERE job_id=? AND kind=? AND external_id=?');$q->execute([$jobId,substr($item['kind'],9),$item['id']]);$row=$q->fetch(\PDO::FETCH_ASSOC);
        if(!$row||$row['status']!=='approved'||!hash_equals($row['source_hash'],Normalizer::hash($item)))throw new \RuntimeException('MIRROR_CATEGORY_APPROVAL_REQUIRED');
        $item['approved_name']=$row['name'];return $item;
    }
    public function overview(): array {return array_map(fn($s)=>$this->publicSource($s),$this->db->query('SELECT * FROM sources ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));}
    public function publicSource(array $s): array {$secret=$this->secret($s);$username=$secret['username'];$addition=$this->addition()->published((int)$s['id']);return ['addition_defaults'=>$addition['defaults'],'addition_default_secret_fields'=>$addition['default_secret_fields'],'addition_revision'=>$addition['revision'],'id'=>(int)$s['id'],'name'=>$s['name'],'url'=>$s['url'],'username_masked'=>mb_substr($username,0,1).'••••','has_password'=>$secret['password']!=='','revision'=>(int)$s['revision'],'enabled'=>(bool)$s['enabled'],'refresh_minutes'=>(int)$s['refresh_minutes'],'last_synced'=>$s['last_synced']===null?null:(int)$s['last_synced'],'counts'=>json_decode($s['counts'],true)?:[],'job'=>$s['active_job']?$this->publicJob($this->rawJob($s['active_job'])):null,'plan'=>$s['latest_plan']?$this->plan($this->rawJob($s['latest_plan'])):null]+self::options($s);}
    public function publicJob(array $j): array {$out=['id'=>$j['id'],'source_id'=>(int)$j['source_id'],'operation'=>$j['operation'],'state'=>$j['state'],'phase'=>$j['phase'],'progress'=>['done'=>(int)$j['done'],'total'=>(int)$j['total']],'counts'=>json_decode($j['counts'],true)?:[],'source_meta'=>json_decode($j['source_meta'],true)?:[],'error'=>$j['error'],'created'=>(int)$j['created'],'updated'=>(int)$j['updated']];if($j['token'])$out['plan']=$this->plan($j);if($this->reviewMeta($j['id']))$out['category_review']=$this->reviewSummary($j['id']);return $out+self::options($j);}
    private function plan(array $job): array {$categories=[];foreach(['live','movie','series'] as $kind)foreach($this->records($job['snapshot'],'category_'.$kind,0,5000) as $row)$categories[]=['kind'=>$kind,'name'=>$row['name'],'position'=>$row['position']];return ['token'=>$job['token'],'counts'=>json_decode($job['counts'],true)?:[],'categories'=>$categories,'order'=>'source','artwork'=>'tmdb_only','created'=>(int)$job['created']]+self::options($job);}
    public function planReady(array $job,array $counts): string {$token=bin2hex(random_bytes(24));$this->change($job['id'],['counts'=>$counts,'token'=>$token]);if($job['operation']==='preview'){$this->change($job['id'],['state'=>'succeeded','phase'=>'completed']);$q=$this->db->prepare('UPDATE sources SET latest_plan=? WHERE id=?');$q->execute([$job['id'],$job['source_id']]);$this->prune((int)$job['source_id']);}return $token;}
    public function finish(array $job,array $counts): void {$this->change($job['id'],['state'=>'succeeded','phase'=>'completed','counts'=>$counts]);$q=$this->db->prepare('UPDATE sources SET counts=?,last_synced=?,next_attempt=0,updated=? WHERE id=?');$q->execute([self::json($counts),time(),time(),$job['source_id']]);$this->prune((int)$job['source_id']);}
    public function fail(array $job,string $error): void {$this->change($job['id'],['state'=>'failed','error'=>$error]);$q=$this->db->prepare('UPDATE sources SET next_attempt=? WHERE id=?');$q->execute([time()+900,$job['source_id']]);$this->prune((int)$job['source_id']);}
    public function next(): ?array {
        $row=$this->db->query('SELECT * FROM jobs WHERE state IN ("queued","running") ORDER BY created,id LIMIT 1')->fetch(\PDO::FETCH_ASSOC);if($row)return $row;
        $q=$this->db->prepare('SELECT * FROM sources WHERE enabled=1 AND refresh_minutes>0 AND last_synced IS NOT NULL AND last_synced+refresh_minutes*60<=? AND next_attempt<=? AND NOT EXISTS(SELECT 1 FROM jobs WHERE jobs.id=sources.active_job AND jobs.state IN ("queued","running","awaiting_approval")) ORDER BY last_synced,id LIMIT 1');
        // Arithmetic expressions have no column affinity in SQLite. A default
        // string-bound timestamp makes INTEGER <= TEXT true before it is due.
        $now=time();$q->bindValue(1,$now,\PDO::PARAM_INT);$q->bindValue(2,$now,\PDO::PARAM_INT);$q->execute();
        $source=$q->fetch(\PDO::FETCH_ASSOC);if(!$source)return null;$job=$this->queue((int)$source['id'],'sync');return $this->rawJob($job['id']);
    }
    public function exportRecovery(): string {
        $lockPath=$this->directory.'/recovery.lock';if(is_link($lockPath))throw new \RuntimeException('MIRROR_STATE');$lock=fopen($lockPath,'c');if(!$lock||!flock($lock,LOCK_EX))throw new \RuntimeException('MIRROR_STATE');chmod($lockPath,0600);
        try{
        $rows=$this->db->query('SELECT id,uuid,name,url,sealed,revision,refresh_minutes,enabled,name_rules,content_types,category_filter FROM sources ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);foreach($rows as &$source)$source['addition']=$this->addition()->exportSource((int)$source['id']);unset($source);$raw=self::json(['schema'=>3,'sources'=>$rows]);if(strlen($raw)>64*1024*1024)throw new \RuntimeException('MIRROR_RECOVERY_SIZE');
        $target=$this->directory.'/sources.recovery.json';if(is_link($target))throw new \RuntimeException('MIRROR_STATE');$temp=$target.'.'.bin2hex(random_bytes(6));$stream=fopen($temp,'x');if(!$stream)throw new \RuntimeException('MIRROR_STATE');chmod($temp,0600);try{if(fwrite($stream,$raw)!==strlen($raw)||!fflush($stream))throw new \RuntimeException('MIRROR_STATE');if(function_exists('fsync'))fsync($stream);}finally{fclose($stream);}if(!rename($temp,$target))throw new \RuntimeException('MIRROR_STATE');return $raw;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function restoreRecovery(): void {
        $file=$this->directory.'/sources.recovery.json';if(!is_file($file))return;if(is_link($file)||filesize($file)>64*1024*1024)throw new \RuntimeException('MIRROR_RECOVERY');
        try{$data=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new \RuntimeException('MIRROR_RECOVERY');}
        if(!is_array($data)||!in_array($data['schema']??null,[1,2,3],true)||!is_array($data['sources']??null)||!array_is_list($data['sources'])||count($data['sources'])>1000)throw new \RuntimeException('MIRROR_RECOVERY');
        $rows=[];try{foreach($data['sources'] as $row){if(!is_array($row)||count($row)!==($data['schema']===1?8:($data['schema']===2?11:12))||!is_int($row['id']??null)||$row['id']<1||!preg_match('/^[a-f0-9]{32}$/D',(string)($row['uuid']??''))||!is_string($row['name']??null)||!is_string($row['url']??null)||!is_string($row['sealed']??null)||strlen($row['sealed'])>4096||!is_int($row['revision']??null)||$row['revision']<1||!in_array($row['refresh_minutes']??null,[0,15,60,360,1440],true)||!in_array($row['enabled']??null,[0,1],true))throw new \RuntimeException('MIRROR_RECOVERY');Normalizer::text($row['name'],120);if(Client::url($row['url'])!==$row['url'])throw new \RuntimeException('MIRROR_RECOVERY');$this->secret($row);
            if($data['schema']>=2&&array_diff(['name_rules','content_types','category_filter'],array_keys($row)))throw new \RuntimeException('MIRROR_RECOVERY');$row=array_merge($row,array_map([self::class,'json'],self::options($row)));$rows[]=$row;
        }}catch(\Throwable){throw new \RuntimeException('MIRROR_RECOVERY');}
        $this->db->beginTransaction();try{$q=$this->db->prepare('INSERT INTO sources(id,uuid,name,url,sealed,revision,refresh_minutes,enabled,name_rules,content_types,category_filter,updated) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');foreach($rows as $row){$q->execute([$row['id'],$row['uuid'],$row['name'],$row['url'],$row['sealed'],$row['revision'],$row['refresh_minutes'],$row['enabled'],$row['name_rules'],$row['content_types'],$row['category_filter'],time()]);if($data['schema']===3){if(!is_array($row['addition']??null))throw new \RuntimeException('MIRROR_RECOVERY');$this->addition()->restoreSource($row['id'],$row['addition']);}}$this->db->commit();}catch(\Throwable){if($this->db->inTransaction())$this->db->rollBack();throw new \RuntimeException('MIRROR_RECOVERY');}
    }
    public static function json(mixed $value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
    private function prune(int $sourceId): void {
        $source=$this->source($sourceId);$q=$this->db->prepare('SELECT * FROM jobs WHERE source_id=? ORDER BY created DESC,rowid DESC');$q->execute([$sourceId]);$jobs=$q->fetchAll(\PDO::FETCH_ASSOC);$keepJobs=[];$snapshots=[];$finished=[];
        foreach($jobs as $index=>$job){if($index<20)$keepJobs[$job['id']]=true;if(in_array($job['state'],['queued','running','awaiting_approval'],true)||$job['id']===$source['latest_plan']){$keepJobs[$job['id']]=true;$keepJobs[$job['snapshot']]=true;$snapshots[$job['snapshot']]=true;}if(in_array($job['state'],['succeeded','failed'],true)&&count($finished)<2){$finished[$job['snapshot']]=true;$snapshots[$job['snapshot']]=true;$keepJobs[$job['snapshot']]=true;}}
        $this->db->beginTransaction();try{
            $dropRecords=$this->db->prepare('DELETE FROM records WHERE job_id=?');$dropJob=$this->db->prepare('DELETE FROM jobs WHERE id=?');$dropReview=$this->db->prepare('DELETE FROM category_reviews WHERE job_id=?');$dropReviewJob=$this->db->prepare('DELETE FROM category_review_jobs WHERE job_id=?');$dropMembers=$this->db->prepare('DELETE FROM publication_members WHERE job_id=?');
            foreach($jobs as $index=>$job){
                if(!in_array($job['state'],['queued','running','awaiting_approval'],true))$dropMembers->execute([$job['id']]);
                if(!isset($snapshots[$job['id']]))$dropRecords->execute([$job['id']]);
                if($index>=2&&!in_array($job['state'],['queued','running','awaiting_approval'],true)){$dropReview->execute([$job['id']]);$dropReviewJob->execute([$job['id']]);}
                if(!isset($keepJobs[$job['id']]))$dropJob->execute([$job['id']]);
            }$this->db->commit();
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
        $this->db->query('PRAGMA wal_checkpoint(PASSIVE)')->fetchAll();
    }
}
