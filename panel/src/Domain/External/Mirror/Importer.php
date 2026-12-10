<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** Every ownership mapping and its target row share one InnoDB transaction. */
final class Importer {
    private array $selectedCategoryCache=[];
    private array $textLimits=[];
    private const TABLES=['bouquets','streams_categories','streams','streams_series','streams_episodes'];
    private array $collations=[];
    public static function categoryMetadata(\PDO $pdo,string $source): array {
        if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql'||!preg_match('/^[a-f0-9]{32}$/D',$source))throw new \RuntimeException('MIRROR_MYSQL_REQUIRED');
        $exists=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='catalog_mirror_items'")->fetchColumn();if(!(int)$exists)return [];
        $q=$pdo->prepare('SELECT m.kind,m.external_id,m.content_hash,m.target_table,c.category_name,c.category_type FROM catalog_mirror_items m JOIN streams_categories c ON c.id=m.target_id WHERE m.source_uuid=? AND m.kind IN ("category_live","category_movie","category_series")');$q->execute([$source]);$out=[];
        while($row=$q->fetch(\PDO::FETCH_ASSOC)){$kind=substr($row['kind'],9);if($row['target_table']!=='streams_categories'||$row['category_type']!==$kind)throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');$out[$kind.'/'.$row['external_id']]=['name'=>$row['category_name'],'content_hash'=>$row['content_hash']];}return $out;
    }
    /** Validate representability without creating a writer, schema or target row. */
    public static function validateCategoryNames(\PDO $pdo,array $names): array {
        if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')throw new \RuntimeException('MIRROR_MYSQL_REQUIRED');
        $columns=$pdo->query('SHOW FULL COLUMNS FROM streams_categories')->fetchAll(\PDO::FETCH_ASSOC);$column=null;foreach($columns as $candidate)if($candidate['Field']==='category_name')$column=$candidate;
        if(!$column||!preg_match('/^(?:var)?char\(([0-9]+)\)$/i',$column['Type'],$match)||!is_string($column['Collation']))throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');$limit=min(255,(int)$match[1]);
        $q=$pdo->prepare('SELECT CHARACTER_SET_NAME FROM information_schema.COLLATIONS WHERE COLLATION_NAME=?');$q->execute([$column['Collation']]);$charset=(string)$q->fetchColumn();if(!preg_match('/^[a-zA-Z0-9_]{1,32}$/D',$charset))throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');
        foreach($names as $key=>$name){
            if(!is_string($name)||!preg_match('//u',$name)||preg_match('/[\x00-\x1f\x7f]/',$name))throw new \RuntimeException('MIRROR_CATEGORY_NAME');$name=trim($name);
            if(!preg_match('/[^\p{Z}\s]/u',$name)||mb_strlen($name,'UTF-8')>$limit)throw new \RuntimeException('MIRROR_CATEGORY_NAME');
            if(in_array($charset,['utf8','utf8mb3'],true)){if(preg_match('/[\x{10000}-\x{10ffff}]/u',$name))throw new \RuntimeException('MIRROR_UNSUPPORTED_TEXT');}
            elseif($charset!=='utf8mb4'){$q=$pdo->prepare('SELECT CONVERT(CONVERT(? USING '.$charset.') USING utf8mb4)');$q->execute([$name]);if($q->fetchColumn()!==$name)throw new \RuntimeException('MIRROR_UNSUPPORTED_TEXT');}
            $names[$key]=$name;
        }return $names;
    }
    public function __construct(private \PDO $pdo,private string $source) {
        if(!preg_match('/^[a-f0-9]{32}$/D',$source)||$pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')throw new \RuntimeException('MIRROR_MYSQL_REQUIRED');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE IF NOT EXISTS catalog_mirror_items (source_uuid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,external_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,target_table VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,target_id INT NOT NULL,relation_id INT NULL,position INT NOT NULL DEFAULT 0,content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,artwork_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT "",artwork_state VARCHAR(32) NOT NULL DEFAULT "pending",artwork_at BIGINT NOT NULL DEFAULT 0,PRIMARY KEY(source_uuid,kind,external_id),UNIQUE KEY owned_target(target_table,target_id)) ENGINE=InnoDB');
        $q=$pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count(self::TABLES)+1,'?')).')');$q->execute([...self::TABLES,'catalog_mirror_items']);$engines=$q->fetchAll(\PDO::FETCH_KEY_PAIR);if(count($engines)!==6||array_filter($engines,static fn($e)=>strtolower($e)!=='innodb'))throw new \RuntimeException('MIRROR_TRANSACTION_REQUIRED');
        $columns=$pdo->query('SHOW COLUMNS FROM catalog_mirror_items')->fetchAll(\PDO::FETCH_COLUMN);$expected=['source_uuid','kind','external_id','target_table','target_id','relation_id','position','content_hash','artwork_hash','artwork_state','artwork_at'];sort($columns);sort($expected);if($columns!==$expected)throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');
        $pdo->exec('CREATE TABLE IF NOT EXISTS catalog_mirror_local_state (source_uuid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,external_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,target_id INT NOT NULL,state_json MEDIUMTEXT NOT NULL,config_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT "",PRIMARY KEY(source_uuid,kind,external_id)) ENGINE=InnoDB');
        $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='catalog_mirror_local_state'")->fetchColumn();
        $columns=$pdo->query('SHOW COLUMNS FROM catalog_mirror_local_state')->fetchAll(\PDO::FETCH_COLUMN);$expected=['source_uuid','kind','external_id','target_id','state_json','config_hash'];sort($columns);sort($expected);if(strtolower((string)$engine)!=='innodb'||$columns!==$expected)throw new \RuntimeException('MIRROR_ADDITION_STATE_SCHEMA');
        foreach(self::TABLES as $table)foreach($pdo->query('SHOW FULL COLUMNS FROM `'.$table.'`')->fetchAll(\PDO::FETCH_ASSOC) as $column){$this->collations[$table][$column['Field']]=$column['Collation'];if(preg_match('/^(?:var)?char\(([0-9]+)\)/i',$column['Type'],$limit))$this->textLimits[$table][$column['Field']]=(int)$limit[1];}
    }
    public function mapping(string $kind,string $id): ?array {$q=$this->pdo->prepare('SELECT * FROM catalog_mirror_items WHERE source_uuid=? AND kind=? AND external_id=?');$q->execute([$this->source,$kind,$id]);return $q->fetch(\PDO::FETCH_ASSOC)?:null;}
    private function lookup(string $kind,string $id): int {$map=$this->mapping($kind,$id);if(!$map)throw new \RuntimeException('MIRROR_PARENT_MISSING');return (int)$map['target_id'];}
    private function write(string $table,array $values,?int $id=null): int {
        if(!in_array($table,self::TABLES,true))throw new \RuntimeException('MIRROR_TARGET_TABLE');
        foreach($values as $key=>$value){if(!preg_match('/^[a-z_]+$/D',$key))throw new \RuntimeException('MIRROR_TARGET_COLUMN');$this->text($table,$key,$value);}
        if($id!==null){$q=$this->pdo->prepare('SELECT 1 FROM `'.$table.'` WHERE id=?');$q->execute([$id]);if(!$q->fetchColumn())$id=null;}
        if($id===null){$q=$this->pdo->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',array_keys($values)).'`) VALUES('.implode(',',array_fill(0,count($values),'?')).')');$q->execute(array_values($values));return (int)$this->pdo->lastInsertId();}
        $q=$this->pdo->prepare('UPDATE `'.$table.'` SET '.implode(',',array_map(static fn($k)=>'`'.$k.'`=?',array_keys($values))).' WHERE id=?');$q->execute([...array_values($values),$id]);return $id;
    }
    private function selectedCategoryIds(string $kind,array $filter): ?array {
        $selected=$filter[$kind]??null;if($selected===null)return null;
        $key=$kind.':'.Store::json($selected);if(array_key_exists($key,$this->selectedCategoryCache))return $this->selectedCategoryCache[$key];
        if(!$selected)return $this->selectedCategoryCache[$key]=[];
        $q=$this->pdo->prepare('SELECT target_id FROM catalog_mirror_items WHERE source_uuid=? AND kind=? AND external_id IN ('.implode(',',array_fill(0,count($selected),'?')).')');
        $q->execute([$this->source,'category_'.$kind,...$selected]);return $this->selectedCategoryCache[$key]=array_map('intval',$q->fetchAll(\PDO::FETCH_COLUMN));
    }
    private static function ids(mixed $value): array {
        if($value===null||$value==='')return [];
        if(is_string($value))$value=json_decode($value,true);
        if(!is_array($value)||!array_is_list($value))throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');$out=[];
        foreach($value as $id){if(!(is_int($id)||is_string($id))||!preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id))throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');$out[]=(int)$id;}
        return array_values(array_unique($out));
    }
    private function categories(array $item,array $filter,?int $existingId=null): string {
        $kind=$item['kind']==='episode'?'series':$item['kind'];$selected=$filter[$kind]??null;$ids=[];
        foreach($item['categories']?:['0'] as $id){if($selected!==null&&!in_array($id,$selected,true))continue;$ids[]=$this->lookup('category_'.$kind,$id);}
        if(!$ids)throw new \RuntimeException('MIRROR_CATEGORY_FILTER');
        // A scoped refresh owns only its chosen memberships. Keep existing
        // categories outside that scope without creating an excluded category.
        if($existingId!==null&&$selected!==null){$table=$item['kind']==='series'?'streams_series':'streams';$q=$this->pdo->prepare('SELECT category_id FROM `'.$table.'` WHERE id=?');$q->execute([$existingId]);$old=self::ids($q->fetchColumn());$inside=$this->selectedCategoryIds($kind,$filter)??[];
            foreach($old as $id)if(!in_array($id,$inside,true))$ids[]=$id;
        }return Store::json(array_values(array_unique($ids)));
    }
    private function text(string $table,string $field,mixed $value): void {
        if(!is_string($value))return;
        if(isset($this->textLimits[$table][$field])&&mb_strlen($value,'UTF-8')>$this->textLimits[$table][$field])throw new \RuntimeException('MIRROR_TARGET_TEXT_LIMIT');
        if(!str_starts_with((string)($this->collations[$table][$field]??''),'utf8mb4_')&&preg_match('/[\x{10000}-\x{10ffff}]/u',$value))throw new \RuntimeException('MIRROR_UNSUPPORTED_TEXT');
    }
    private static function digest(mixed $value): string {
        if(is_bool($value))$value=(int)$value;
        // PDO returns numeric columns as strings on some supported installations.
        if(is_int($value)||is_float($value))$value=(string)$value;
        return hash('sha256',Store::json($value));
    }
    private static function object(mixed $value): array {if(!is_string($value)||$value==='')return [];try{$out=json_decode($value,true,64,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new \RuntimeException('MIRROR_ADDITION_STATE_SCHEMA');}if(!is_array($out))throw new \RuntimeException('MIRROR_ADDITION_STATE_SCHEMA');return $out;}
    private function local(string $kind,string $external,?int $id,bool $lock=false): ?array {
        $q=$this->pdo->prepare('SELECT target_id,state_json,config_hash FROM catalog_mirror_local_state WHERE source_uuid=? AND kind=? AND external_id=?'.($lock?' FOR UPDATE':''));$q->execute([$this->source,$kind,$external]);$row=$q->fetch(\PDO::FETCH_ASSOC);
        if(!$row||$id===null||(int)$row['target_id']!==$id)return null;$state=self::object($row['state_json']);if(($state['version']??null)!==1)throw new \RuntimeException('MIRROR_ADDITION_STATE_SCHEMA');$state['config_hash']=$row['config_hash'];return $state;
    }
    private function saveLocal(array $item,int $id,array $state): void {
        $config=(string)($state['config_hash']??'');unset($state['config_hash']);$q=$this->pdo->prepare('INSERT INTO catalog_mirror_local_state(source_uuid,kind,external_id,target_id,state_json,config_hash) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE target_id=VALUES(target_id),state_json=VALUES(state_json),config_hash=VALUES(config_hash)');$q->execute([$this->source,$item['kind'],$item['id'],$id,Store::json($state),$config]);
    }
    private static function addition(string $kind,array $addition): array {
        if(!$addition)return ['profile'=>[],'apply_existing'=>false,'revision'=>''];
        if(array_diff(array_keys($addition),['profile','apply_existing','revision'])||!is_array($addition['profile']??null)||!is_string($addition['revision']??'')||strlen($addition['revision']??'')>128||!in_array($addition['apply_existing']??false,[true,false],true))throw new \RuntimeException('MIRROR_ADDITION_INVALID');
        $profile=ImportOptions::normalize($kind,$addition['profile'],true);
        return ['profile'=>$profile,'apply_existing'=>$addition['apply_existing']??false,'revision'=>$addition['revision']??''];
    }
    /** Keep a local edit forever until the administrator explicitly takes ownership again. */
    private static function mergeManaged(array $desired,array $current,array &$hashes,bool $new,array $force=[]): array {
        $out=[];foreach($desired as $key=>$value){if($new||isset($force[$key])||(isset($hashes[$key])&&hash_equals($hashes[$key],self::digest($current[$key]??null)))){$out[$key]=$value;$hashes[$key]=self::digest($value);}}
        return $out;
    }
    private function nodes(int $id,bool $lock=true): array {$q=$this->pdo->prepare('SELECT server_id,parent_id,on_demand FROM streams_servers WHERE stream_id=? ORDER BY server_stream_id'.($lock?' FOR UPDATE':''));$q->execute([$id]);$out=[];foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $r)$out[]=['id'=>(int)$r['server_id'],'parent_id'=>(int)($r['parent_id']??0),'on_demand'=>(bool)$r['on_demand']];return $out;}
    private function validateFinal(string $kind,array $profile,array $current,int $id): void {
        if($kind==='series')return;$technical=false;foreach(ImportOptions::describe()['kinds'][$kind]['fields'] as $field)if(in_array($field['group'],['delivery','processing','source'],true)&&array_key_exists($field['key'],$profile)){$technical=true;break;}if(!$technical)return;
        $mode=$profile['mode']??(!empty($current['direct_proxy'])?'protected':(!empty($current['direct_source'])?'direct':'relay'));$final=$profile;$final['mode']=$mode;
        if($mode!=='direct'&&!array_key_exists('servers',$final))$final['servers']=$this->nodes($id,$this->pdo->inTransaction());
        ImportOptions::validate($this->pdo,$kind,$final);
    }
    private function setNodes(int $id,array $nodes): void {
        $old=[];foreach($this->nodes($id) as $node)$old[$node['id']]=$node;
        foreach($nodes as $node){if(isset($old[$node['id']])){$q=$this->pdo->prepare('UPDATE streams_servers SET parent_id=?,on_demand=? WHERE stream_id=? AND server_id=?');$q->execute([$node['parent_id']?:null,(int)$node['on_demand'],$id,$node['id']]);unset($old[$node['id']]);}else{$q=$this->pdo->prepare('INSERT INTO streams_servers(stream_id,server_id,parent_id,on_demand) VALUES(?,?,?,?)');$q->execute([$id,$node['id'],$node['parent_id']?:null,(int)$node['on_demand']]);}}
        foreach(array_keys($old) as $sid){$q=$this->pdo->prepare('DELETE FROM streams_servers WHERE stream_id=? AND server_id=?');$q->execute([$id,$sid]);}
    }
    private function setOptions(int $id,array $options): void {foreach($options as $argument=>$value){$q=$this->pdo->prepare('DELETE FROM streams_options WHERE stream_id=? AND argument_id=?');$q->execute([$id,$argument]);if($value!==''){$q=$this->pdo->prepare('INSERT INTO streams_options(stream_id,argument_id,value) VALUES(?,?,?)');$q->execute([$id,$argument,$value]);}}}
    private function addBouquets(string $kind,int $id,string $mode,array $selected,bool $existing=false): void {
        if($kind==='episode')return;$column=match($kind){'live'=>'bouquet_channels','movie'=>'bouquet_movies','series'=>'bouquet_series'};
        $all=$mode==='replace'&&$existing;if(!$all&&!$selected)return;$q=$this->pdo->prepare('SELECT id,`'.$column.'` AS members FROM bouquets'.($all?'':' WHERE id IN ('.implode(',',array_fill(0,count($selected),'?')).')').' ORDER BY id FOR UPDATE');$q->execute($all?[]:$selected);foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $bouquet){$members=self::ids($bouquet['members']);$include=in_array((int)$bouquet['id'],$selected,true);$next=$members;
            if($include&&!in_array($id,$next,true))$next[]=$id;elseif($mode==='replace'&&!$include)$next=array_values(array_filter($next,static fn($value)=>$value!==$id));
            if($next!==$members){$write=$this->pdo->prepare('UPDATE bouquets SET `'.$column.'`=? WHERE id=?');$write->execute([Store::json($next),$bouquet['id']]);}}
    }
    /** The actual applied route, not an unapplied future default, controls the automatic bouquet. */
    public function usesSourceBouquet(array $item): bool {$m=$this->mapping($item['kind'],$item['id']);if(!$m)return true;$state=$this->local($item['kind'],$item['id'],(int)$m['target_id']);return ($state['routing']['bouquet_mode']??'source')!=='replace';}
    /** A title override is display-only. An explicitly applied TMDB hint still matches the original title. */
    public function matchingItem(array $item,array $addition=[]): array {
        $addition=self::addition($item['kind'],$addition);$profile=$addition['profile'];
        $m=$this->mapping($item['kind'],$item['id']);$state=$m?$this->local($item['kind'],$item['id'],(int)$m['target_id']):null;
        if($state&&array_key_exists('tmdb_id',$profile)&&($state['profile_hash']??'')===hash('sha256',Store::json($profile)))$item['tmdb_id']=$profile['tmdb_id']?:null;
        if($m){$q=$this->pdo->prepare('SELECT tmdb_id FROM `'.($item['kind']==='series'?'streams_series':'streams').'` WHERE id=?');$q->execute([$m['target_id']]);$current=$q->fetchColumn();if($current&&!isset($state['fields']['tmdb_id']))$item['tmdb_id']=(int)$current;elseif($current&&isset($state['fields']['tmdb_id'])&&!hash_equals($state['fields']['tmdb_id'],self::digest($current)))$item['tmdb_id']=(int)$current;}
        return $item;
    }
    private function preflightName(array $item,array $addition,array $rules): void {
        $kind=$item['kind'];$table=$kind==='series'?'streams_series':'streams';$field=$kind==='series'?'title':'stream_display_name';$addition=self::addition($kind,$addition);$profile=$addition['profile'];$name=NameRules::apply($item['name'],$kind,$rules);
        if(($profile['include']??true)===false)return;
        $m=$this->mapping($kind,$item['id']);$state=null;$current=null;if($m){$q=$this->pdo->prepare('SELECT `'.$field.'`'.($kind==='series'?'':',direct_source,direct_proxy').' FROM `'.$table.'` WHERE id=?');$q->execute([$m['target_id']]);$current=$q->fetch(\PDO::FETCH_ASSOC);if($current)$state=$this->local($kind,$item['id'],(int)$m['target_id']);}
        $profileHash=hash('sha256',Store::json($profile));$configHash=hash('sha256',$addition['revision'].'\0'.$profileHash);$force=$current&&$addition['apply_existing']&&($state['config_hash']??'')!==$configHash;
        if($force)$this->validateFinal($kind,$profile,$current,(int)$m['target_id']);
        if($current&&!$force){if(!isset($state['fields'][$field])||!hash_equals($state['fields'][$field],self::digest($current[$field])))return;if(($state['profile_hash']??'')!==$profileHash&&in_array($field,$state['configured_fields']??[],true))return;}
        if(array_key_exists('name',$profile)&&(!$current||$force||($state['profile_hash']??'')===$profileHash))$name=$profile['name'];$this->text($table,$field,$name);
    }
    public function preflight(Store $store,string $snapshot,string $name,?string $jobId=null,array $rules=[]): void {
        $cursor=[];do{$cursor=$this->preflightChunk($store,$snapshot,$name,$jobId,$rules,$cursor,INF,1000);}while(!$cursor['complete']);
    }
    /** Name/current-target checks stay before the first category or content write. */
    public function preflightChunk(Store $store,string $snapshot,string $name,?string $jobId,array $rules,array $cursor,float $deadline,int $limit): array {
        $this->text('bouquets','bouquet_name',$name);$job=$jobId!==null?$store->rawJob($jobId):null;
        $kinds=['category_live','category_movie','category_series','live','movie','series','episode'];$kindIndex=(int)($cursor['kind']??0);$offset=(int)($cursor['offset']??0);$processed=0;$limit=max(1,$limit);
        while($kindIndex<count($kinds)&&$processed<$limit&&microtime(true)<$deadline){
            $kind=$kinds[$kindIndex];$rows=$store->records($snapshot,$kind,$offset,min(1000,$limit-$processed));
            if(!$rows){$kindIndex++;$offset=0;continue;}
            foreach($rows as $item){
                if($processed>0&&microtime(true)>=$deadline)break;
                if(str_starts_with($kind,'category_')){
                    if(!$job||$store->additionCategoryRequired($job,$item,$this->pdo)){$approved=$jobId!==null?$store->approvedItem($jobId,$item):$item;$this->text('streams_categories','category_name',$approved['approved_name']??$approved['name']);}
                }else{
                    $addition=$job?$store->additionOptions($job,$kind,$item['id']):[];
                    if($addition['profile']['include']??true){$this->preflightName($item,$addition,$rules);if($kind==='live')$this->text('streams','channel_id',$addition['profile']['channel_id']??$item['epg_id']);}
                }
                $offset++;$processed++;
            }
        }
        return ['complete'=>$kindIndex>=count($kinds),'kind'=>$kindIndex,'offset'=>$offset,'processed'=>$processed];
    }
    public function upsert(array $item,Client $client,array $rules=[],array $filter=[],array $addition=[]): int {
        $kind=$item['kind'];$content=in_array($kind,ImportOptions::KINDS,true);$addition=$content?self::addition($kind,$addition):['profile'=>[],'apply_existing'=>false,'revision'=>''];$profile=$addition['profile'];
        if($content&&($profile['include']??true)===false)throw new \RuntimeException('MIRROR_ADDITION_EXCLUDED');
        if($profile)ImportOptions::validate($this->pdo,$kind,$profile);
        $hash=Normalizer::hash($item);$display=NameRules::apply($item['name'],$kind,$rules);$filter=Selection::normalizeFilter($filter);$this->pdo->beginTransaction();try{
            $q=$this->pdo->prepare('SELECT * FROM catalog_mirror_items WHERE source_uuid=? AND kind=? AND external_id=? FOR UPDATE');$q->execute([$this->source,$kind,$item['id']]);$mapping=$q->fetch(\PDO::FETCH_ASSOC)?:null;$id=$mapping?(int)$mapping['target_id']:null;$relation=null;$recreated=false;
            if($mapping){$expected=str_starts_with($kind,'category_')?'streams_categories':match($kind){'bouquet'=>'bouquets','series'=>'streams_series','live','movie','episode'=>'streams',default=>''};if($mapping['target_table']!==$expected)throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');$exists=$this->pdo->prepare('SELECT 1 FROM `'.$mapping['target_table'].'` WHERE id=?');$exists->execute([$id]);$recreated=!$exists->fetchColumn();if($recreated)$id=null;}
            $reset=!$mapping||$mapping['content_hash']!==$hash||$recreated;
            if(str_starts_with($kind,'category_')){$table='streams_categories';$type=substr($kind,9);$values=['category_type'=>$type==='live'?'live':($type==='movie'?'movie':'series'),'category_name'=>$item['approved_name']??$item['name'],'parent_id'=>0,'cat_order'=>$item['position'],'is_adult'=>0];}
            elseif($kind==='bouquet'){$table='bouquets';$values=['bouquet_name'=>$item['name']];if(!$id)$values+=['bouquet_channels'=>'[]','bouquet_movies'=>'[]','bouquet_series'=>'[]','bouquet_radios'=>'[]','bouquet_order'=>$item['position']];}
            elseif($content){
                $table=$kind==='series'?'streams_series':'streams';$new=$id===null;$current=[];if(!$new){$q=$this->pdo->prepare('SELECT * FROM `'.$table.'` WHERE id=? FOR UPDATE');$q->execute([$id]);$current=$q->fetch(\PDO::FETCH_ASSOC);if(!$current)throw new \RuntimeException('MIRROR_MAPPING_MISSING');}
                $state=$this->local($kind,$item['id'],$id,true)??['version'=>1,'fields'=>[],'properties'=>[],'routing'=>[],'configured_fields'=>[],'configured_properties'=>[],'profile_hash'=>'','config_hash'=>''];
                foreach(['fields','properties','routing','configured_fields','configured_properties'] as $part)if(!is_array($state[$part]??null))throw new \RuntimeException('MIRROR_ADDITION_STATE_SCHEMA');
                $profileHash=hash('sha256',Store::json($profile));$configHash=hash('sha256',$addition['revision'].'\0'.$profileHash);$force=!$new&&$addition['apply_existing']&&($state['config_hash']??'')!==$configHash;
                if($force)$this->validateFinal($kind,$profile,$current,$id);
                $useProfile=$new||$force||($state['profile_hash']??'')===$profileHash;$projection=ImportOptions::columns($kind,$useProfile?$profile:[]);$forcedFields=$force?array_fill_keys(array_keys($projection['fields']),true):[];$forcedProperties=$force?array_fill_keys(array_keys($projection['properties']),true):[];
                // A cleared hint permits automatic resolution again. Never
                // reset the resolved ID to the profile's zero on every sync.
                if(!$new&&!$force){unset($projection['fields']['tmdb_id'],$projection['properties']['tmdb_id']);}
                $metadata=['year'=>$item['year']??null,'rating'=>$kind==='series'?(int)($item['rating']??0):($item['rating']??0),$kind==='series'?'title':'stream_display_name'=>$display];
                if($kind==='live')$metadata['channel_id']=$item['epg_id'];
                $metadataKeys=['title','stream_display_name','year','rating','tmdb_id','epg_id','channel_id','epg_lang','epg_offset','notes','custom_sid'];
                foreach($projection['fields'] as $key=>$value)if($new||$force||in_array($key,$metadataKeys,true))$metadata[$key]=$value;
                if(!$useProfile){foreach($state['configured_fields'] as $key)unset($metadata[$key]);}
                if($new)$state['routing']=['category_mode'=>$profile['category_mode']??'source','category_ids'=>$profile['category_ids']??[],'bouquet_mode'=>$profile['bouquet_mode']??'source','bouquet_ids'=>$profile['bouquet_ids']??[]];
                elseif($force)foreach(['category_mode','category_ids','bouquet_mode','bouquet_ids'] as $routeKey)if(array_key_exists($routeKey,$profile))$state['routing'][$routeKey]=$profile[$routeKey];
                $route=$state['routing'];$catMode=$route['category_mode']??'source';$catIDs=$route['category_ids']??[];
                $sourceCategories=$catMode==='replace'?[]:self::ids($this->categories($item,$filter,$id));
                $categoryIDs=$catMode==='replace'?$catIDs:array_values(array_unique([...$sourceCategories,...($catMode==='append'?$catIDs:[])]));$metadata['category_id']=Store::json($categoryIDs);
                if($force&&(array_key_exists('category_mode',$profile)||array_key_exists('category_ids',$profile))){$forcedFields['category_id']=true;if($catMode!=='replace')$metadata['category_id']=Store::json(array_values(array_unique([...self::ids($current['category_id']??null),...$categoryIDs])));}
                $values=self::mergeManaged($metadata,$current,$state['fields'],$new,$forcedFields);
                if($kind==='series'){
                    $values['last_modified']=time();if($new){$values+=['tmdb_id'=>$item['tmdb_id'],'cover'=>'','cover_big'=>'','backdrop_path'=>'[]'];}
                }else{
                    // Only identity and the provider watch URL/order are always source-owned.
                    $values+=['type'=>match($kind){'live'=>1,'movie'=>2,'episode'=>5},'stream_source'=>Store::json([$client->media($kind,$item['id'],$item['extension'])]),'order'=>$item['position'],'series_no'=>$kind==='episode'?$this->lookup('series',$item['parent']):0];
                    if($new)$values+=['target_container'=>$item['extension'],'direct_source'=>1,'direct_proxy'=>0,'enable_transcode'=>0,'transcode_profile_id'=>0,'read_native'=>1,'stream_all'=>0,'allow_record'=>0,'tv_archive_duration'=>0,'tv_archive_server_id'=>0,'tv_archive_pid'=>0,'vframes_server_id'=>0,'vframes_pid'=>0,'auto_restart'=>'[]','rtmp_output'=>0,'external_push'=>'[]','custom_ffmpeg'=>'','force_ffmpeg'=>0,'stream_icon'=>'','tmdb_id'=>$kind==='live'?null:$item['tmdb_id'],'added'=>time()];
                    if($new||$force)foreach($projection['fields'] as $key=>$value)$values[$key]=$value;
                    if($kind==='live'){if($new)$values['movie_properties']='{}';}
                    else{$properties=self::object($current['movie_properties']??'{}');$propertyValues=['name'=>$display];if($new)$propertyValues+=['movie_image'=>'','backdrop_path'=>[],'tmdb_id'=>$item['tmdb_id']];
                        $propertyValues=array_replace($propertyValues,$projection['properties']);if(!$useProfile)foreach($state['configured_properties'] as $key)unset($propertyValues[$key]);
                        foreach(self::mergeManaged($propertyValues,$properties,$state['properties'],$new,$forcedProperties) as $key=>$value)$properties[$key]=$value;
                        $values['movie_properties']=json_encode($properties,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                    }
                }
                if($new||$force){$state['profile_hash']=$profileHash;$state['config_hash']=$configHash;$state['configured_fields']=array_keys($projection['fields']);$state['configured_properties']=array_keys($projection['properties']);$state['tmdb_override']=!empty($profile['tmdb_id']);}
                // Save actual applied values, never the rejected manual overrides, as baselines.
                foreach($values as $key=>$value)if($key!=='movie_properties')$state['fields'][$key]=self::digest($value);
            }else throw new \RuntimeException('MIRROR_TARGET_KIND');
            $id=$this->write($table,$values,$id);
            if($content){
                if($kind!=='series'&&($new||$force)){
                    if(array_key_exists('servers',$profile)){$this->setNodes($id,$profile['servers']);$state['nodes']=self::digest($profile['servers']);}
                    if($projection['options']){$this->setOptions($id,$projection['options']);foreach($projection['options'] as $argument=>$value)$state['options'][(string)$argument]=self::digest($value);}
                }
                if(($new||$force)&&(array_key_exists('bouquet_mode',$profile)||array_key_exists('bouquet_ids',$profile)))$this->addBouquets($kind,$id,$profile['bouquet_mode']??'source',$profile['bouquet_ids']??[],!$new);
                $this->saveLocal($item,$id,$state);
            }
            if($kind==='episode')$relation=$this->write('streams_episodes',['season_num'=>$item['season'],'episode_num'=>$item['episode'],'series_id'=>$this->lookup('series',$item['parent']),'stream_id'=>$id],$mapping&&$mapping['relation_id']?(int)$mapping['relation_id']:null);
            if($mapping){$artReset=$reset||($content&&$force&&array_key_exists('tmdb_id',$profile));$q=$this->pdo->prepare('UPDATE catalog_mirror_items SET target_table=?,target_id=?,relation_id=?,position=?,content_hash=?'.($artReset?',artwork_hash="",artwork_state="pending",artwork_at=0':'').' WHERE source_uuid=? AND kind=? AND external_id=?');$q->execute([$table,$id,$relation,$item['position'],$hash,$this->source,$kind,$item['id']]);}
            else{$q=$this->pdo->prepare('INSERT INTO catalog_mirror_items(source_uuid,kind,external_id,target_table,target_id,relation_id,position,content_hash) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$this->source,$kind,$item['id'],$table,$id,$relation,$item['position'],$hash]);}
            $this->pdo->commit();return $id;
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function bouquet(string $name,array $lists,array $types=Selection::TYPES,array $filter=[],array $preserve=[]): int {
        $types=Selection::normalizeTypes($types);$filter=Selection::normalizeFilter($filter);
        $id=$this->upsert(['kind'=>'bouquet','id'=>'1','name'=>$name,'position'=>0],new Client([]));
        $this->pdo->beginTransaction();try{
            $q=$this->pdo->prepare('SELECT bouquet_channels,bouquet_movies,bouquet_series,bouquet_radios FROM bouquets WHERE id=? FOR UPDATE');$q->execute([$id]);$old=$q->fetch(\PDO::FETCH_ASSOC);if(!$old)throw new \RuntimeException('MIRROR_MAPPING_MISSING');$values=['bouquet_name'=>$name,'bouquet_radios'=>$old['bouquet_radios']?:'[]'];
            foreach(['live'=>'bouquet_channels','movie'=>'bouquet_movies','series'=>'bouquet_series'] as $kind=>$column){$previous=self::ids($old[$column]);
                if(!in_array($kind,$types,true)){$values[$column]=Store::json($previous);continue;}
                $current=self::ids($lists[$kind]??[]);$members=($filter[$kind]??null)===null?$current:$this->scopedMembers($kind,$previous,$current,$filter);$values[$column]=Store::json($this->preserveMembers($previous,$members,self::ids($preserve[$kind]??[])));
            }
            $this->write('bouquets',$values,$id);$this->pdo->commit();return $id;
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private function preserveMembers(array $old,array $current,array $preserve): array {
        if(!$preserve)return $current;$fixed=array_fill_keys($preserve,true);$current=array_values(array_filter($current,static fn($id)=>!isset($fixed[$id])));$out=[];$next=0;
        foreach($old as $id){if(isset($fixed[$id]))$out[]=$id;elseif(isset($current[$next]))$out[]=$current[$next++];}
        while(isset($current[$next]))$out[]=$current[$next++];return array_values(array_unique($out));
    }
    private function scopedMembers(string $kind,array $old,array $current,array $filter): array {
        $selected=$this->selectedCategoryIds($kind,$filter)??[];$inside=[];$table=$kind==='series'?'streams_series':'streams';
        foreach(array_chunk($old,500) as $chunk){$q=$this->pdo->prepare('SELECT t.id,t.category_id,l.state_json FROM catalog_mirror_items m JOIN `'.$table.'` t ON t.id=m.target_id LEFT JOIN catalog_mirror_local_state l ON l.source_uuid=m.source_uuid AND l.kind=m.kind AND l.external_id=m.external_id AND l.target_id=m.target_id WHERE m.source_uuid=? AND m.kind=? AND m.target_table=? AND t.id IN ('.implode(',',array_fill(0,count($chunk),'?')).')');$q->execute([$this->source,$kind,$table,...$chunk]);foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)if(array_intersect(self::ids($row['category_id']),$selected)||(self::object($row['state_json']??null)['routing']['bouquet_mode']??'source')==='replace')$inside[(int)$row['id']]=true;}
        $new=array_fill_keys($current,true);$out=[];$next=0;
        // Refill the previous selected slots in new source order, leaving
        // excluded members in their relative positions. New rows append once.
        foreach($old as $id){if(isset($inside[$id])||isset($new[$id])){if(isset($current[$next]))$out[]=$current[$next++];}else $out[]=$id;}
        while(isset($current[$next]))$out[]=$current[$next++];return array_values(array_unique($out));
    }
    public function parent(array $item): void {if(!str_starts_with($item['kind'],'category_'))throw new \RuntimeException('MIRROR_TARGET_KIND');$id=$this->lookup($item['kind'],$item['id']);$parent=$item['parent']!==null&&$this->mapping($item['kind'],$item['parent'])?$this->lookup($item['kind'],$item['parent']):0;if($id===$parent)throw new \RuntimeException('MIRROR_SOURCE_CATEGORY');$q=$this->pdo->prepare('UPDATE streams_categories SET parent_id=? WHERE id=?');$q->execute([$parent,$id]);}
    public function needsArtwork(array $item): bool {$m=$this->mapping($item['kind'],$item['id']);if(!$m)return false;if($m['artwork_hash']!==Normalizer::hash($item))return true;if(in_array($m['artwork_state'],['matched','ready'],true))return false;$retry=in_array($m['artwork_state'],['not_found','ambiguous'],true)?86400:300;return (int)$m['artwork_at']<time()-$retry;}
    public function seriesTmdb(string $externalId): ?int {$m=$this->mapping('series',$externalId);if(!$m)return null;$q=$this->pdo->prepare('SELECT tmdb_id FROM streams_series WHERE id=?');$q->execute([$m['target_id']]);$id=$q->fetchColumn();return $id?(int)$id:null;}
    private static function image(mixed $value): string {if(!is_string($value)||!preg_match('~\Ahttps://image\.tmdb\.org/t/p/[A-Za-z0-9/_\-.]+\z~D',$value))return '';return $value;}
    public function artwork(array $item,array $art,array $rules=[],array $addition=[]): void {
        $addition=self::addition($item['kind'],$addition);if(($addition['profile']['include']??true)===false)return;
        $m=$this->mapping($item['kind'],$item['id']);if(!$m)throw new \RuntimeException('MIRROR_MAPPING_MISSING');$poster=self::image($art['poster']??'');$still=self::image($art['episode_still']??'');$backdrops=array_values(array_filter(array_map([self::class,'image'],(array)($art['backdrops']??[]))));$tmdb=(int)($art['tmdb_id']??0);$artworkState=preg_match('/^[a-z_]{1,30}$/D',(string)($art['state']??''))?(string)$art['state']:'pending';
        $this->pdo->beginTransaction();try{
            $kind=$item['kind'];$table=$kind==='series'?'streams_series':'streams';$q=$this->pdo->prepare('SELECT * FROM `'.$table.'` WHERE id=? FOR UPDATE');$q->execute([$m['target_id']]);$current=$q->fetch(\PDO::FETCH_ASSOC);if(!$current)throw new \RuntimeException('MIRROR_MAPPING_MISSING');
            $state=$this->local($kind,$item['id'],(int)$m['target_id'],true)??['version'=>1,'fields'=>[],'properties'=>[],'routing'=>[],'configured_fields'=>[],'configured_properties'=>[],'profile_hash'=>'','config_hash'=>''];
            $desired=$kind==='series'?['cover'=>$poster,'cover_big'=>$poster,'backdrop_path'=>Store::json($backdrops)]:['stream_icon'=>$kind==='episode'?$still:$poster];if($tmdb>0)$desired['tmdb_id']=$tmdb;
            if(!empty($state['tmdb_override']))unset($desired['tmdb_id']);
            // A legacy empty image can be populated; an existing unknown local
            // image/ID is not silently claimed as ours during the first upgrade.
            foreach($desired as $key=>$value)if(!isset($state['fields'][$key])&&in_array($current[$key]??null,[null,'',0,'0','[]'],true))$state['fields'][$key]=self::digest($current[$key]??null);
            $values=self::mergeManaged($desired,$current,$state['fields'],false);
            if($kind!=='series'){$properties=self::object($current['movie_properties']??'{}');$desiredProperties=['movie_image'=>$kind==='episode'?$still:$poster,'backdrop_path'=>$backdrops];$episodeId=(int)($art['episode_tmdb_id']??0);if($tmdb>0)$desiredProperties['tmdb_id']=$kind==='episode'&&$episodeId>0?$episodeId:$tmdb;
                if($kind==='movie'&&!empty($state['tmdb_override']))unset($desiredProperties['tmdb_id']);
                foreach($desiredProperties as $key=>$value)if(!isset($state['properties'][$key])&&in_array($properties[$key]??null,[null,'',0,'0',[]],true))$state['properties'][$key]=self::digest($properties[$key]??null);
                foreach(self::mergeManaged($desiredProperties,$properties,$state['properties'],false) as $key=>$value)$properties[$key]=$value;
                $values['movie_properties']=json_encode($properties,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            }
            if($values)$this->write($table,$values,(int)$m['target_id']);$this->saveLocal($item,(int)$m['target_id'],$state);
            $q=$this->pdo->prepare('UPDATE catalog_mirror_items SET artwork_hash=?,artwork_state=?,artwork_at=? WHERE source_uuid=? AND kind=? AND external_id=?');$q->execute([Normalizer::hash($item),$artworkState,time(),$this->source,$item['kind'],$item['id']]);$this->pdo->commit();
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
}
