<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Private, disk-backed Master normalization. Never writes to source or target business data. */
final class MasterAdapter {
    public const OPTIONS=['code_conflicts'=>['block','code_active','code_grand'],'missing_categories'=>['block','recover'],'missing_series'=>['block','recover'],'missing_subscribers'=>['block','recover'],'unsupported_content'=>['block','skip'],'episode_numbers'=>['metadata','sort'],'device_bindings'=>['block','reset']];
    private \PDO $db;
    private array $queries=[],$inventory,$fields=[],$maps=[],$counts=[],$issues=[],$examples=[],$options;
    private int $sequence=0,$processed=0;
    private string $secret;
    public static function policies(array $input=[]): array {
        foreach($input as $key=>$value)if(!isset(self::OPTIONS[$key])||!is_string($value)||!in_array($value,self::OPTIONS[$key],true))throw new \RuntimeException('MIGRATION_MASTER_POLICY');
        return array_replace(array_map(static fn($v)=>$v[0],self::OPTIONS),$input);
    }
    public function __construct(private Stage $source,private array $schema,private string $file,array $options=[],private ?\Closure $progress=null) {
        $this->options=self::policies($options);$this->inventory=array_column($source->inventory(),null,'name');$this->secret=random_bytes(32);
        if(Profiles::detect(array_values($this->inventory))!=='xtream_master')throw new \RuntimeException('MIGRATION_MASTER_SIGNATURE');
        $folder=realpath(dirname($file));$sourcePath=realpath($source->path());
        if($folder===false||$folder!==realpath(dirname($source->path()))||!preg_match('/^[A-Za-z0-9_.-]+\.master-stage$/D',basename($file)))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');
        foreach([$file,$file.'-wal',$file.'-shm',$file.'.index',$file.'.index-wal',$file.'.index-shm'] as $p){if(is_link($p)||is_link(dirname($p))||realpath($p)!==false&&realpath($p)===$sourcePath)throw new \RuntimeException('MIGRATION_PRIVATE_PATH');if(is_file($p)&&!unlink($p))throw new \RuntimeException('MIGRATION_WRITE');}
        $mask=umask(0077);try{$this->db=new \PDO('sqlite:'.$file.'.index',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($file.'.index',0600);
            $this->db->exec('PRAGMA journal_mode=WAL;PRAGMA synchronous=FULL;
                CREATE TABLE raw(source TEXT NOT NULL,id TEXT NOT NULL,body TEXT NOT NULL,PRIMARY KEY(source,id)) WITHOUT ROWID;
                CREATE TABLE content(id TEXT PRIMARY KEY,type INTEGER,episode_num INTEGER) WITHOUT ROWID;
                CREATE TABLE outputs(id TEXT NOT NULL,format INTEGER NOT NULL,PRIMARY KEY(id,format)) WITHOUT ROWID;
                CREATE TABLE entities(entity TEXT NOT NULL,id TEXT NOT NULL,n INTEGER NOT NULL,body TEXT NOT NULL,PRIMARY KEY(entity,id));
                CREATE INDEX entity_order ON entities(entity,n);
                CREATE TABLE codes(identity TEXT NOT NULL,source TEXT NOT NULL,id TEXT NOT NULL,body TEXT NOT NULL);
                CREATE INDEX code_lookup ON codes(identity,source,id);');
        }finally{umask($mask);}
    }
    private function query(string $sql,array $args=[]): \PDOStatement {$q=$this->queries[$sql]??=$this->db->prepare($sql);$q->execute($args);return $q;}
    private static function id(mixed $v): string {if(!is_int($v)&&!is_string($v)||!preg_match('/^[1-9][0-9]{0,19}$/D',(string)$v))throw new \RuntimeException('MIGRATION_SOURCE_ID');return (string)$v;}
    private static function compareIds(string $a,string $b): int {return (strlen($a)<=>strlen($b))?:strcmp($a,$b);}
    private function count(string $key,int $n=1): void {$this->counts[$key]=($this->counts[$key]??0)+$n;}
    private function issue(string $code,string $source,mixed $id,bool $blocking=true): void {
        $key=$code.':'.($blocking?'block':'notice');$this->issues[$key]??=['code'=>$code,'blocking'=>$blocking,'count'=>0];$this->issues[$key]['count']++;
        if(count($this->examples)<60)$this->examples[]=['code'=>$code,'source'=>$source,'legacy_id'=>is_scalar($id)&&preg_match('/^[A-Za-z0-9_:.-]{1,128}$/D',(string)$id)?(string)$id:'','blocking'=>$blocking];
    }
    private function checkpoint(): void {if(++$this->processed%1000===0){if(disk_free_space(dirname($this->file))<1073741824)throw new \RuntimeException('MIGRATION_DISK_SPACE');$this->progress?->__invoke(['rows'=>$this->processed,'phase'=>'normalizing']);}}
    private function raw(string $source,mixed $id): ?array {$v=$this->query('SELECT body FROM raw WHERE source=? AND id=?',[$source,(string)$id])->fetchColumn();return $v===false?null:json_decode($v,true,32,JSON_THROW_ON_ERROR);}
    private function entity(string $target,mixed $id): ?array {$v=$this->query('SELECT body FROM entities WHERE entity=? AND id=?',[$target,(string)$id])->fetchColumn();return $v===false?null:json_decode($v,true,32,JSON_THROW_ON_ERROR);}
    private function emit(string $target,string $id,array $row,bool $replace=false): void {
        $row[$this->schema[$target]['primary']]=$id;$row=array_filter($row,fn($v,$k)=>isset($this->schema[$target]['columns'][$k])&&Profiles::allowedColumn($target,$k),ARRAY_FILTER_USE_BOTH);
        $old=$this->entity($target,$id);if($old!==null&&!$replace){if($old!=$row)$this->issue('duplicate_entity',$target,$id);else $this->count('duplicate_entities');return;}
        foreach(array_keys($row) as $field)$this->fields[$target][$field]=true;$body=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);if(strlen($body)>16777216)throw new \RuntimeException('MIGRATION_ROW_LIMIT');
        if($old!==null)$this->query('UPDATE entities SET body=? WHERE entity=? AND id=?',[$body,$target,$id]);else $this->query('INSERT INTO entities VALUES(?,?,?,?)',[$target,$id,++$this->sequence,$body]);
    }
    private function mapping(string $source,string $target): array {
        $key=$source.':'.$target;if(isset($this->maps[$key]))return $this->maps[$key];$columns=$this->inventory[$source]['columns']??[];$map=[];
        foreach($this->schema[$target]['columns'] as $field=>$d){if(!Profiles::allowedColumn($target,$field))continue;$candidates=[$field];if($field===$this->schema[$target]['primary'])$candidates=array_unique([$field,'id','group_id','profile_id','mag_id','device_id']);
            $candidates=array_merge($candidates,match($field){'movie_properties'=>['movie_propeties'],'release_date'=>['releasedate'],'lang'=>['default_lang'],'is_mag'=>['can_gen_mag'],'is_e2'=>['can_gen_e2'],default=>[]});foreach($candidates as $candidate)if(in_array($candidate,$columns,true)){$map[$field]=$candidate;break;}
        }return $this->maps[$key]=$map;
    }
    private function project(string $source,string $target,array $raw): array {
        $types=fn(string $id)=>$this->query('SELECT type FROM content WHERE id=?',[$id])->fetchColumn()?:null;
        $outputs=fn(string $id)=>array_map('intval',$this->query('SELECT format FROM outputs WHERE id=? ORDER BY format',[$id])->fetchAll(\PDO::FETCH_COLUMN));
        return Profiles::row($target,$raw,$this->mapping($source,$target),'xtream',$types,$outputs);
    }
    private function package(mixed $id,mixed $source='packages'): string|int|null {
        if($id===null||$id===''||(string)$id==='0')return $id===null?null:0;if(!in_array($source,['packages','packages_active'],true))throw new \RuntimeException('MIGRATION_MASTER_PACKAGE_SOURCE');return 'pkg:'.$source.':'.self::id($id);
    }
    private static function ids(mixed $v): array {return Profiles::ids($v===null||$v===''?'[]':$v);}
    private function category(mixed $id,string $kind,string $source,mixed $sourceId): ?string {
        if($id===null||$id===''||(string)$id==='0')return null;$id=self::id($id);$raw=$this->raw('stream_categories',$id);if($raw!==null&&($raw['category_type']??'')===$kind)return $id;
        $key='cat:'.$kind.':'.$id;if($this->entity('streams_categories',$key)===null){$recover=$this->options['missing_categories']==='recover';$this->issue('missing_category',$source,$sourceId,!$recover);$this->count($recover?'recovered_categories':'unresolved_categories');$this->emit('streams_categories',$key,['category_name'=>'Recovered '.$kind.' category #'.$id,'category_type'=>$kind,'parent_id'=>0,'cat_order'=>0]);}return $key;
    }
    private function categories(mixed $v,string $kind,string $source,mixed $id): string {
        $ids=is_scalar($v)&&!str_starts_with(ltrim((string)$v),'[')?[(string)$v]:self::ids($v);$out=[];foreach($ids as $old)if(($key=$this->category($old,$kind,$source,$id))!==null)$out[]=$key;return json_encode(array_values(array_unique($out)),JSON_THROW_ON_ERROR);
    }
    private function series(mixed $id,string $source,mixed $sourceId): string {
        $id=self::id($id);if($this->entity('streams_series',$id)===null){$recover=$this->options['missing_series']==='recover';$this->issue('missing_series',$source,$sourceId,!$recover);$this->count($recover?'recovered_series':'unresolved_series');$this->emit('streams_series',$id,['title'=>'Recovered series #'.$id,'category_id'=>'[]','plot'=>'Imported without original series metadata.']);}return $id;
    }
    private function index(): void {
        $this->db->beginTransaction();foreach(['member_groups','reg_users','stream_categories','series','packages','packages_active','pools_active','pool_grand'] as $source)foreach($this->source->rows($source) as $n=>$row){$id=self::id($row[$source==='member_groups'?'group_id':'id']??null);try{$this->query('INSERT INTO raw VALUES(?,?,?)',[$source,$id,json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);}catch(\PDOException){throw new \RuntimeException('MIGRATION_DUPLICATE_SOURCE_ID');}$this->checkpoint();}
        foreach($this->source->rows('user_output') as $row)if(in_array((int)($row['access_output_id']??0),[1,2,3],true))$this->query('INSERT OR IGNORE INTO outputs VALUES(?,?)',[(string)($row['user_id']??''),(int)$row['access_output_id']]);
        foreach($this->source->rows('streams') as $n=>$row){$id=self::id($row['id']??null);$p=json_decode((string)($row['movie_propeties']??$row['movie_properties']??''),true);$episode=$p['episode_num']??$p['episode']??$p['info']['episode_num']??$p['info']['episode']??null;$episode=is_scalar($episode)&&preg_match('/^[1-9][0-9]{0,5}$/D',(string)$episode)?(int)$episode:null;
            try{$this->query('INSERT INTO content VALUES(?,?,?)',[$id,(int)($row['type']??0),$episode]);}catch(\PDOException){throw new \RuntimeException('MIGRATION_DUPLICATE_SOURCE_ID');}$this->checkpoint();}$this->db->commit();
    }
    private function permissions(mixed $value,string $id): string {
        require_once dirname(__DIR__,2).'/Core/Module/PermissionRegistry.php';require_once dirname(__DIR__,2).'/Core/Reference/PermissionReference.php';$allowed=\XcVm\Core\Reference\PermissionReference::keys();$out=[];
        foreach(self::ids($value) as $key){if(is_string($key)&&in_array($key,$allowed,true))$out[]=$key;else $this->issue('permission_omitted','member_groups',$id,false);}return json_encode(array_values(array_unique($out)),JSON_THROW_ON_ERROR);
    }
    private function core(): void {
        $map=Profiles::automatic(array_values($this->inventory),$this->schema,'xtream');uasort($map,static fn($a,$b)=>array_search($a['target'],Profiles::TABLES,true)<=>array_search($b['target'],Profiles::TABLES,true));
        foreach($map as $source=>$m){$t=$m['target'];if(in_array($t,['streams_episodes','users_packages','bouquets'],true))continue;foreach($this->source->rows($source) as $n=>$raw){$this->checkpoint();$id=$raw[$m['columns'][$this->schema[$t]['primary']]]??null;
            try{$id=self::id($id);if($t==='streams'&&!in_array((int)($raw['type']??0),[1,2,3,4,5],true)){$this->issue('unsupported_content',$source,$id,$this->options['unsupported_content']!=='skip');$this->count('skipped_content');continue;}$row=$this->project($source,$t,$raw);
                if(in_array($t,['streams','streams_series'],true)){$kind=$t==='streams_series'||(int)($raw['type']??0)===5?'series':((int)($raw['type']??0)===2?'movie':'live');$row['category_id']=$this->categories($raw['category_id']??null,$kind,$source,$id);}
                if($t==='streams_categories'&&!empty($row['parent_id'])&&!$this->raw('stream_categories',$row['parent_id']))$row['parent_id']=$this->category($row['parent_id'],(string)($raw['category_type']??'live'),$source,$id);
                if($t==='lines')$row['package_id']=$this->package($raw['package_id']??0,$raw['package_source']??'packages');
                if($t==='users'&&!empty($row['override_packages'])){$old=json_decode((string)$row['override_packages'],true,32,JSON_THROW_ON_ERROR);if(!is_array($old))throw new \RuntimeException('MIGRATION_REFERENCE_JSON');$out=[];foreach($old as $k=>$v)$out[$this->package((string)$k)]=$v;$row['override_packages']=json_encode((object)$out,JSON_THROW_ON_ERROR);}
                if($t==='users_groups'&&isset($row['allowed_pages']))$row['allowed_pages']=$this->permissions($row['allowed_pages'],$id);$this->emit($t,$id,$row);
            }catch(\Throwable $e){if($e instanceof \PDOException)throw $e;$this->issue('invalid_'.$t,$source,$id);}
        }}
        foreach(['packages','packages_active'] as $source)foreach($this->source->rows($source) as $n=>$raw){$this->checkpoint();try{$id=$this->package($raw['id']??null,$source);$row=$this->project($source,'users_packages',$raw);if(!empty($row['addon_packages']))$row['addon_packages']=json_encode(array_map(fn($id)=>$this->package($id,$source),self::ids($row['addon_packages'])),JSON_THROW_ON_ERROR);$this->emit('users_packages',(string)$id,$row);}catch(\Throwable){$this->issue('invalid_package',$source,$raw['id']??'');}}
        foreach(['streams_join_categories'=>'stream_id','movies_join_categories'=>'movie_id','series_join_categories'=>'series_id'] as $source=>$field)foreach($this->source->rows($source) as $n=>$raw){$this->checkpoint();try{$id=self::id($raw[$field]??null);$target=$field==='series_id'?'streams_series':'streams';$row=$this->entity($target,$id);if($target==='streams_series'){$this->series($id,$source,$raw['id']??$n);$row=$this->entity($target,$id);}if(!$row){$this->issue('missing_content',$source,$raw['id']??$n);continue;}$kind=$target==='streams_series'?'series':((int)$row['type']===2?'movie':'live');$ids=self::ids($row['category_id']??'[]');$extra=$this->category($raw['category_id']??null,$kind,$source,$raw['id']??$n);if($extra!==null)$ids[]=$extra;$row['category_id']=json_encode(array_values(array_unique($ids)),JSON_THROW_ON_ERROR);$this->emit($target,$id,$row,true);}catch(\Throwable){$this->issue('invalid_extra_category',$source,$raw['id']??$n);}}
        foreach($this->source->rows('series_episodes') as $n=>$raw){$this->checkpoint();try{$id=self::id($raw['id']??null);$stream=self::id($raw['stream_id']??null);$type=$this->query('SELECT type,episode_num FROM content WHERE id=?',[$stream])->fetch(\PDO::FETCH_ASSOC);if(!$type||(int)$type['type']!==5){$this->issue('missing_episode_stream','series_episodes',$id);continue;}$series=$this->series($raw['series_id']??null,'series_episodes',$id);$row=$this->project('series_episodes','streams_episodes',$raw);$row['series_id']=$series;$episode=$raw['episode_num']??$type['episode_num'];if($episode===null&&$this->options['episode_numbers']==='sort')$episode=$raw['sort']??null;if(!is_scalar($episode)||!preg_match('/^[1-9][0-9]{0,5}$/D',(string)$episode)){$this->issue('episode_number_missing','series_episodes',$id);$episode=null;}$row['episode_num']=$episode;$this->emit('streams_episodes',$id,$row);}catch(\Throwable){$this->issue('invalid_episode','series_episodes',$raw['id']??$n);}}
        foreach($this->source->rows('bouquets') as $n=>$raw){$this->checkpoint();try{$this->emit('bouquets',self::id($raw['id']??null),$this->project('bouquets','bouquets',$raw));}catch(\Throwable){$this->issue('invalid_bouquet','bouquets',$raw['id']??$n);}}
    }
    private static function timestamp(mixed $v): int {
        if(is_int($v)||is_string($v)&&ctype_digit($v))return max(0,(int)$v);
        if(!is_string($v)||!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/D',$v))return 0;
        try{return max(0,(new \DateTimeImmutable($v,new \DateTimeZone('UTC')))->getTimestamp());}catch(\Exception){return 0;}
    }
    private function signature(string $source,array $row): string {
        $out=[];foreach(['active','user_id','username','password','start_date','expire_date','admin_enabled','enabled','owner','created_by','pool_id','package_id','package_source','bouquet','max_connections','is_trial','forced_country','protocol','mac','serial'] as $key){$v=$row[$key]??'';if(is_array($v))throw new \RuntimeException('MIGRATION_BINARY_VALUE');$out[$key]=(string)$v;}
        $pool=$this->raw($source==='code_active'?'pools_active':'pool_grand',$row['pool_id']??0)??[];foreach(['duration','duration_unit','max_connections','bouquets','pack_id','package_source','stream_output_format'] as $field)$out['pool_'.$field]=$pool[$field]??null;return hash('sha256',json_encode($out,JSON_THROW_ON_ERROR));
    }
    private function poolPackage(string $source,array $code): array {
        $ps=$source==='code_active'?'pools_active':'pool_grand';$pid=$code['pool_id']??0;$pool=$this->raw($ps,$pid);if((int)$pid>0&&!$pool)$this->issue('missing_pool',$source,$code['id']??'');
        $id=$code['package_id']??0;if(!(int)$id)$id=$pool['pack_id']??0;$key=$this->package($id,$code['package_source']??$pool['package_source']??'packages');$package=$key?$this->entity('users_packages',$key):null;
        if(!$package){$this->issue('missing_package',$source,$code['id']??'');return [$key,$pool];}
        if($pool){$key='pool:'.$ps.':'.self::id($pid);if(!$this->entity('users_packages',$key)){$duration=$pool['duration']??null;$unit=$pool['duration_unit']??'';if(!is_scalar($duration)||!preg_match('/^[1-9][0-9]{0,5}$/D',(string)$duration)||!in_array($unit,['hours','days','months','years'],true)){$this->issue('invalid_pool_duration',$ps,$pid);return [$this->package($id,$code['package_source']??'packages'),$pool];}$package['package_name']='Master آ· '.(string)($pool['name']??('#'.$pid));$package['official_duration']=$package['trial_duration']=(int)$duration;$package['official_duration_in']=$package['trial_duration_in']=$unit;if(isset($pool['max_connections']))$package['max_connections']=$pool['max_connections'];if(isset($pool['bouquets']))$package['bouquets']=$pool['bouquets'];$this->emit('users_packages',$key,$package);$this->count('pool_packages');}}
        return [$key,$pool];
    }
    private function code(string $source,array $raw,string $identity): void {
        foreach(['mac','serial'] as $field){$v=trim((string)($raw[$field]??''));if(!in_array($v,['','[]','null','{}'],true))$this->issue('device_bindings_reset',$source,$raw['id']??'',$this->options['device_bindings']!=='reset');}
        [$package,$pool]=$this->poolPackage($source,$raw);$owner=(int)($raw['owner']??0)?:((int)($pool['owner']??0)?:((int)($raw['created_by']??0)));$bouquets=$raw['bouquet']??$pool['bouquets']??'[]';$formats=$pool['stream_output_format']??null;if(!$formats&&$package)$formats=$this->entity('users_packages',$package)['output_formats']??'[1,2,3]';$max=(int)($raw['max_connections']??$pool['max_connections']??1);if($max<1){$this->issue('invalid_connections',$source,$raw['id']??'');return;}
        $uid=(int)($raw['user_id']??0);$line=$uid>0?$this->entity('lines',(string)$uid):null;$started=self::timestamp($raw['start_date']??0);$expires=self::timestamp($raw['expire_date']??0);$bound=!empty($raw['active'])||$uid>0||$started>0||$expires>0;
        if($line){if($expires>0&&(int)($line['exp_date']??0)!==$expires)$this->issue('subscriber_expiry_conflict',$source,$raw['id']??'');if((string)($raw['username']??'')!==''&&($line['username']??null)!==$raw['username']||(string)($raw['password']??'')!==''&&($line['password']??null)!==$raw['password'])$this->issue('subscriber_credentials_conflict',$source,$raw['id']??'');$lid=(string)$uid;$line['is_activecode']=1;$this->emit('lines',$lid,$line,true);}
        else{if($bound&&$this->options['missing_subscribers']!=='recover')$this->issue('missing_subscriber',$source,$raw['id']??'');$lid=$uid>0?(string)$uid:'code-line:'.$identity;$username=$bound?(string)($raw['username']??''):'hm_'.substr(hash_hmac('sha256','u:'.$identity,$this->secret),0,24);$password=$bound?(string)($raw['password']??''):rtrim(strtr(base64_encode(hash_hmac('sha256','p:'.$identity,$this->secret,true)),'+/','-_'),'=');if($username===''||$password===''||$bound&&$expires===0){$this->issue('subscriber_recovery_incomplete',$source,$raw['id']??'');return;}
            $line=['member_id'=>$owner,'username'=>$username,'password'=>$password,'exp_date'=>$bound?$expires:null,'admin_enabled'=>(int)($raw['admin_enabled']??1),'enabled'=>$bound?(int)($raw['enabled']??1):0,'bouquet'=>$bouquets,'allowed_outputs'=>$formats,'max_connections'=>$max,'is_trial'=>(int)($raw['is_trial']??0),'package_id'=>$package,'is_activecode'=>1,'force_server_id'=>0,'forced_country'=>$raw['forced_country']??null,'created_at'=>$started?:self::timestamp($raw['created_at']??0),'admin_notes'=>$raw['admin_notes']??null,'reseller_notes'=>$raw['reseller_notes']??null];$this->emit('lines',$lid,$line);$this->count($bound?'recovered_subscribers':'stock_subscribers');}
        $status=!empty($raw['enabled']??1)&&!empty($raw['admin_enabled']??1)?($bound?2:1):0;$activated=$bound?($started?:max(1,self::timestamp($raw['created_at']??0))):null;if($bound&&!$started)$this->issue('activation_timestamp_recovered',$source,$raw['id']??'',false);if(!empty($raw['protocol']))$this->issue('vendor_protocol_not_copied',$source,$raw['id']??'',false);
        $this->emit('activation_codes','code:'.$identity,['activation_code'=>strtoupper(trim((string)$raw['code'])),'batch_name'=>$pool['name']??('Master '.$source),'subscriber_id'=>$lid,'status'=>$status,'created_by'=>$owner,'package_id'=>$package,'bouquets'=>$bouquets,'is_trial'=>(int)($raw['is_trial']??0),'purchase_cost'=>'0','forced_country'=>$raw['forced_country']??null,'max_connections'=>$max,'activated_at'=>$activated,'created_at'=>self::timestamp($raw['created_at']??0)?:null]);
    }
    private function codes(): void {
        $this->db->beginTransaction();foreach(['code_active','code_grand'] as $source)foreach($this->source->rows($source) as $n=>$raw){$this->checkpoint();$this->count('source_codes');try{$id=self::id($raw['id']??null);$clean=strtoupper(trim((string)($raw['code']??'')));if(!preg_match('/^[A-Z0-9]{6,50}$/D',$clean)){$this->issue('invalid_code',$source,$id);continue;}$identity=hash_hmac('sha256',$clean,$this->secret);$this->query('INSERT INTO codes VALUES(?,?,?,?)',[$identity,$source,$id,json_encode($raw,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);}catch(\Throwable){$this->issue('invalid_code',$source,$raw['id']??$n);}}$this->db->commit();$this->db->beginTransaction();$cursor=$this->db->query('SELECT DISTINCT identity FROM codes ORDER BY identity');
        while(($identity=$cursor->fetchColumn())!==false){$this->checkpoint();$query=$this->query('SELECT source,id,body FROM codes WHERE identity=?',[$identity]);$chosen=null;$signature=null;$different=false;$n=0;$preferred=$this->options['code_conflicts'];
            while($r=$query->fetch(\PDO::FETCH_ASSOC)){$n++;$r['row']=json_decode($r['body'],true,32,JSON_THROW_ON_ERROR);$sig=$this->signature($r['source'],$r['row']);if($signature!==null&&$signature!==$sig)$different=true;$signature??=$sig;$r['time']=self::timestamp($r['row']['updated_at']??0);
                if($chosen===null||(($r['source']===$preferred?0:1)<=>($chosen['source']===$preferred?0:1))<0||($r['source']===$preferred)===($chosen['source']===$preferred)&&($r['time']>$chosen['time']||$r['time']===$chosen['time']&&self::compareIds($r['id'],$chosen['id'])>0))$chosen=$r;
            }
            if($different){$this->count('code_conflicts');$this->issue('code_conflict',$chosen['source'],$chosen['id'],$preferred==='block');}$this->count('deduplicated_code_rows',$n-1);$this->count('unique_codes');
            try{$this->code($chosen['source'],$chosen['row'],$identity);}catch(\Throwable $e){if($e instanceof \PDOException)throw $e;$this->issue('invalid_code_configuration',$chosen['source'],$chosen['id']);}
        }$this->db->commit();
    }

    public function normalize(): array {
        $this->index();$this->db->beginTransaction();$this->core();$this->db->commit();$this->codes();$stage=new Stage($this->file);foreach(Profiles::TABLES as $target){if(empty($this->fields[$target]))continue;$fields=array_keys($this->fields[$target]);$stage->table($target,$fields);$rows=$this->query('SELECT body FROM entities WHERE entity=? ORDER BY n',[$target]);$n=0;while(($body=$rows->fetchColumn())!==false){$row=json_decode($body,true,32,JSON_THROW_ON_ERROR);foreach($fields as $field)if(!array_key_exists($field,$row))$row[$field]=$this->schema[$target]['columns'][$field]['default'];$stage->add($target,$row,++$n);$this->checkpoint();}}$stage->flush();
        $blocking=array_sum(array_column(array_filter($this->issues,static fn($i)=>$i['blocking']),'count'));$handled=array_values(array_unique(array_merge(array_keys(Profiles::automatic(array_values($this->inventory),$this->schema,'xtream')),['packages_active','pools_active','pool_grand','code_active','code_grand','user_output','streams_join_categories','movies_join_categories','series_join_categories'])));
        $omitted=[];foreach($handled as $source){if(!isset($this->inventory[$source])||!$this->inventory[$source]['rows'])continue;$target=Profiles::target($source,'xtream');if($source==='packages_active')$target='users_packages';$used=$target&&isset($this->schema[$target])?array_values($this->mapping($source,$target)):[];
            if(in_array($source,['code_active','code_grand'],true))$used=['id','code','active','user_id','username','password','start_date','expire_date','owner','created_by','pool_id','package_id','package_source','bouquet','max_connections','is_trial','admin_enabled','enabled','forced_country','created_at','updated_at','admin_notes','reseller_notes'];
            elseif(in_array($source,['pools_active','pool_grand'],true))$used=['id','name','owner','pack_id','package_source','duration','duration_unit','max_connections','bouquets','stream_output_format'];
            elseif(in_array($source,['user_output','streams_join_categories','movies_join_categories','series_join_categories'],true))$used=$this->inventory[$source]['columns'];
            $used=array_merge($used,['package_source']);$extra=array_values(array_diff($this->inventory[$source]['columns'],$used));if($extra)$omitted[$source]=$extra;
        }
        return ['stage'=>$stage,'report'=>['version'=>1,'policies'=>$this->options,'counts'=>$this->counts,'blocking_count'=>$blocking,'issues'=>array_values($this->issues),'examples'=>$this->examples,'handled_tables'=>$handled,'omitted_fields'=>$omitted,'unsupported_tables'=>array_values(array_diff(array_keys($this->inventory),$handled))]];
    }
}
