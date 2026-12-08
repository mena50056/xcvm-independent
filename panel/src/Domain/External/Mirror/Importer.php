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
    public function preflight(Store $store,string $snapshot,string $name,?string $jobId=null,array $rules=[]): void {
        $this->text('bouquets','bouquet_name',$name);
        foreach(['category_live','category_movie','category_series','live','movie','series','episode'] as $kind){$offset=0;do{$rows=$store->records($snapshot,$kind,$offset,1000);foreach($rows as $item){if(str_starts_with($kind,'category_')){$approved=$jobId!==null?$store->approvedItem($jobId,$item):$item;$this->text('streams_categories','category_name',$approved['approved_name']??$approved['name']);}elseif($kind==='series')$this->text('streams_series','title',NameRules::apply($item['name'],$kind,$rules));else{$this->text('streams','stream_display_name',NameRules::apply($item['name'],$kind,$rules));if($kind==='live')$this->text('streams','channel_id',$item['epg_id']);}}$offset+=count($rows);}while(count($rows)===1000);}
    }
    public function upsert(array $item,Client $client,array $rules=[],array $filter=[]): int {
        $kind=$item['kind'];$hash=Normalizer::hash($item);$display=NameRules::apply($item['name'],$kind,$rules);$filter=Selection::normalizeFilter($filter);$this->pdo->beginTransaction();try{
            $q=$this->pdo->prepare('SELECT * FROM catalog_mirror_items WHERE source_uuid=? AND kind=? AND external_id=? FOR UPDATE');$q->execute([$this->source,$kind,$item['id']]);$mapping=$q->fetch(\PDO::FETCH_ASSOC)?:null;$id=$mapping?(int)$mapping['target_id']:null;$relation=null;$recreated=false;
            if($mapping){$expected=str_starts_with($kind,'category_')?'streams_categories':match($kind){'bouquet'=>'bouquets','series'=>'streams_series','live','movie','episode'=>'streams',default=>''};if($mapping['target_table']!==$expected)throw new \RuntimeException('MIRROR_MAPPING_SCHEMA');$exists=$this->pdo->prepare('SELECT 1 FROM `'.$mapping['target_table'].'` WHERE id=?');$exists->execute([$id]);$recreated=!$exists->fetchColumn();if($recreated)$id=null;}
            $reset=!$mapping||$mapping['content_hash']!==$hash||$recreated;
            if(str_starts_with($kind,'category_')){$table='streams_categories';$type=substr($kind,9);$values=['category_type'=>$type==='live'?'live':($type==='movie'?'movie':'series'),'category_name'=>$item['approved_name']??$item['name'],'parent_id'=>0,'cat_order'=>$item['position'],'is_adult'=>0];}
            elseif($kind==='bouquet'){$table='bouquets';$values=['bouquet_name'=>$item['name']];if(!$id)$values+=['bouquet_channels'=>'[]','bouquet_movies'=>'[]','bouquet_series'=>'[]','bouquet_radios'=>'[]','bouquet_order'=>$item['position']];}
            elseif($kind==='series'){$table='streams_series';$values=['title'=>$display,'category_id'=>$this->categories($item,$filter,$id),'year'=>$item['year'],'rating'=>(int)$item['rating'],'last_modified'=>time()];if($reset)$values+=['tmdb_id'=>$item['tmdb_id'],'cover'=>'','cover_big'=>'','backdrop_path'=>'[]'];}
            elseif(in_array($kind,['live','movie','episode'],true)){
                $table='streams';$values=['type'=>match($kind){'live'=>1,'movie'=>2,'episode'=>5},'category_id'=>$this->categories($item,$filter,$id),'stream_display_name'=>$display,'stream_source'=>Store::json([$client->media($kind,$item['id'],$item['extension'])]),'target_container'=>$item['extension'],'direct_source'=>1,'direct_proxy'=>0,'enable_transcode'=>0,'transcode_profile_id'=>0,'read_native'=>1,'stream_all'=>0,'allow_record'=>0,'tv_archive_duration'=>0,'tv_archive_server_id'=>0,'tv_archive_pid'=>0,'vframes_server_id'=>0,'vframes_pid'=>0,'order'=>$item['position'],'auto_restart'=>'[]','rtmp_output'=>0,'external_push'=>'[]','custom_ffmpeg'=>'','force_ffmpeg'=>0,'year'=>$item['year'],'rating'=>$item['rating'],'tmdb_id'=>$kind==='live'?null:$item['tmdb_id'],'series_no'=>$kind==='episode'?$this->lookup('series',$item['parent']):0];
                // The source owns its catalogue data, not the administrator's
                // local relay policy or streams_servers assignments. Keep that
                // policy even when an upstream URL/title changes on a later sync.
                if($id!==null)unset($values['direct_proxy']);
                if(!$mapping||$recreated)$values['added']=time();
                if(!$reset&&$kind!=='live')unset($values['tmdb_id']);
                if($kind==='live'){$values['stream_icon']='';$values['channel_id']=$item['epg_id'];$values['movie_properties']='{}';}
                elseif($reset){$values['stream_icon']='';$values['movie_properties']=json_encode(['name'=>$display,'movie_image'=>'','backdrop_path'=>[],'tmdb_id'=>$item['tmdb_id']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}
                else{$q=$this->pdo->prepare('SELECT movie_properties FROM streams WHERE id=?');$q->execute([$id]);$properties=json_decode((string)$q->fetchColumn(),true);if(!is_array($properties))$properties=[];$properties['name']=$display;$values['movie_properties']=json_encode($properties,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}
            }else throw new \RuntimeException('MIRROR_TARGET_KIND');
            $id=$this->write($table,$values,$id);
            if($kind==='episode')$relation=$this->write('streams_episodes',['season_num'=>$item['season'],'episode_num'=>$item['episode'],'series_id'=>$this->lookup('series',$item['parent']),'stream_id'=>$id],$mapping&&$mapping['relation_id']?(int)$mapping['relation_id']:null);
            if($mapping){$q=$this->pdo->prepare('UPDATE catalog_mirror_items SET target_table=?,target_id=?,relation_id=?,position=?,content_hash=?'.($reset?',artwork_hash="",artwork_state="pending",artwork_at=0':'').' WHERE source_uuid=? AND kind=? AND external_id=?');$q->execute([$table,$id,$relation,$item['position'],$hash,$this->source,$kind,$item['id']]);}
            else{$q=$this->pdo->prepare('INSERT INTO catalog_mirror_items(source_uuid,kind,external_id,target_table,target_id,relation_id,position,content_hash) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$this->source,$kind,$item['id'],$table,$id,$relation,$item['position'],$hash]);}
            $this->pdo->commit();return $id;
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function bouquet(string $name,array $lists,array $types=Selection::TYPES,array $filter=[]): int {
        $types=Selection::normalizeTypes($types);$filter=Selection::normalizeFilter($filter);
        $id=$this->upsert(['kind'=>'bouquet','id'=>'1','name'=>$name,'position'=>0],new Client([]));
        $this->pdo->beginTransaction();try{
            $q=$this->pdo->prepare('SELECT bouquet_channels,bouquet_movies,bouquet_series,bouquet_radios FROM bouquets WHERE id=? FOR UPDATE');$q->execute([$id]);$old=$q->fetch(\PDO::FETCH_ASSOC);if(!$old)throw new \RuntimeException('MIRROR_MAPPING_MISSING');$values=['bouquet_name'=>$name,'bouquet_radios'=>$old['bouquet_radios']?:'[]'];
            foreach(['live'=>'bouquet_channels','movie'=>'bouquet_movies','series'=>'bouquet_series'] as $kind=>$column){$previous=self::ids($old[$column]);
                if(!in_array($kind,$types,true)){$values[$column]=Store::json($previous);continue;}
                $current=self::ids($lists[$kind]??[]);$values[$column]=Store::json(($filter[$kind]??null)===null?$current:$this->scopedMembers($kind,$previous,$current,$filter));
            }
            $this->write('bouquets',$values,$id);$this->pdo->commit();return $id;
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private function scopedMembers(string $kind,array $old,array $current,array $filter): array {
        $selected=$this->selectedCategoryIds($kind,$filter)??[];$inside=[];$table=$kind==='series'?'streams_series':'streams';
        foreach(array_chunk($old,500) as $chunk){$q=$this->pdo->prepare('SELECT t.id,t.category_id FROM catalog_mirror_items m JOIN `'.$table.'` t ON t.id=m.target_id WHERE m.source_uuid=? AND m.kind=? AND m.target_table=? AND t.id IN ('.implode(',',array_fill(0,count($chunk),'?')).')');$q->execute([$this->source,$kind,$table,...$chunk]);foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)if(array_intersect(self::ids($row['category_id']),$selected))$inside[(int)$row['id']]=true;}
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
    public function artwork(array $item,array $art,array $rules=[]): void {
        $m=$this->mapping($item['kind'],$item['id']);if(!$m)throw new \RuntimeException('MIRROR_MAPPING_MISSING');$poster=self::image($art['poster']??'');$still=self::image($art['episode_still']??'');$backdrops=array_values(array_filter(array_map([self::class,'image'],(array)($art['backdrops']??[]))));$tmdb=(int)($art['tmdb_id']??0);$state=preg_match('/^[a-z_]{1,30}$/D',(string)($art['state']??''))?(string)$art['state']:'pending';
        $this->pdo->beginTransaction();try{
            if($item['kind']==='series'){$values=['cover'=>$poster,'cover_big'=>$poster,'backdrop_path'=>Store::json($backdrops)];if($tmdb>0)$values['tmdb_id']=$tmdb;$this->write('streams_series',$values,(int)$m['target_id']);}
            else{$q=$this->pdo->prepare('SELECT movie_properties FROM streams WHERE id=?');$q->execute([$m['target_id']]);$properties=json_decode((string)$q->fetchColumn(),true);if(!is_array($properties))$properties=[];$properties['name']=NameRules::apply($item['name'],$item['kind'],$rules);$properties['movie_image']=$item['kind']==='episode'?$still:$poster;$properties['backdrop_path']=$backdrops;$episodeId=(int)($art['episode_tmdb_id']??0);if($tmdb>0)$properties['tmdb_id']=$item['kind']==='episode'&&$episodeId>0?$episodeId:$tmdb;$values=['stream_icon'=>$item['kind']==='episode'?$still:$poster,'movie_properties'=>json_encode($properties,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)];if($tmdb>0)$values['tmdb_id']=$tmdb;$this->write('streams',$values,(int)$m['target_id']);}
            $q=$this->pdo->prepare('UPDATE catalog_mirror_items SET artwork_hash=?,artwork_state=?,artwork_at=? WHERE source_uuid=? AND kind=? AND external_id=?');$q->execute([Normalizer::hash($item),$state,time(),$this->source,$item['kind'],$item['id']]);$this->pdo->commit();
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
}
