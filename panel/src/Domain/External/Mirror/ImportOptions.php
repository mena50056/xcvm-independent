<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** Typed local addition settings. Provider identity, URLs and artwork are never configurable here. */
final class ImportOptions {
    public const KINDS = ['live', 'movie', 'series', 'episode'];
    public const SECRETS = ['user_agent', 'http_proxy', 'cookie', 'headers', 'external_push', 'custom_ffmpeg'];
    private static ?array $definitions = null;
    private static ?\WeakMap $schemaCache = null;

    private static function fields(): array {
        if (self::$definitions !== null) return self::$definitions;
        $out = [];
        foreach (self::KINDS as $kind) {
            $fields = [];
            $add = static function (string $key, string $type, string $group, array $extra = []) use (&$fields): void {
                $fields[$key] = ['key'=>$key, 'type'=>$type, 'group'=>$group, 'labelKey'=>$key] + $extra;
            };
            $add('include', 'boolean', 'selection', ['default'=>true]);
            foreach (['category','bouquet'] as $routing) {
                if($kind==='episode'&&$routing==='bouquet')continue;
                $add($routing.'_mode', 'enum', 'routing', ['options'=>['source','append','replace'], 'default'=>'source']);
                $add($routing.'_ids', 'ids', 'routing', ['max'=>500, 'default'=>[]]);
            }
            $add('name', 'string', 'metadata', ['max'=>255, 'item_only'=>true]);
            if ($kind !== 'series') {
                $add('mode', 'enum', 'delivery', ['options'=>['direct','protected','relay'], 'default'=>'direct']);
                $add('servers', 'servers', 'delivery', ['max'=>100, 'modes'=>['protected','relay'], 'default'=>[], 'protected_main_only'=>$kind!=='live']);
                $add('notes', 'text', 'metadata', ['max'=>8192]);
                $add('custom_sid', 'string', 'metadata', ['max'=>150, 'item_only'=>true]);
            }
            if ($kind === 'live') {
                foreach (['gen_timestamps','read_native','stream_all','force_ffmpeg','fps_restart','allow_record','rtmp_output'] as $key)
                    $add($key, 'boolean', 'processing', ['default'=>false, 'modes'=>['relay']]);
                foreach (['fps_threshold'=>[0,100], 'probesize_ondemand'=>[0,100000000], 'llod'=>[0,2], 'delay_minutes'=>[0,1440], 'tv_archive_duration'=>[0,365]] as $key=>$range)
                    $add($key, 'integer', 'processing', ['min'=>$range[0], 'max'=>$range[1], 'modes'=>['relay']]);
                foreach (['tv_archive_server_id','vframes_server_id'] as $key)
                    $add($key, 'integer', 'processing', ['min'=>0, 'max'=>2147483647, 'modes'=>['relay']]);
                $add('custom_map', 'string', 'processing', ['max'=>2048, 'modes'=>['relay']]);
                $add('custom_ffmpeg', 'string', 'processing', ['max'=>8192, 'modes'=>['relay'], 'secret'=>true]);
                $add('auto_restart', 'restart', 'processing', ['modes'=>['relay']]);
                $add('external_push', 'push', 'processing', ['modes'=>['relay'], 'secret'=>true]);
                $add('adaptive_link', 'ids', 'processing', ['max'=>100, 'modes'=>['relay'], 'item_only'=>true]);
                $add('epg_id', 'integer', 'epg', ['min'=>0, 'max'=>2147483647]);
                $add('channel_id', 'string', 'epg', ['max'=>255, 'item_only'=>true]);
                $add('epg_lang', 'string', 'epg', ['max'=>32]);
                $add('epg_offset', 'integer', 'epg', ['min'=>-168, 'max'=>168]);
                foreach (['user_agent'=>1024, 'http_proxy'=>2048, 'cookie'=>4096, 'headers'=>8192, 'force_input_acodec'=>64] as $key=>$max) {
                    $modes = in_array($key, ['user_agent','http_proxy','cookie'], true) ? ['protected','relay'] : ['relay'];
                    $add($key, $key==='headers'?'text':'string', 'source', ['max'=>$max, 'modes'=>$modes, 'secret'=>in_array($key,self::SECRETS,true)]);
                }
                $add('skip_ffprobe', 'boolean', 'source', ['modes'=>['relay'], 'default'=>false]);
                $add('max_height', 'integer', 'source', ['min'=>0, 'max'=>16384, 'modes'=>['relay']]);
            } else {
                $add('tmdb_id', 'integer', 'metadata', ['min'=>0, 'max'=>2147483647, 'item_only'=>true]);
                if($kind==='episode')$fields['tmdb_id']['labelKey']='parent_tmdb_id';
                foreach (['plot'=>16384, 'cast'=>8192, 'director'=>255, 'genre'=>255, 'release_date'=>32] as $key=>$max)
                    $add($key, $key==='plot'||$key==='cast'?'text':'string', 'metadata', ['max'=>$max, 'item_only'=>true]);
                $add('rating', $kind==='series'?'integer':'number', 'metadata', ['min'=>0, 'max'=>10, 'item_only'=>true]);
                $add('episode_run_time', 'integer', 'metadata', ['min'=>0, 'max'=>1440, 'item_only'=>true]);
                if ($kind !== 'episode') {
                    $add('year', 'integer', 'metadata', ['min'=>0, 'max'=>2100, 'item_only'=>true]);
                    $add('youtube_trailer', 'string', 'metadata', ['max'=>2048, 'item_only'=>true]);
                }
                if ($kind === 'movie') $add('country', 'string', 'metadata', ['max'=>255, 'item_only'=>true]);
                if ($kind !== 'series') {
                    foreach (['read_native','remove_subtitles'] as $key)
                        $add($key, 'boolean', 'processing', ['default'=>false, 'modes'=>['relay']]);
                    $add('movie_subtitles', 'string', 'processing', ['max'=>4096, 'modes'=>['relay'], 'item_only'=>true]);
                    $add('target_container', 'enum', 'processing', ['options'=>['','mp4','mkv','avi','flv','mpg','wmv','mov','m4v','ts','3gp'], 'modes'=>['relay']]);
                }
            }
            if ($kind !== 'series') $add('transcode_profile_id', 'integer', 'processing', ['min'=>0, 'max'=>2147483647, 'modes'=>['relay']]);
            $out[$kind] = $fields;
        }
        return self::$definitions = $out;
    }
    public static function describe(): array {
        $out=[]; foreach(self::fields() as $kind=>$fields) $out[$kind]=['fields'=>array_values($fields)];
        return ['kinds'=>$out,'capabilities'=>['artwork'=>'tmdb_only','auto_start'=>false,'protected_live_output'=>['ts'],'episode_bouquets'=>'series','movie_symlink'=>false]];
    }
    private static function invalid(string $suffix='INVALID'): never { throw new \RuntimeException('MIRROR_ADDITION_'.$suffix); }
    private static function integer(mixed $value,int $min,int $max): int {
        if (!(is_int($value)||(is_string($value)&&preg_match('/^-?(?:0|[1-9][0-9]{0,10})$/D',$value)))) self::invalid();
        $n=filter_var($value,FILTER_VALIDATE_INT); if($n===false||$n<$min||$n>$max)self::invalid(); return $n;
    }
    private static function bool(mixed $value): bool {
        if (!in_array($value,[true,false,0,1,'0','1'],true))self::invalid(); return $value===true||$value===1||$value==='1';
    }
    private static function ids(mixed $value,int $max): array {
        if(!is_array($value)||!array_is_list($value)||count($value)>$max)self::invalid();$out=[];
        foreach($value as $id){$id=self::integer($id,1,2147483647);if(in_array($id,$out,true))self::invalid();$out[]=$id;}return $out;
    }
    private static function text(mixed $value,int $max,bool $multiline=false): string {
        if(!is_string($value)||!preg_match('//u',$value)||mb_strlen($value,'UTF-8')>$max||preg_match($multiline?'/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/':'/[\x00-\x1f\x7f]/',$value))self::invalid();return $value;
    }
    private static function nodes(mixed $value): array {
        if(!is_array($value)||!array_is_list($value)||count($value)>100)self::invalid('SERVER_INVALID');$out=[];$parents=[];
        foreach($value as $node){if(!is_array($node)||array_diff(array_keys($node),['id','parent_id','on_demand'])||!array_key_exists('id',$node))self::invalid('SERVER_INVALID');
            $id=self::integer($node['id'],1,2147483647);$parent=self::integer($node['parent_id']??0,0,2147483647);if(isset($parents[$id])||$id===$parent)self::invalid('SERVER_INVALID');
            $parents[$id]=$parent;$out[]=['id'=>$id,'parent_id'=>$parent,'on_demand'=>self::bool($node['on_demand']??false)];}
        foreach($parents as $id=>$parent){$seen=[$id=>true];while($parent){if(!array_key_exists($parent,$parents)||isset($seen[$parent]))self::invalid('SERVER_INVALID');$seen[$parent]=true;$parent=$parents[$parent];}}return $out;
    }
    private static function restart(mixed $value): array {
        if($value===[])return [];if(!is_array($value)||array_diff(array_keys($value),['days','at'])||!is_array($value['days']??null)||!array_is_list($value['days'])||count($value['days'])>7||!is_string($value['at']??null)||!preg_match('/^(?:2[0-3]|[01][0-9]):[0-5][0-9]$/D',$value['at']))self::invalid();
        $days=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];if(array_diff($value['days'],$days)||count(array_unique($value['days']))!==count($value['days']))self::invalid();return ['days'=>$value['days'],'at'=>$value['at']];
    }
    private static function push(mixed $value): array {
        if(!is_array($value)||count($value)>100)self::invalid();$out=[];
        foreach($value as $id=>$urls){$id=self::integer($id,1,2147483647);if(!is_array($urls)||!array_is_list($urls)||count($urls)>20)self::invalid();foreach($urls as $url){$url=self::text($url,4096);if(!preg_match('~^rtmps?://[^\s]+$~iD',$url))self::invalid();}$out[(string)$id]=$urls;}return $out;
    }
    public static function normalize(string $kind,array $profile,bool $item=false): array {
        $fields=self::fields()[$kind]??null;if($fields===null||($profile!==[]&&array_is_list($profile))||count($profile)>80)self::invalid();$out=[];
        foreach($profile as $key=>$value){$field=$fields[$key]??null;if(!$field||(!$item&&!empty($field['item_only'])))self::invalid('FIELD');
            $out[$key]=match($field['type']){
                'boolean'=>self::bool($value), 'integer'=>self::integer($value,$field['min'],$field['max']),
                'number'=>self::number($value,$field['min'],$field['max']),
                'string','text'=>self::text($value,$field['max'],$field['type']==='text'),
                'enum'=>is_string($value)&&in_array($value,$field['options'],true)?$value:self::invalid(),
                'ids'=>self::ids($value,$field['max']), 'servers'=>self::nodes($value), 'restart'=>self::restart($value), 'push'=>self::push($value), default=>self::invalid()
            };
            if($key==='name'&&!preg_match('/[^\p{Z}\s]/u',$out[$key]))self::invalid();
        }
        if(strlen(json_encode($out,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE))>65536)self::invalid();return $out;
    }
    private static function number(mixed $value,int $min,int $max): int|float {
        if(!(is_int($value)||is_float($value)||(is_string($value)&&preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/D',$value))))self::invalid();
        $n=0+$value;if(!is_finite((float)$n)||$n<$min||$n>$max)self::invalid();return $n;
    }
    public static function effective(array $defaults,array $override): array {
        if(array_key_exists('mode',$override)){
            $modes=[];foreach(self::fields() as $fields)foreach($fields as $key=>$field)if(isset($field['modes']))$modes[$key]=array_values(array_unique([...($modes[$key]??[]),...$field['modes']]));
            foreach($defaults as $key=>$value)if(!array_key_exists($key,$override)&&isset($modes[$key])&&!in_array($override['mode'],$modes[$key],true))unset($defaults[$key]);
        }
        foreach(['category','bouquet'] as $route)if(($override[$route.'_mode']??null)==='source'&&!array_key_exists($route.'_ids',$override))unset($defaults[$route.'_ids']);
        return array_replace($defaults,$override);
    }
    public static function redact(array $profile): array {foreach(self::SECRETS as $key)if(array_key_exists($key,$profile))$profile[$key]='';return $profile;}
    public static function secretStatus(array $profile): array {$out=[];foreach(self::SECRETS as $key)if(array_key_exists($key,$profile))$out[$key]=$profile[$key]!==''&&$profile[$key]!==[];return $out;}
    private static function neutral(mixed $value): bool {return in_array($value,[false,0,0.0,'',[]],true);}
    private static function references(\PDO $pdo,string $table,string $column,array $ids,?string $where=null,array $args=[]): void {
        if(!$ids)return;$ids=array_values(array_unique($ids));$q=$pdo->prepare('SELECT `'.$column.'` FROM `'.$table.'` WHERE `'.$column.'` IN ('.implode(',',array_fill(0,count($ids),'?')).')'.($where?' AND '.$where:''));$q->execute([...$ids,...$args]);
        if(count($q->fetchAll(\PDO::FETCH_COLUMN))!==count($ids))self::invalid('REFERENCE');
    }
    /** Read-only, including target-column charset/length checks before any import write. */
    public static function validate(\PDO $pdo,string $kind,array $profile): void {
        $profile=self::normalize($kind,$profile,true);if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')self::invalid();$mode=$profile['mode']??'direct';
        if(($profile['include']??true)===false)return;
        foreach($profile as $key=>$value){$field=self::fields()[$kind][$key];if(isset($field['modes'])&&!in_array($mode,$field['modes'],true)&&!self::neutral($value))self::invalid('INCOMPATIBLE');}
        foreach(['category','bouquet'] as $route)if(($profile[$route.'_mode']??'source')==='source'&&!empty($profile[$route.'_ids']))self::invalid('INCOMPATIBLE');
        if($kind!=='series'&&$mode!=='direct'){
            $nodes=$profile['servers']??[];if(!$nodes)self::invalid('SERVER_REQUIRED');$ids=array_column($nodes,'id');$q=$pdo->prepare('SELECT id,enabled,server_type,timeshift_only,is_main FROM servers WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);$servers=$q->fetchAll(\PDO::FETCH_UNIQUE|\PDO::FETCH_ASSOC);
            foreach($nodes as $node){$s=$servers[$node['id']]??null;if(!$s||(int)$s['enabled']!==1||(int)$s['server_type']!==0||(int)$s['timeshift_only']!==0||($mode==='protected'&&($node['parent_id']!==0||$node['on_demand'])))self::invalid('SERVER_INVALID');if($mode==='protected'&&in_array($kind,['movie','episode'],true)&&(int)$s['is_main']!==1)self::invalid('VOD_MAIN');}
        }
        if(!empty($profile['transcode_profile_id']))self::references($pdo,'profiles','profile_id',[$profile['transcode_profile_id']]);
        if(!empty($profile['epg_id']))self::references($pdo,'epg','id',[$profile['epg_id']]);
        foreach(['tv_archive_server_id','vframes_server_id'] as $key)if(!empty($profile[$key]))self::references($pdo,'servers','id',[$profile[$key]],'enabled=1 AND server_type=0');
        if(!empty($profile['tv_archive_duration'])&&empty($profile['tv_archive_server_id']))self::invalid('INCOMPATIBLE');
        if(!empty($profile['adaptive_link']))self::references($pdo,'streams','id',$profile['adaptive_link'],'type=1');
        if(!empty($profile['external_push']))self::references($pdo,'servers','id',array_map('intval',array_keys($profile['external_push'])),'enabled=1 AND server_type=0');
        if(!empty($profile['category_ids']))self::references($pdo,'streams_categories','id',$profile['category_ids'],'category_type=?',[$kind==='episode'?'series':$kind]);
        if(!empty($profile['bouquet_ids']))self::references($pdo,'bouquets','id',$profile['bouquet_ids']);
        if(!empty($profile['movie_subtitles'])){if(!preg_match('~^s:([1-9][0-9]{0,9}):(/[^\x00-\x1f\x7f]*)$~D',$profile['movie_subtitles'],$m))self::invalid();self::references($pdo,'servers','id',[(int)$m[1]],'enabled=1 AND server_type=0');}
        $data=self::columns($kind,$profile);self::validateText($pdo,$kind==='series'?'streams_series':'streams',$data['fields']);
        foreach($data['options'] as $value)self::validateText($pdo,'streams_options',['value'=>$value]);
    }
    private static function validateText(\PDO $pdo,string $table,array $values): void {
        self::$schemaCache??=new \WeakMap();$schema=self::$schemaCache[$pdo]??[];
        if(!isset($schema[$table])){$schema[$table]=$pdo->query('SHOW FULL COLUMNS FROM `'.$table.'`')->fetchAll(\PDO::FETCH_UNIQUE|\PDO::FETCH_ASSOC);self::$schemaCache[$pdo]=$schema;}
        foreach($values as $key=>$value)if(is_string($value)){
            $column=$schema[$table][$key]??null;if(!$column)self::invalid('FIELD');if(preg_match('/^(?:var)?char\(([0-9]+)\)/i',$column['Type'],$m)&&mb_strlen($value,'UTF-8')>(int)$m[1])throw new \RuntimeException('MIRROR_TARGET_TEXT_LIMIT');
            if(!str_starts_with((string)($column['Collation']??''),'utf8mb4_')&&preg_match('/[\x{10000}-\x{10ffff}]/u',$value))throw new \RuntimeException('MIRROR_UNSUPPORTED_TEXT');
        }
    }
    /** Convert only explicitly configured keys; no unchecked SQL-column passthrough. */
    public static function columns(string $kind,array $profile): array {
        $fields=[];$properties=[];$options=[];
        $propertyKeys=['plot','cast','director','genre','release_date','episode_run_time','youtube_trailer','rating','country'];
        $optionIds=['user_agent'=>1,'http_proxy'=>2,'cookie'=>17,'headers'=>19,'skip_ffprobe'=>21,'force_input_acodec'=>20,'max_height'=>22];
        foreach($profile as $key=>$value){
            if(in_array($key,['include','category_mode','category_ids','bouquet_mode','bouquet_ids','servers'],true))continue;
            if($key==='mode'){$fields['direct_source']=$value==='relay'?0:1;$fields['direct_proxy']=$value==='protected'?1:0;if($value==='protected')$fields['movie_symlink']=0;continue;}
            if($key==='name'){$fields[$kind==='series'?'title':'stream_display_name']=$value;if(in_array($kind,['movie','episode'],true))$properties['name']=$value;continue;}
            if(isset($optionIds[$key])){$options[$optionIds[$key]]=is_bool($value)?($value?'1':''):((string)$value);continue;}
            if($kind!=='series'&&in_array($key,$propertyKeys,true)){$properties[$key]=$value;if($key==='plot')$properties['description']=$value;if($key==='cast')$properties['actors']=$value;if($key==='episode_run_time'){$seconds=$value*60;$properties['duration_secs']=$seconds;$properties['duration']=sprintf('%02d:%02d:%02d',intdiv($seconds,3600),intdiv($seconds,60)%60,$seconds%60);}if($key!=='rating')continue;}
            if($key==='transcode_profile_id')$fields['enable_transcode']=$value>0?1:0;
            if($key==='auto_restart'||$key==='external_push'||$key==='adaptive_link')$value=Store::json($value);
            if($key==='movie_subtitles'){$value=$value===''?null:self::subtitle($value);}
            if(in_array($key,['tmdb_id','year'],true)&&$value===0)$value=null;
            if($key==='tmdb_id'&&$kind==='movie')$properties['tmdb_id']=$value;
            $fields[$key]=is_bool($value)?(int)$value:$value;
        }
        return ['fields'=>$fields,'properties'=>$properties,'options'=>$options];
    }
    private static function subtitle(string $value): string { $parts=explode(':',$value,3);return Store::json(['files'=>[$parts[2]??''],'names'=>['Subtitles'],'charset'=>['UTF-8'],'location'=>(int)($parts[1]??0)]); }
}
