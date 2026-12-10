<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** Private, encrypted addition settings. Drafts cannot reach scheduled jobs. */
final class AdditionStore {
    private const KINDS = ['live','movie','series','episode'];
    private string $key;
    private array $jobContexts = [];
    private array $selectionContexts = [];
    public function __construct(private Store $store) {
        if (!class_exists(ImportOptions::class)) require_once __DIR__.'/ImportOptions.php';
        $this->key = (string) file_get_contents($store->directory.'/source.key');
        if (strlen($this->key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES) throw new \RuntimeException('MIRROR_ADDITION_STATE');
        foreach ([
            'CREATE TABLE IF NOT EXISTS addition_sources (source_id INTEGER PRIMARY KEY,revision INTEGER NOT NULL,defaults TEXT NOT NULL,FOREIGN KEY(source_id) REFERENCES sources(id) ON DELETE CASCADE)',
            'CREATE TABLE IF NOT EXISTS addition_source_items (source_id INTEGER NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,settings TEXT NOT NULL,PRIMARY KEY(source_id,kind,external_id),FOREIGN KEY(source_id) REFERENCES sources(id) ON DELETE CASCADE)',
            'CREATE TABLE IF NOT EXISTS addition_jobs (job_id TEXT PRIMARY KEY,revision TEXT NOT NULL,defaults TEXT NOT NULL,apply_existing INTEGER NOT NULL DEFAULT 0,FOREIGN KEY(job_id) REFERENCES jobs(id) ON DELETE CASCADE)',
            'CREATE TABLE IF NOT EXISTS addition_job_items (job_id TEXT NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,settings TEXT NOT NULL,PRIMARY KEY(job_id,kind,external_id),FOREIGN KEY(job_id) REFERENCES jobs(id) ON DELETE CASCADE)',
            'CREATE TABLE IF NOT EXISTS addition_drafts (id TEXT PRIMARY KEY,source_id INTEGER NOT NULL,job_id TEXT NOT NULL,plan_token TEXT NOT NULL,source_revision INTEGER NOT NULL,version INTEGER NOT NULL DEFAULT 1,defaults TEXT NOT NULL,apply_existing INTEGER NOT NULL DEFAULT 0,state TEXT NOT NULL DEFAULT "open",applied_job TEXT,updated INTEGER NOT NULL,FOREIGN KEY(source_id) REFERENCES sources(id) ON DELETE CASCADE,FOREIGN KEY(job_id) REFERENCES jobs(id) ON DELETE CASCADE)',
            'CREATE TABLE IF NOT EXISTS addition_draft_items (draft_id TEXT NOT NULL,kind TEXT NOT NULL,external_id TEXT NOT NULL,settings TEXT NOT NULL,PRIMARY KEY(draft_id,kind,external_id),FOREIGN KEY(draft_id) REFERENCES addition_drafts(id) ON DELETE CASCADE)',
        ] as $sql) $store->db->exec($sql);
    }
    private function query(string $sql,array $args=[]): \PDOStatement {$q=$this->store->db->prepare($sql);$q->execute($args);return $q;}
    private function seal(array $value,string $context): string {
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox(Store::json(['context'=>$context,'value'=>$value]),$nonce,$this->key));
    }
    private function open(string $value,string $context): array {
        $raw=base64_decode($value,true);if(!is_string($raw)||strlen($raw)<=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)throw new \RuntimeException('MIRROR_ADDITION_STATE');
        $plain=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$this->key);
        if($plain===false)throw new \RuntimeException('MIRROR_ADDITION_STATE');$data=json_decode($plain,true,32,JSON_THROW_ON_ERROR);
        if(($data['context']??null)!==$context||!is_array($data['value']??null))throw new \RuntimeException('MIRROR_ADDITION_STATE');return $data['value'];
    }
    private function profiles(array $value): array {
        if(array_diff(array_keys($value),self::KINDS))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');$out=[];
        foreach(self::KINDS as $kind){$p=$value[$kind]??[];if(!is_array($p))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');$out[$kind]=ImportOptions::normalize($kind,$p,false);}return $out;
    }
    private function identity(string $kind,string $id): void {if(!in_array($kind,self::KINDS,true)||!preg_match('/^(?:0|[1-9][0-9]{0,17})$/D',$id))throw new \InvalidArgumentException('MIRROR_ADDITION_ITEM');}
    private function secretKeys(string $kind): array {
        $fields=ImportOptions::describe()['kinds'][$kind]['fields']??[];$keys=[];foreach($fields as $field)if(!empty($field['secret']))$keys[]=$field['key'];return $keys;
    }
    private function publicProfile(string $kind,array $profile): array {
        $secrets=[];foreach($this->secretKeys($kind) as $key)if(isset($profile[$key])&&$profile[$key]!==''&&$profile[$key]!==[]){$secrets[]=$key;$profile[$key]=is_array($profile[$key])?[]:'';}
        return ['value'=>(object)$profile,'secret_fields'=>$secrets];
    }
    public function published(int $sourceId): array {
        $s=$this->store->source($sourceId);$r=$this->query('SELECT * FROM addition_sources WHERE source_id=?',[$sourceId])->fetch(\PDO::FETCH_ASSOC);
        $p=$this->profiles($r?$this->open($r['defaults'],$s['uuid'].'/defaults'):[]);$public=[];$secrets=[];
        foreach($p as $kind=>$profile){$r=$this->publicProfile($kind,$profile);$public[$kind]=$r['value'];$secrets[$kind]=$r['secret_fields'];}
        return ['defaults'=>$public,'default_secret_fields'=>$secrets,'revision'=>(int)($this->query('SELECT revision FROM addition_sources WHERE source_id=?',[$sourceId])->fetchColumn()?:0)];
    }
    private function context(string $id,bool $open=true): array {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \InvalidArgumentException('MIRROR_ADDITION_DRAFT');
        $d=$this->query('SELECT * FROM addition_drafts WHERE id=?',[$id])->fetch(\PDO::FETCH_ASSOC);if(!$d)throw new \RuntimeException('MIRROR_ADDITION_DRAFT');
        $s=$this->store->source((int)$d['source_id']);$j=$this->store->rawJob($d['job_id']);
        if(($open&&$d['state']!=='open')||(int)$s['revision']!==(int)$d['source_revision']||(int)$j['revision']!==(int)$s['revision']||$s['latest_plan']!==$j['id']||$j['operation']!=='preview'||$j['state']!=='succeeded'||!hash_equals((string)$j['token'],$d['plan_token']))throw new \RuntimeException('MIRROR_ADDITION_STALE');
        return [$d,$s,$j];
    }
    private function publicDraft(array $d,array $s): array {
        $profiles=$this->profiles($this->open($d['defaults'],$s['uuid'].'/defaults'));$values=[];$secrets=[];
        foreach($profiles as $kind=>$profile){$r=$this->publicProfile($kind,$profile);$values[$kind]=$r['value'];$secrets[$kind]=$r['secret_fields'];}
        $job=$this->store->rawJob($d['job_id']);$selection=$this->selection($job,$profiles,'addition_draft_items','draft_id',$d['id'],$s['uuid']);
        return ['draft'=>$d['id'],'version'=>(int)$d['version'],'source_id'=>(int)$d['source_id'],'job_id'=>$d['job_id'],'defaults'=>$values,'default_secret_fields'=>$secrets,'apply_existing'=>(bool)$d['apply_existing'],'state'=>$d['state'],'applied_job'=>$d['applied_job'],'selection'=>$this->publicSelection($selection)];
    }
    public function draft(int $sourceId,string $jobId,string $token): array {
        $this->store->db->exec('BEGIN IMMEDIATE');try{
            $s=$this->store->source($sourceId);$j=$this->store->rawJob($jobId);
            if((int)$j['source_id']!==$sourceId||$s['latest_plan']!==$j['id']||$j['operation']!=='preview'||$j['state']!=='succeeded'||(int)$j['revision']!==(int)$s['revision']||$token===''||!hash_equals((string)$j['token'],$token))throw new \RuntimeException('MIRROR_ADDITION_STALE');
            $d=$this->query('SELECT * FROM addition_drafts WHERE source_id=? AND job_id=? AND state="open" ORDER BY updated DESC LIMIT 1',[$sourceId,$jobId])->fetch(\PDO::FETCH_ASSOC);
            if(!$d){$id=bin2hex(random_bytes(16));$r=$this->query('SELECT defaults FROM addition_sources WHERE source_id=?',[$sourceId])->fetchColumn();$sealed=$r?:$this->seal($this->profiles([]),$s['uuid'].'/defaults');
                $this->query('INSERT INTO addition_drafts(id,source_id,job_id,plan_token,source_revision,defaults,updated) VALUES(?,?,?,?,?,?,?)',[$id,$sourceId,$jobId,$token,$s['revision'],$sealed,time()]);
                $this->query('INSERT INTO addition_draft_items SELECT ?,kind,external_id,settings FROM addition_source_items WHERE source_id=?',[$id,$sourceId]);$d=$this->query('SELECT * FROM addition_drafts WHERE id=?',[$id])->fetch(\PDO::FETCH_ASSOC);
            }
            $this->store->db->exec('COMMIT');return $this->publicDraft($d,$s);
        }catch(\Throwable $e){$this->store->db->exec('ROLLBACK');throw $e;}
    }
    private function keepSecrets(string $kind,array $profile,array $old,array $clear): array {
        if(!array_is_list($clear)||array_diff($clear,$this->secretKeys($kind)))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        foreach($this->secretKeys($kind) as $key)if(array_key_exists($key,$profile)&&in_array($profile[$key],['',[]],true)&&!in_array($key,$clear,true)){
            if(array_key_exists($key,$old))$profile[$key]=$old[$key];else unset($profile[$key]);
        }return $profile;
    }
    public function save(array $input,?\PDO $target=null): array {
        $this->store->db->exec('BEGIN IMMEDIATE');try{
            if(array_diff(array_keys($input),['draft','version','defaults','items','clear_default_secrets','apply_existing']))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
            [$d,$s,$job]=$this->context((string)($input['draft']??''));
            if(!is_int($input['version']??null)||$input['version']!==(int)$d['version'])throw new \RuntimeException('MIRROR_ADDITION_STALE');
            $profiles=$this->profiles($this->open($d['defaults'],$s['uuid'].'/defaults'));
            if(array_key_exists('defaults',$input)){
                if(!is_array($input['defaults'])||array_diff(array_keys($input['defaults']),self::KINDS))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
                $clear=$input['clear_default_secrets']??[];if(!is_array($clear)||array_diff(array_keys($clear),self::KINDS))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');$next=[];
                foreach(self::KINDS as $kind){$p=$input['defaults'][$kind]??[];if(!is_array($p))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');$next[$kind]=$this->keepSecrets($kind,$p,$profiles[$kind],$clear[$kind]??[]);}$profiles=$this->profiles($next);
            }
            $items=$input['items']??[];if(!is_array($items)||!array_is_list($items)||count($items)>50)throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');$seen=[];
            foreach($items as $item){
                if(!is_array($item)||array_diff(array_keys($item),['kind','id','settings','clear_secrets'])||!is_string($item['kind']??null)||!is_string($item['id']??null)||!array_key_exists('settings',$item))throw new \InvalidArgumentException('MIRROR_ADDITION_ITEM');
                $kind=$item['kind'];$id=$item['id'];$this->identity($kind,$id);$key=$kind.':'.$id;if(isset($seen[$key])||!$this->store->recordById($job['snapshot'],$kind,$id))throw new \InvalidArgumentException('MIRROR_ADDITION_ITEM');$seen[$key]=true;
                if($item['settings']===null){$this->query('DELETE FROM addition_draft_items WHERE draft_id=? AND kind=? AND external_id=?',[$d['id'],$kind,$id]);continue;}
                if(!is_array($item['settings']))throw new \InvalidArgumentException('MIRROR_ADDITION_ITEM');$prior=$this->query('SELECT settings FROM addition_draft_items WHERE draft_id=? AND kind=? AND external_id=?',[$d['id'],$kind,$id])->fetchColumn();
                $old=$prior?$this->open($prior,$s['uuid'].'/'.$key):[];$p=ImportOptions::normalize($kind,$this->keepSecrets($kind,$item['settings'],$old,$item['clear_secrets']??[]),true);
                if(strlen(Store::json($p))>65536)throw new \InvalidArgumentException('MIRROR_ADDITION_LIMIT');
                $this->query('INSERT INTO addition_draft_items VALUES(?,?,?,?) ON CONFLICT(draft_id,kind,external_id) DO UPDATE SET settings=excluded.settings',[$d['id'],$kind,$id,$this->seal($p,$s['uuid'].'/'.$key)]);
            }
            if((int)$this->query('SELECT COUNT(*) FROM addition_draft_items WHERE draft_id=?',[$d['id']])->fetchColumn()>5000)throw new \InvalidArgumentException('MIRROR_ADDITION_LIMIT');
            foreach($profiles as $kind=>$p)if($target!==null&&($p['include']??true))ImportOptions::validate($target,$kind,$p);
            if($target!==null)foreach($this->query('SELECT * FROM addition_draft_items WHERE draft_id=?',[$d['id']])->fetchAll(\PDO::FETCH_ASSOC) as $item){if(!$this->store->recordById($job['snapshot'],$item['kind'],$item['external_id']))continue;$effective=ImportOptions::effective($profiles[$item['kind']],$this->open($item['settings'],$s['uuid'].'/'.$item['kind'].':'.$item['external_id']));if($effective['include']??true)ImportOptions::validate($target,$item['kind'],$effective);}
            $apply=$input['apply_existing']??(bool)$d['apply_existing'];if(!is_bool($apply))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
            $sealedDefaults=$this->seal($profiles,$s['uuid'].'/defaults');
            $size=(int)$this->query('SELECT COALESCE(SUM(length(settings)),0) FROM addition_draft_items WHERE draft_id=?',[$d['id']])->fetchColumn()+strlen($sealedDefaults);
            if($size>32*1024*1024)throw new \InvalidArgumentException('MIRROR_ADDITION_LIMIT');
            $this->query('UPDATE addition_drafts SET defaults=?,apply_existing=?,version=version+1,updated=? WHERE id=?',[$sealedDefaults,(int)$apply,time(),$d['id']]);
            $d=$this->query('SELECT * FROM addition_drafts WHERE id=?',[$d['id']])->fetch(\PDO::FETCH_ASSOC);$this->store->db->exec('COMMIT');return $this->publicDraft($d,$s);
        }catch(\Throwable $e){$this->store->db->exec('ROLLBACK');throw $e;}
    }
    public function items(array $input,?\PDO $target=null): array {
        if(array_diff(array_keys($input),['draft','kind','offset','limit','search','category','customized']))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        [$d,$s,$j]=$this->context((string)($input['draft']??''));$kind=$input['kind']??'all';if(!in_array($kind,['all',...self::KINDS],true))throw new \InvalidArgumentException('MIRROR_ADDITION_ITEM');
        $offset=$input['offset']??0;$limit=$input['limit']??25;$search=$input['search']??'';$category=$input['category']??'';$custom=$input['customized']??false;
        if(!is_int($offset)||$offset<0||$offset>2000000||!is_int($limit)||$limit<1||$limit>50||!is_string($search)||mb_strlen($search)>100||!is_string($category)||strlen($category)>18||!is_bool($custom))throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        $sql=' FROM records r LEFT JOIN addition_draft_items x ON x.draft_id=? AND x.kind=r.kind AND x.external_id=r.external_id WHERE r.job_id=? AND r.kind IN ("live","movie","series","episode")';$args=[$d['id'],$j['snapshot']];
        if($kind!=='all'){$sql.=' AND r.kind=?';$args[]=$kind;}if($search!==''){$sql.=' AND instr(lower(json_extract(r.data,"$.name")),lower(?))>0';$args[]=$search;}
        if($category!==''){$sql.=' AND EXISTS(SELECT 1 FROM json_each(json_extract(r.data,"$.categories")) c WHERE CAST(c.value AS TEXT)=?)';$args[]=$category;}if($custom)$sql.=' AND x.settings IS NOT NULL';
        $total=(int)$this->query('SELECT COUNT(*)'.$sql,$args)->fetchColumn();$q=$this->store->db->prepare('SELECT r.*,x.settings AS custom_settings'.$sql.' ORDER BY CASE r.kind WHEN "live" THEN 0 WHEN "movie" THEN 1 WHEN "series" THEN 2 ELSE 3 END,r.position,r.external_id LIMIT ? OFFSET ?');
        foreach($args as $i=>$arg)$q->bindValue($i+1,$arg);$q->bindValue(count($args)+1,$limit,\PDO::PARAM_INT);$q->bindValue(count($args)+2,$offset,\PDO::PARAM_INT);$q->execute();
        $profiles=$this->profiles($this->open($d['defaults'],$s['uuid'].'/defaults'));$items=[];$selection=$this->selection($j,$profiles,'addition_draft_items','draft_id',$d['id'],$s['uuid']);
        foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $r){$item=json_decode($r['data'],true,32,JSON_THROW_ON_ERROR);$custom=$r['custom_settings']?$this->open($r['custom_settings'],$s['uuid'].'/'.$r['kind'].':'.$r['external_id']):[];$effective=ImportOptions::effective($profiles[$r['kind']],$custom);$origins=[];foreach($effective as $key=>$_)$origins[$key]=array_key_exists($key,$custom)?'item':'default';$p=$this->publicProfile($r['kind'],$custom);$e=$this->publicProfile($r['kind'],$effective);$existing=false;
            if($target!==null){$check=$target->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='catalog_mirror_items'");$check->execute();if((int)$check->fetchColumn()){$check=$target->prepare('SELECT COUNT(*) FROM catalog_mirror_items WHERE source_uuid=? AND kind=? AND external_id=?');$check->execute([$s['uuid'],$r['kind'],$r['external_id']]);$existing=(bool)$check->fetchColumn();}}
            $parentExcluded=$r['kind']==='episode'&&!($selection['series'][$item['parent']??'']??false);$included=($effective['include']??true)&&!$parentExcluded;
            if($parentExcluded){$effective['include']=false;$e=$this->publicProfile($r['kind'],$effective);$origins['include']='parent';}
            $items[]=['kind'=>$r['kind'],'id'=>$r['external_id'],'name'=>$item['name'],'position'=>(int)$r['position'],'categories'=>$item['categories']??[],'settings'=>$p['value'],'effective'=>$e['value'],'secret_fields'=>$p['secret_fields'],'effective_secret_fields'=>$e['secret_fields'],'origins'=>(object)$origins,'existing'=>$existing,'included'=>$included,'parent_excluded'=>$parentExcluded];
        }return ['draft'=>$d['id'],'version'=>(int)$d['version'],'offset'=>$offset,'limit'=>$limit,'total'=>$total,'items'=>$items,'selection'=>$this->publicSelection($selection)];
    }
    /** Called inside Store::queue's existing BEGIN IMMEDIATE transaction. */
    public function prepareApply(string $id,int $version): array {
        if(preg_match('/^[a-f0-9]{32}$/D',$id)){
            $applied=$this->query('SELECT * FROM addition_drafts WHERE id=? AND state="applied"',[$id])->fetch(\PDO::FETCH_ASSOC);
            if($applied&&$version===(int)$applied['version'])return ['draft'=>$applied,'source'=>$this->store->source((int)$applied['source_id']),'preview'=>$this->store->rawJob($applied['job_id'])];
        }
        [$d,$s,$j]=$this->context($id,false);if($version!==(int)$d['version'])throw new \RuntimeException('MIRROR_ADDITION_STALE');
        $profiles=$this->profiles($this->open($d['defaults'],$s['uuid'].'/defaults'));if($this->selection($j,$profiles,'addition_draft_items','draft_id',$d['id'],$s['uuid'])['included']===0)throw new \RuntimeException('MIRROR_ADDITION_EMPTY');
        return ['draft'=>$d,'source'=>$s,'preview'=>$j];
    }
    public function publishAndFreeze(array $context,string $jobId): void {
        $d=$context['draft'];$s=$context['source'];$revision=(int)($this->query('SELECT revision FROM addition_sources WHERE source_id=?',[$s['id']])->fetchColumn()?:0)+1;
        $size=strlen($d['defaults'])+(int)$this->query('SELECT COALESCE(SUM(length(settings)),0) FROM addition_draft_items WHERE draft_id=?',[$d['id']])->fetchColumn();
        $size+=(int)$this->query('SELECT COALESCE(SUM(length(defaults)),0) FROM addition_sources WHERE source_id<>?',[$s['id']])->fetchColumn();
        $size+=(int)$this->query('SELECT COALESCE(SUM(length(settings)),0) FROM addition_source_items WHERE source_id<>?',[$s['id']])->fetchColumn();
        if($size>48*1024*1024)throw new \InvalidArgumentException('MIRROR_ADDITION_LIMIT');
        $this->query('INSERT INTO addition_sources VALUES(?,?,?) ON CONFLICT(source_id) DO UPDATE SET revision=excluded.revision,defaults=excluded.defaults',[$s['id'],$revision,$d['defaults']]);
        $this->query('DELETE FROM addition_source_items WHERE source_id=?',[$s['id']]);$this->query('INSERT INTO addition_source_items SELECT ?,kind,external_id,settings FROM addition_draft_items WHERE draft_id=?',[$s['id'],$d['id']]);
        $this->freezePublished((int)$s['id'],$jobId,(bool)$d['apply_existing']);
        $this->query('UPDATE addition_drafts SET state="applied",applied_job=?,updated=? WHERE id=?',[$jobId,time(),$d['id']]);
    }
    public function freezePublished(int $sourceId,string $jobId,bool $applyExisting=false): void {
        unset($this->jobContexts[$jobId]);
        $this->selectionContexts=[];
        $s=$this->store->source($sourceId);$p=$this->query('SELECT * FROM addition_sources WHERE source_id=?',[$sourceId])->fetch(\PDO::FETCH_ASSOC);$sealed=$p['defaults']??$this->seal($this->profiles([]),$s['uuid'].'/defaults');
        $this->query('INSERT OR REPLACE INTO addition_jobs VALUES(?,?,?,?)',[$jobId,$s['uuid'].':'.($p['revision']??0),$sealed,(int)$applyExisting]);
        $this->query('DELETE FROM addition_job_items WHERE job_id=?',[$jobId]);$this->query('INSERT INTO addition_job_items SELECT ?,kind,external_id,settings FROM addition_source_items WHERE source_id=?',[$jobId,$sourceId]);
    }
    public function options(array $job,string $kind,string $id): array {
        $this->identity($kind,$id);
        if(!array_key_exists($job['id'],$this->jobContexts)){
            $s=$this->store->source((int)$job['source_id']);$j=$this->query('SELECT * FROM addition_jobs WHERE job_id=?',[$job['id']])->fetch(\PDO::FETCH_ASSOC);
            $this->jobContexts[$job['id']]=$j?['source'=>$s,'job'=>$j,'profiles'=>$this->profiles($this->open($j['defaults'],$s['uuid'].'/defaults'))]:null;
        }
        $context=$this->jobContexts[$job['id']];if($context===null)return ['profile'=>[],'apply_existing'=>false,'revision'=>'legacy'];$s=$context['source'];$j=$context['job'];$profiles=$context['profiles'];
        $sealed=$this->query('SELECT settings FROM addition_job_items WHERE job_id=? AND kind=? AND external_id=?',[$job['id'],$kind,$id])->fetchColumn();$override=$sealed?$this->open($sealed,$s['uuid'].'/'.$kind.':'.$id):[];
        $profile=ImportOptions::effective($profiles[$kind],$override);
        if($kind==='episode'){$record=$this->store->recordById($job['snapshot'],$kind,$id);$parent=$record['parent']??null;if($parent!==null&&!($this->options($job,'series',$parent)['profile']['include']??true))$profile['include']=false;}
        return ['profile'=>$profile,'apply_existing'=>(bool)$j['apply_existing'],'revision'=>$j['revision']];
    }
    public function configured(array $job): bool {
        $s=$this->store->source((int)$job['source_id']);$j=$this->query('SELECT defaults FROM addition_jobs WHERE job_id=?',[$job['id']])->fetchColumn();if(!$j)return false;
        foreach($this->profiles($this->open($j,$s['uuid'].'/defaults')) as $profile)if($profile!==[])return true;
        return (int)$this->query('SELECT COUNT(*) FROM addition_job_items WHERE job_id=?',[$job['id']])->fetchColumn()>0;
    }
    private function publicSelection(array $selection): array {
        return ['included'=>$selection['included'],'excluded'=>$selection['excluded'],'total'=>$selection['total'],'kinds'=>$selection['kinds']];
    }
    /** Only small, nonsecret selection/routing facts are retained while scanning. */
    private function selection(array $job,array $profiles,string $table,string $owner,string $id,string $uuid,?\PDO $target=null,bool $applyExisting=false): array {
        if(!in_array($table,['addition_draft_items','addition_job_items'],true)||!in_array($owner,['draft_id','job_id'],true))throw new \RuntimeException('MIRROR_ADDITION_STATE');
        $overrides=[];$q=$this->query('SELECT kind,external_id,settings FROM '.$table.' WHERE '.$owner.'=?',[$id]);
        while($r=$q->fetch(\PDO::FETCH_ASSOC)){$p=$this->open($r['settings'],$uuid.'/'.$r['kind'].':'.$r['external_id']);$facts=[];foreach(['include','category_mode'] as $key)if(array_key_exists($key,$p))$facts[$key]=$p[$key];$overrides[$r['kind'].':'.$r['external_id']]=$facts;}
        $applied=[];
        if($target!==null){
            $tables=$target->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('catalog_mirror_items','catalog_mirror_local_state')")->fetchAll(\PDO::FETCH_COLUMN);
            if(in_array('catalog_mirror_items',$tables,true)){
                $ledger=in_array('catalog_mirror_local_state',$tables,true);
                $sql='SELECT m.kind,m.external_id,'.($ledger?'l.state_json':'NULL').' AS state_json FROM catalog_mirror_items m LEFT JOIN streams s ON m.target_table="streams" AND s.id=m.target_id LEFT JOIN streams_series t ON m.target_table="streams_series" AND t.id=m.target_id '.($ledger?'LEFT JOIN catalog_mirror_local_state l ON l.source_uuid=m.source_uuid AND l.kind=m.kind AND l.external_id=m.external_id AND l.target_id=m.target_id ':'').'WHERE m.source_uuid=? AND m.kind IN ("live","movie","series","episode") AND (s.id IS NOT NULL OR t.id IS NOT NULL)';
                $q=$target->prepare($sql);$q->execute([$uuid]);while($r=$q->fetch(\PDO::FETCH_ASSOC)){$state=$r['state_json']?json_decode($r['state_json'],true,32,JSON_THROW_ON_ERROR):[];$applied[$r['kind'].':'.$r['external_id']]=$state['routing']['category_mode']??'source';}
            }
        }
        $result=['included'=>0,'excluded'=>0,'total'=>0,'kinds'=>[],'required'=>[],'series'=>[],'replace'=>false];foreach(self::KINDS as $kind)$result['kinds'][$kind]=['included'=>0,'excluded'=>0,'total'=>0];
        $q=$this->query('SELECT kind,external_id,json_extract(data,"$.parent") AS parent,json_extract(data,"$.categories") AS categories FROM records WHERE job_id=? AND kind IN ("live","movie","series","episode") ORDER BY CASE kind WHEN "series" THEN 0 WHEN "live" THEN 1 WHEN "movie" THEN 2 ELSE 3 END,position,external_id',[$job['snapshot']]);
        while($r=$q->fetch(\PDO::FETCH_ASSOC)){
            $kind=$r['kind'];$key=$kind.':'.$r['external_id'];$profile=ImportOptions::effective($profiles[$kind],$overrides[$key]??[]);$included=$profile['include']??true;
            if($kind==='series')$result['series'][$r['external_id']]=$included;
            if($kind==='episode'&&!($result['series'][$r['parent']]??false))$included=false;
            $result['total']++;$result['kinds'][$kind]['total']++;$result[$included?'included':'excluded']++;$result['kinds'][$kind][$included?'included':'excluded']++;
            if(!$included)continue;
            $mode=$profile['category_mode']??'source';if(array_key_exists($key,$applied)&&!($applyExisting&&array_key_exists('category_mode',$profile)))$mode=$applied[$key];
            if($mode==='replace'){$result['replace']=true;continue;}
            $categoryKind='category_'.($kind==='episode'?'series':$kind);$categories=json_decode((string)($r['categories']??'[]'),true)?:['0'];foreach($categories as $category)$result['required'][$categoryKind.':'.$category]=true;
        }
        $parents=[];$q=$this->query('SELECT kind,external_id,json_extract(data,"$.parent") AS parent FROM records WHERE job_id=? AND kind IN ("category_live","category_movie","category_series")',[$job['snapshot']]);
        while($r=$q->fetch(\PDO::FETCH_ASSOC))$parents[$r['kind'].':'.$r['external_id']]=$r['parent']===null?null:$r['kind'].':'.$r['parent'];
        foreach(array_keys($result['required']) as $key){$seen=[];while(($parent=$parents[$key]??null)!==null){if(isset($seen[$parent]))throw new \RuntimeException('MIRROR_SOURCE_CATEGORY');$seen[$parent]=true;$result['required'][$parent]=true;$key=$parent;}}
        return $result;
    }
    private function jobSelection(array $job,?\PDO $target=null): array {
        $key=$job['id'].':'.($target===null?'none':spl_object_id($target));if(isset($this->selectionContexts[$key]))return $this->selectionContexts[$key];
        $s=$this->store->source((int)$job['source_id']);$j=$this->query('SELECT * FROM addition_jobs WHERE job_id=?',[$job['id']])->fetch(\PDO::FETCH_ASSOC);
        $profiles=$this->profiles($j?$this->open($j['defaults'],$s['uuid'].'/defaults'):[]);
        return $this->selectionContexts[$key]=$this->selection($job,$profiles,'addition_job_items','job_id',$job['id'],$s['uuid'],$target,(bool)($j['apply_existing']??false));
    }
    public function summary(array $job): array {return $this->publicSelection($this->jobSelection($job));}
    public function categoryRequired(array $job,array $category,?\PDO $target=null): bool {
        if(!$this->configured($job))return true;$selection=$this->jobSelection($job,$target);
        if($selection['excluded']===0&&!$selection['replace'])return true;
        return isset($selection['required'][$category['kind'].':'.$category['id']]);
    }
    public function preflight(array $job,\PDO $target): void {
        $cursor=[];do{$cursor=$this->preflightChunk($job,$target,$cursor,INF,1000);}while(!$cursor['complete']);
    }
    /** Validate the complete frozen selection without repeating completed pages. */
    public function preflightChunk(array $job,\PDO $target,array $cursor,float $deadline,int $limit,bool $forcedProxy=false): array {
        $kindIndex=(int)($cursor['kind']??0);$offset=(int)($cursor['offset']??0);$processed=0;$safe=(bool)($cursor['proxy_safe']??true);$limit=max(1,$limit);$validated=[];
        if(!$this->configured($job))return ['complete'=>true,'kind'=>count(self::KINDS),'offset'=>0,'processed'=>0,'proxy_safe'=>false];
        while($kindIndex<count(self::KINDS)&&$processed<$limit&&microtime(true)<$deadline){
            $kind=self::KINDS[$kindIndex];$rows=$this->store->records($job['snapshot'],$kind,$offset,min(1000,$limit-$processed));
            if(!$rows){$kindIndex++;$offset=0;continue;}
            foreach($rows as $item){
                if($processed>0&&microtime(true)>=$deadline)break;
                $profile=$this->options($job,$kind,$item['id'])['profile'];
                if($profile['include']??true){
                    $direct=$kind!=='series'&&($profile['mode']??'direct')==='direct';$safe=$safe&&!$direct;
                    if($forcedProxy&&$direct)throw new \RuntimeException('MIRROR_PROXY_REQUIRED');
                    // Identical defaults may cover tens of thousands of rows.
                    // Cache only this invocation; later ticks recheck live references.
                    $fingerprint=$kind.':'.hash('sha256',Store::json($profile));
                    if(!isset($validated[$fingerprint])){ImportOptions::validate($target,$kind,$profile);$validated[$fingerprint]=true;}
                }
                $offset++;$processed++;
            }
        }
        return ['complete'=>$kindIndex>=count(self::KINDS),'kind'=>$kindIndex,'offset'=>$offset,'processed'=>$processed,'proxy_safe'=>$safe];
    }
    public function sourceConfigured(int $sourceId): bool {
        $s=$this->store->source($sourceId);$sealed=$this->query('SELECT defaults FROM addition_sources WHERE source_id=?',[$sourceId])->fetchColumn();
        if($sealed)foreach($this->profiles($this->open($sealed,$s['uuid'].'/defaults')) as $p)if($p!==[])return true;
        return (int)$this->query('SELECT COUNT(*) FROM addition_source_items WHERE source_id=?',[$sourceId])->fetchColumn()>0;
    }
    public function assertProxy(array $job): void {
        foreach(['live','movie','episode'] as $kind){$offset=0;do{$rows=$this->store->records($job['snapshot'],$kind,$offset,100);foreach($rows as $item){$p=$this->options($job,$kind,$item['id'])['profile'];if(($p['include']??true)&&($p['mode']??'direct')==='direct')throw new \RuntimeException('MIRROR_PROXY_REQUIRED');}$offset+=count($rows);}while(count($rows)===100);}
    }
    public function validateDraft(string $id,int $version,\PDO $target,bool $forcedProxy=false): array {
        $context=$this->prepareApply($id,$version);$d=$context['draft'];$s=$context['source'];$j=$context['preview'];if($d['applied_job'])return $context;
        $profiles=$this->profiles($this->open($d['defaults'],$s['uuid'].'/defaults'));
        foreach(self::KINDS as $kind){$offset=0;do{$rows=$this->store->records($j['snapshot'],$kind,$offset,100);foreach($rows as $item){
            $sealed=$this->query('SELECT settings FROM addition_draft_items WHERE draft_id=? AND kind=? AND external_id=?',[$id,$kind,$item['id']])->fetchColumn();
            $override=$sealed?$this->open($sealed,$s['uuid'].'/'.$kind.':'.$item['id']):[];$p=ImportOptions::effective($profiles[$kind],$override);
            if($kind==='episode'){$parentId=$item['parent'];$parentSealed=$this->query('SELECT settings FROM addition_draft_items WHERE draft_id=? AND kind="series" AND external_id=?',[$id,$parentId])->fetchColumn();$parentProfile=ImportOptions::effective($profiles['series'],$parentSealed?$this->open($parentSealed,$s['uuid'].'/series:'.$parentId):[]);if(!($parentProfile['include']??true))$p['include']=false;}
            if(!($p['include']??true))continue;ImportOptions::validate($target,$kind,$p);
            if($forcedProxy&&$kind!=='series'&&($p['mode']??'direct')==='direct')throw new \RuntimeException('MIRROR_PROXY_REQUIRED');
        }$offset+=count($rows);}while(count($rows)===100);}
        return $context;
    }
    public function exportSource(int $sourceId): array {
        $s=$this->store->source($sourceId);$p=$this->query('SELECT revision,defaults FROM addition_sources WHERE source_id=?',[$sourceId])->fetch(\PDO::FETCH_ASSOC);
        return ['revision'=>(int)($p['revision']??0),'defaults'=>$p['defaults']??$this->seal($this->profiles([]),$s['uuid'].'/defaults'),'items'=>$this->query('SELECT kind,external_id,settings FROM addition_source_items WHERE source_id=? ORDER BY kind,external_id',[$sourceId])->fetchAll(\PDO::FETCH_ASSOC)];
    }
    public function restoreSource(int $sourceId,array $data): void {
        $s=$this->store->source($sourceId);if(array_keys($data)!==['revision','defaults','items']||!is_int($data['revision'])||$data['revision']<0||!is_string($data['defaults'])||!is_array($data['items'])||!array_is_list($data['items'])||count($data['items'])>5000)throw new \RuntimeException('MIRROR_RECOVERY');
        $this->profiles($this->open($data['defaults'],$s['uuid'].'/defaults'));$seen=[];
        foreach($data['items'] as $r){if(!is_array($r)||array_keys($r)!==['kind','external_id','settings']||!is_string($r['kind'])||!is_string($r['external_id'])||!is_string($r['settings']))throw new \RuntimeException('MIRROR_RECOVERY');$this->identity($r['kind'],$r['external_id']);$key=$r['kind'].':'.$r['external_id'];if(isset($seen[$key]))throw new \RuntimeException('MIRROR_RECOVERY');$seen[$key]=true;ImportOptions::normalize($r['kind'],$this->open($r['settings'],$s['uuid'].'/'.$key),true);}
        $this->query('INSERT INTO addition_sources VALUES(?,?,?)',[$sourceId,$data['revision'],$data['defaults']]);foreach($data['items'] as $r)$this->query('INSERT INTO addition_source_items VALUES(?,?,?,?)',[$sourceId,$r['kind'],$r['external_id'],$r['settings']]);
    }
}
