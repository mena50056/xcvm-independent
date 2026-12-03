<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Additive conversion with new identifiers and explicit cross-table references. */
final class Conversion {
    private \PDO $db;
    public function __construct(private Stage $source,private TargetDatabase $target,private string $file) {
        if(is_link($file)||!is_dir(dirname($file))||is_link(dirname($file)))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');$mask=umask(0077);
        try{$this->db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($file,0600);$this->db->exec('PRAGMA synchronous=FULL;PRAGMA journal_mode=WAL;CREATE TABLE IF NOT EXISTS converted(target TEXT NOT NULL,old_id TEXT NOT NULL,n INTEGER NOT NULL,body TEXT NOT NULL,existing_id INTEGER,new_id INTEGER,identity_key TEXT,PRIMARY KEY(target,old_id));CREATE INDEX IF NOT EXISTS converted_order ON converted(target,n);CREATE TABLE IF NOT EXISTS legacy_types(old_id TEXT PRIMARY KEY,type INTEGER);CREATE TABLE IF NOT EXISTS legacy_outputs(old_id TEXT NOT NULL,output INTEGER NOT NULL,PRIMARY KEY(old_id,output));');$columns=array_column($this->db->query('PRAGMA table_info(converted)')->fetchAll(\PDO::FETCH_ASSOC),'name');if(!in_array('identity_key',$columns,true))$this->db->exec('ALTER TABLE converted ADD COLUMN identity_key TEXT');$this->db->exec('CREATE INDEX IF NOT EXISTS converted_identity ON converted(target,identity_key)');}finally{umask($mask);}
    }
    private static function key(mixed $id): string {if(!is_int($id)&&!is_string($id)||trim((string)$id)===''||strlen((string)$id)>128||(string)$id==='0')throw new \RuntimeException('MIGRATION_SOURCE_ID');return trim((string)$id);}
    private function body(array $row): string {$json=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);if(strlen($json)>65536&&disk_free_space(dirname($this->file))<1073741824+strlen($json)*4)throw new \RuntimeException('MIGRATION_DISK_SPACE');return $json;}
    private function rowExists(string $table,string $id): bool {$q=$this->db->prepare('SELECT 1 FROM converted WHERE target=? AND old_id=?');$q->execute([$table,$id]);return (bool)$q->fetchColumn();}
    private function external(array $links): array {
        if(count($links)>count(Profiles::TABLES))throw new \RuntimeException('MIGRATION_LINKS');$out=[];foreach($links as $table=>$ids){if(!in_array($table,Profiles::TABLES,true)||!is_array($ids)||count($ids)>1000)throw new \RuntimeException('MIGRATION_LINKS');foreach($ids as $old=>$new){$old=self::key((string)$old);if(!is_int($new)||$new<1||!$this->target->exists($table,$new))throw new \RuntimeException('MIGRATION_LINKS');$out[$table][$old]=$new;}}return $out;
    }
    public function prepare(string $profile,array $mapping,array $links=[],?\Closure $progress=null,array $masterOptions=[]): array {
        if($profile==='xtream_master')return $this->prepareMaster($mapping,$links,$progress,$masterOptions);
        if($masterOptions)throw new \RuntimeException('MIGRATION_MASTER_POLICY');
        if(!in_array($profile,['horus','xcvm','xui','xtream','custom'],true)||!$mapping||count($mapping)>count(Profiles::TABLES))throw new \RuntimeException('MIGRATION_MAPPING');$schema=$this->target->schema();$inventory=array_column($this->source->inventory(),null,'name');$links=$this->external($links);$used=[];$tables=[];$errors=[];$missing=[];$streamTypes=[];
        foreach($mapping as $source=>$map){$source=Stage::identifier($source);$target=$map['target']??'';$columns=$map['columns']??[];if(!isset($inventory[$source],$schema[$target])||!is_array($columns)||count($columns)>1024||!in_array($target,Profiles::TABLES,true)||isset($used[$target]))throw new \RuntimeException('MIGRATION_MAPPING');$used[$target]=true;$pk=$schema[$target]['primary'];
            foreach($columns as $field=>$column)if(!isset($schema[$target]['columns'][$field])||!Profiles::allowedColumn($target,$field)||!is_string($column)||!in_array($column,$inventory[$source]['columns'],true))throw new \RuntimeException('MIGRATION_MAPPING_COLUMN');if(!isset($columns[$pk]))throw new \RuntimeException('MIGRATION_SOURCE_ID');
        }
        $this->target->writable(array_keys($used));$fingerprint=$this->target->fingerprint(array_keys($used));$this->db->exec('DELETE FROM converted;DELETE FROM legacy_types;DELETE FROM legacy_outputs');$this->db->beginTransaction();
        try{
            if($profile==='xtream'){
                $types=$this->db->prepare('INSERT INTO legacy_types VALUES(?,?)');foreach($mapping as $source=>$map)if($map['target']==='streams')foreach($this->source->rows($source) as $row){$id=$row[$map['columns'][$schema['streams']['primary']]]??null;$type=$row[$map['columns']['type']??'type']??null;$types->execute([self::key($id),(int)$type]);}
                if(isset($inventory['user_output'])){$formats=$this->db->prepare('INSERT OR IGNORE INTO legacy_outputs VALUES(?,?)');foreach($this->source->rows('user_output') as $row)if(isset($row['user_id'],$row['access_output_id'])&&in_array((int)$row['access_output_id'],[1,2,3],true))$formats->execute([(string)$row['user_id'],(int)$row['access_output_id']]);}
            }
            $typeLookup=$this->db->prepare('SELECT type FROM legacy_types WHERE old_id=?');$streamTypes=static function(string $id)use($typeLookup):?int{$typeLookup->execute([$id]);$v=$typeLookup->fetchColumn();return $v===false?null:(int)$v;};$outputLookup=$this->db->prepare('SELECT output FROM legacy_outputs WHERE old_id=? ORDER BY output');$outputs=static function(string $id)use($outputLookup):array{$outputLookup->execute([$id]);return array_map('intval',$outputLookup->fetchAll(\PDO::FETCH_COLUMN));};
            $insert=$this->db->prepare('INSERT INTO converted(target,old_id,n,body,existing_id,identity_key) VALUES(?,?,?,?,?,?)');$identityLookup=$this->db->prepare('SELECT 1 FROM converted WHERE target=? AND identity_key=? AND existing_id IS NULL LIMIT 1');$read=0;
            foreach($mapping as $source=>$map){$t=$map['target'];$pk=$schema[$t]['primary'];$table=['source'=>$source,'target'=>$t,'rows'=>0,'new'=>0,'existing'=>0,'omitted_columns'=>array_values(array_diff($inventory[$source]['columns'],array_values($map['columns'])))];
                foreach($this->source->rows($source) as $n=>$raw){$table['rows']++;try{$row=Profiles::row($t,$raw,$map['columns'],$profile,$streamTypes,$outputs);$id=self::key($row[$pk]??null);unset($row[$pk]);$row=array_filter($row,static fn($v,$field)=>isset($schema[$t]['columns'][$field])&&Profiles::allowedColumn($t,$field),ARRAY_FILTER_USE_BOTH);$this->target->validate($t,$row);$existing=$this->target->matching($t,$row);if($existing&&in_array($t,['mag_devices','enigma2_devices','activation_codes'],true))throw new \RuntimeException('MIGRATION_DEVICE_OR_CODE_CONFLICT');$identity=$this->target->identity($t,$row);if($identity!==null&&$existing===null){$identityLookup->execute([$t,$identity]);if($identityLookup->fetchColumn())throw new \RuntimeException('MIGRATION_SOURCE_IDENTITY_CONFLICT');}$insert->execute([$t,$id,$n,$this->body($row),$existing,$identity]);$table[$existing?'existing':'new']++;}
                    catch(\PDOException $e){if($e->getCode()==='23000')throw new \RuntimeException('MIGRATION_DUPLICATE_SOURCE_ID');throw $e;}
                    catch(\Throwable $e){$code=str_starts_with($e->getMessage(),'MIGRATION_')?$e->getMessage():'MIGRATION_VALUE_FORMAT';$errors[$t.':'.$code]=($errors[$t.':'.$code]??0)+1;}
                    if(++$read%1000===0){if(disk_free_space(dirname($this->file))<1073741824)throw new \RuntimeException('MIGRATION_DISK_SPACE');$progress?->__invoke(['rows'=>$read]);}
                }$tables[]=$table;
            }$this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        foreach($this->db->query('SELECT target,old_id,body,existing_id FROM converted ORDER BY target,n') as $r){if($r['existing_id']!==null)continue;$row=json_decode($r['body'],true,32,JSON_THROW_ON_ERROR);foreach(Profiles::RELATIONS[$r['target']]??[] as $field=>[$entity,$kind]){
            if(!array_key_exists($field,$row)||$row[$field]===null||$row[$field]==='')continue;
            try{$ids=$kind==='one'?[$row[$field]]:($kind==='keys'?array_keys(json_decode((string)$row[$field],true,32,JSON_THROW_ON_ERROR)??[]):Profiles::ids($row[$field]));foreach($ids as $id){if($id===0||$id==='0'||$id===null||$id==='')continue;$id=self::key($id);if(!$this->rowExists($entity,$id)&&!isset($links[$entity][$id])){$key=$entity.':'.$id;$missing[$key]=['entity'=>$entity,'legacy_id'=>$id,'referenced_by'=>$r['target'],'column'=>$field];}}}
            catch(\Throwable){$errors[$r['target'].':MIGRATION_REFERENCE_JSON']=($errors[$r['target'].':MIGRATION_REFERENCE_JSON']??0)+1;}
        }}
        $messages=[];foreach($errors as $key=>$count){[$table,$code]=explode(':',$key,2);$messages[]=['table'=>$table,'code'=>$code,'count'=>$count];}$omitted=array_values(array_diff(array_keys($inventory),array_keys($mapping)));
        $plan=['profile'=>$profile,'mapping'=>$mapping,'links'=>$links,'tables'=>$tables,'new_rows'=>array_sum(array_column($tables,'new')),'existing_rows'=>array_sum(array_column($tables,'existing')),'omitted_tables'=>$omitted,'errors'=>$messages,'missing_references'=>array_slice(array_values($missing),0,100),'missing_reference_count'=>count($missing),'target_fingerprint'=>$fingerprint,'can_apply'=>!$errors&&!$missing&&array_sum(array_column($tables,'new'))>0,'policy'=>'additive-new-ids'];
        $plan['rows_fingerprint']=$this->rowsFingerprint();$plan['hash']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));return $plan;
    }
    private function prepareMaster(array $mapping,array $links,?\Closure $progress,array $options): array {
        require_once __DIR__.'/MasterAdapter.php';$schema=$this->target->schema();$inventory=$this->source->inventory();$expected=Profiles::automatic($inventory,$schema,'xtream_master');
        if($mapping!=$expected)throw new \RuntimeException('MIGRATION_MASTER_MAPPING');
        $adapter=new MasterAdapter($this->source,$schema,$this->file.'.master-stage',$options,$progress);$normalized=$adapter->normalize();$original=$this->source;
        try{$this->source=$normalized['stage'];$plan=$this->prepare('horus',Profiles::automatic($this->source->inventory(),$schema,'horus'),$links,$progress);}finally{$this->source=$original;}
        $plan['profile']='xtream_master';$plan['mapping']=$mapping;$plan['master']=$normalized['report'];$plan['omitted_tables']=$plan['master']['unsupported_tables'];
        if($plan['master']['blocking_count']){$plan['can_apply']=false;$plan['errors'][]=['table'=>'Master','code'=>'MIGRATION_MASTER_REVIEW','count'=>$plan['master']['blocking_count']];}
        unset($plan['hash']);$plan['hash']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));return $plan;
    }
    private function rowsFingerprint(): string {$hash=hash_init('sha256');foreach($this->db->query('SELECT target,old_id,n,body,existing_id FROM converted ORDER BY target,n') as $row)hash_update($hash,json_encode(array_intersect_key($row,array_flip(['target','old_id','n','body','existing_id'])),JSON_THROW_ON_ERROR));return hash_final($hash);}
    private function resolve(string $table,mixed $old,array $links): ?int {
        if($old===null||$old==='')return null;if($old===0||$old==='0')return 0;$id=self::key($old);$q=$this->db->prepare('SELECT COALESCE(existing_id,new_id) FROM converted WHERE target=? AND old_id=?');$q->execute([$table,$id]);$new=$q->fetchColumn();if($new!==false&&$new!==null)return (int)$new;if(isset($links[$table][$id]))return $links[$table][$id];throw new \RuntimeException('MIGRATION_REFERENCE_MISSING');
    }
    private function remap(string $table,array $row,array $links): array {
        foreach(Profiles::RELATIONS[$table]??[] as $field=>[$entity,$kind]){if(!array_key_exists($field,$row)||$row[$field]===null||$row[$field]==='')continue;
            if($kind==='one')$row[$field]=$this->resolve($entity,$row[$field],$links);
            elseif($kind==='list')$row[$field]=json_encode(array_map(fn($id)=>$this->resolve($entity,$id,$links),Profiles::ids($row[$field])),JSON_THROW_ON_ERROR);
            else{$old=json_decode((string)$row[$field],true,32,JSON_THROW_ON_ERROR);if(!is_array($old))throw new \RuntimeException('MIGRATION_REFERENCE_JSON');$new=[];foreach($old as $id=>$value)$new[$this->resolve($entity,(string)$id,$links)]=$value;$row[$field]=json_encode((object)$new,JSON_THROW_ON_ERROR);}
        }return $row;
    }
    public function apply(string $receipt,array $plan,\Closure $backup,?\Closure $progress=null): array {
        if(!preg_match('/^[a-f0-9]{64}$/D',$receipt)||empty($plan['can_apply']))throw new \RuntimeException('MIGRATION_PLAN_REQUIRED');$copy=$plan;unset($copy['hash']);if(!hash_equals($plan['hash'],hash('sha256',json_encode($copy,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)))||!hash_equals($plan['rows_fingerprint'],$this->rowsFingerprint()))throw new \RuntimeException('MIGRATION_PLAN_CHANGED');$pdo=$this->target->pdo;$tables=array_column($plan['tables'],'target');$this->target->writable($tables);
        $exists=$pdo->query("SELECT count(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='horus_import_receipts'")->fetchColumn();
        if($exists){$q=$pdo->prepare('SELECT plan_hash,result_json FROM horus_import_receipts WHERE id=?');$q->execute([$receipt]);$old=$q->fetch(\PDO::FETCH_ASSOC);if($old){if(!hash_equals($old['plan_hash'],$plan['hash']))throw new \RuntimeException('MIGRATION_PLAN_CHANGED');return json_decode($old['result_json'],true,16,JSON_THROW_ON_ERROR);}}
        if(!hash_equals($plan['target_fingerprint'],$this->target->fingerprint($tables)))throw new \RuntimeException('MIGRATION_TARGET_CHANGED');$links=$this->external($plan['links']);$backupName=$backup();if(!is_string($backupName)||$backupName==='')throw new \RuntimeException('MIGRATION_BACKUP_FAILED');
        $pdo->exec('CREATE TABLE IF NOT EXISTS horus_import_receipts(id CHAR(64) PRIMARY KEY,plan_hash CHAR(64) NOT NULL,result_json LONGTEXT NOT NULL,created BIGINT NOT NULL) ENGINE=InnoDB');$result=['inserted'=>[],'preserved'=>[],'backup'=>$backupName];$this->db->exec('UPDATE converted SET new_id=NULL');$this->db->beginTransaction();$pdo->beginTransaction();
        try{
            foreach($tables as $t)$pdo->query('SELECT `'.$this->target->schema()[$t]['primary'].'` FROM `'.$t.'` LIMIT 0');$this->target->writable($tables);
            if(!hash_equals($plan['target_fingerprint'],$this->target->fingerprint($tables)))throw new \RuntimeException('MIGRATION_TARGET_CHANGED');$schema=$this->target->schema();$done=0;
            foreach($plan['tables'] as $table){$t=$table['target'];$q=$this->db->prepare('SELECT * FROM converted WHERE target=? ORDER BY n');$q->execute([$t]);$result['inserted'][$t]=0;$result['preserved'][$t]=0;
                while($r=$q->fetch(\PDO::FETCH_ASSOC)){$row=json_decode($r['body'],true,32,JSON_THROW_ON_ERROR);$this->target->validate($t,$row);if($r['existing_id']!==null){$lock=$pdo->prepare('SELECT `'.$schema[$t]['primary'].'` FROM `'.$t.'` WHERE `'.$schema[$t]['primary'].'`=? FOR UPDATE');$lock->execute([(int)$r['existing_id']]);if(!$lock->fetchColumn()||$this->target->matching($t,$row)!==(int)$r['existing_id'])throw new \RuntimeException('MIGRATION_TARGET_CHANGED');$result['preserved'][$t]++;continue;}
                    foreach(Profiles::RELATIONS[$t]??[] as $field=>[$entity,$kind])if(array_key_exists($field,$row))$row[$field]=$kind==='one'?($schema[$t]['columns'][$field]['nullable']?null:0):($kind==='keys'?'{}':'[]');
                    if($this->target->matching($t,$row)!==null)throw new \RuntimeException('MIGRATION_TARGET_CHANGED');
                    $fields=array_keys($row);if(!$fields)throw new \RuntimeException('MIGRATION_MAPPING');$insert=$pdo->prepare('INSERT INTO `'.$t.'` (`'.implode('`,`',$fields).'`) VALUES ('.implode(',',array_fill(0,count($fields),'?')).')');$insert->execute(array_values($row));$id=(int)$pdo->lastInsertId();$update=$this->db->prepare('UPDATE converted SET new_id=? WHERE target=? AND old_id=?');$update->execute([$id,$t,$r['old_id']]);$result['inserted'][$t]++;if(++$done%1000===0)$progress?->__invoke(['rows'=>$done]);
                }
            }
            foreach($plan['tables'] as $table){$t=$table['target'];$q=$this->db->prepare('SELECT old_id,body,new_id FROM converted WHERE target=? AND existing_id IS NULL ORDER BY n');$q->execute([$t]);while($r=$q->fetch(\PDO::FETCH_ASSOC)){$row=$this->remap($t,json_decode($r['body'],true,32,JSON_THROW_ON_ERROR),$links);$changes=array_intersect_key($row,Profiles::RELATIONS[$t]??[]);if(!$changes)continue;$set=implode(',',array_map(static fn($f)=>'`'.$f.'`=?',array_keys($changes)));$update=$pdo->prepare('UPDATE `'.$t.'` SET '.$set.' WHERE `'.$schema[$t]['primary'].'`=?');$update->execute([...array_values($changes),(int)$r['new_id']]);}}
            $pdo->prepare('INSERT INTO horus_import_receipts VALUES(?,?,?,?)')->execute([$receipt,$plan['hash'],json_encode($result,JSON_THROW_ON_ERROR),time()]);$pdo->commit();$this->db->commit();return $result;
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
