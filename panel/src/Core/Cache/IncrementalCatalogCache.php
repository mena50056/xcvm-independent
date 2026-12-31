<?php
declare(strict_types=1);

namespace XcVm\Core\Cache;

use PDO;
use RuntimeException;
use XcVm\Domain\External\CatalogMirrorOrder;

/**
 * Scheduled cache reconciliation. The source is read only. Small primary-key
 * ranges are fingerprinted, including legacy rows without timestamps; only
 * changed entities are sent to the normal writers. Durable hash shards and
 * pending queues contain IDs/hashes, never subscriber credentials or sources.
 * No watermark is advanced after a failed read or a failed output write.
 */
final class IncrementalCatalogCache {
    private const WIDTH = 500;
    private const VERSION = 1;
    private string $dir;
    private array $state;
    private float $deadline;
    private array $stats = ['checked'=>0,'changed'=>0,'written'=>0,'deleted'=>0];
    private array $schemas = [];
    private ?array $streamTypes = null;
    private bool $healthySlice = false;
    private bool $completeSlice = false;
    private array $tables = [
        ['streams_types','type_id'], ['users_groups','group_id'], ['users_packages','id'], ['bouquets','id'],
        ['catalog_mirror_items','target_id'], ['lines','id'], ['mag_devices','mag_id'], ['streams','id'],
        ['streams_servers','server_stream_id'], ['streams_series','id'],
        ['streams_episodes','id'],
    ];

    /**
     * callbacks: lines(list<int>), streams(list<int>), groups(), maps(), dynamic().
     * They may return written/deleted counters or false; failures must throw.
     * paths: cache, streams, lines, series, all private cache directories.
     */
    public function __construct(private PDO $pdo, private array $paths, private array $callbacks, private array $settings = []) {
        foreach (['cache','streams','lines','series'] as $key) {
            if (!isset($paths[$key]) || !is_dir($paths[$key]) || is_link($paths[$key])) throw new RuntimeException('CACHE_INCREMENTAL_DIRECTORY');
            $this->paths[$key] = rtrim($paths[$key], '/') . '/';
        }
        $this->dir = $this->paths['cache'] . 'incremental-v1/';
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700)) throw new RuntimeException('CACHE_INCREMENTAL_STATE_DIRECTORY');
        if (is_link($this->dir)) throw new RuntimeException('CACHE_INCREMENTAL_STATE_LINK');
        $this->state = $this->readJson($this->dir.'state.json', ['version'=>self::VERSION,'phase'=>0,'cursor'=>-1,'flags'=>[],'settings'=>[]]);
        if (($this->state['version'] ?? null) !== self::VERSION || !is_int($this->state['phase'] ?? null) || !is_int($this->state['cursor'] ?? null)) throw new RuntimeException('CACHE_INCREMENTAL_STATE_INVALID');
    }

    /** A successful, explicit full rebuild is the recovery point for damaged input metadata. */
    public static function resetAfterFullRebuild(string $cacheDir): void {
        $base=rtrim($cacheDir,'/').'/';$source=$base.'incremental-v1';
        if(!file_exists($source))return;
        if(!is_dir($source)||is_link($source))throw new RuntimeException('CACHE_INCREMENTAL_RECOVERY_DIRECTORY');
        $target=$base.'incremental-v1.pre-force-'.time().'-'.getmypid();
        if(file_exists($target)||!@rename($source,$target))throw new RuntimeException('CACHE_INCREMENTAL_RECOVERY_RENAME');
    }

    /** Complete means the whole reconciliation cycle finished, not merely its budget slice. */
    public function run(int $maxSeconds = 240, int $batchSize = 500): array {
        $this->deadline = microtime(true) + max(1,min(240,$maxSeconds));
        $batchSize = max(1,min(self::WIDTH,$batchSize));
        $lock = @fopen($this->paths['cache'].'cache_engine.lock','c');
        if (!$lock || !flock($lock, LOCK_EX|LOCK_NB)) {
            if (is_resource($lock)) fclose($lock);
            return $this->report(false,'locked');
        }
        try {
            $this->call('started');
            $this->settingsDependencies();
            if($this->state['phase']===0&&$this->state['cursor']===-1)$this->checkGlobalOutputs();
            while ($this->state['phase'] < count($this->tables)) {
                if ($this->expired()) return $this->report(false,'budget');
                [$table,$pk] = $this->tables[$this->state['phase']];
                if ($table==='streams' && !empty($this->state['flags']['stream_rights'])) {
                    $this->call('maps'); $this->state['flags']['maps']=false;
                    $this->invalidateIndex('streams');$this->state['flags']['stream_rights']=false;$this->saveState();
                }
                if (!$this->scan($table,$pk)) return $this->report(false,'budget');
                $this->state['phase']++; $this->state['cursor']=-1; $this->saveState();
            }
            if (!empty($this->state['flags']['maps'])) { $this->call('maps');$this->state['flags']['maps']=false;$this->saveState(); }
            foreach (['series','map','rights'] as $queue) {
                if (!$this->drain($queue,$batchSize)) return $this->report(false,'budget');
            }
            if ($this->expired()) return $this->report(false,'budget');
            if (!empty($this->state['flags']['categories'])) $this->seriesCategories();
            if(!is_file($this->paths['series'].'series_categories'))$this->seriesCategories();
            if(!is_file($this->paths['series'].'series_map'))$this->put($this->paths['series'].'series_map',igbinary_serialize([]));
            if (!empty($this->state['flags']['groups'])) $this->call('groups');
            if ($this->expired()) return $this->report(false,'budget');
            $this->call('dynamic');
            $this->state['phase']=0; $this->state['cursor']=-1; $this->state['flags']=[];
            $this->state['completed_at']=time(); $this->saveState();
            $this->call('completed');
            return $this->report(true,'complete');
        } finally {
            try { $this->call('slice_finished',$this->healthySlice,$this->completeSlice); }
            finally { flock($lock,LOCK_UN); fclose($lock); }
        }
    }

    private function report(bool $complete,string $reason): array {
        $this->healthySlice=in_array($reason,['complete','budget'],true);$this->completeSlice=$complete;
        $pending=0; foreach (['series','map','rights'] as $kind) foreach (glob($this->dir.'queue-'.$kind.'/*.json') ?: [] as $file) $pending+=count($this->readJson($file,[]));
        $result=['mode'=>'incremental','complete'=>$complete,'reason'=>$reason,'phase'=>$this->state['phase'],'cursor'=>$this->state['cursor'],'pending'=>$pending]+$this->stats;
        $this->json($this->dir.'last-run.json',$result);
        return $result;
    }

    private function settingsDependencies(): void {
        $now=[]; foreach (['case_sensitive_line','channel_number_type','vod_sort_newest'] as $key) $now[$key]=$this->settings[$key]??null;
        if (($this->state['settings']??[]) !== $now) {
            $this->state['settings']=$now; $this->mark('maps','groups');
        }
        $this->saveState();
    }

    private function schema(string $table): array {
        if (array_key_exists($table,$this->schemas)) return $this->schemas[$table];
        $q=$this->pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $q->execute([$table]); return $this->schemas[$table]=$q->fetchAll(PDO::FETCH_COLUMN);
    }

    private function columns(string $table): array {
        $cols=$this->schema($table);
        if ($table==='streams') {
            $wanted=['id','type','epg_id','added','allow_record','year','channel_id','movie_properties','stream_source','tv_archive_server_id','vframes_server_id','tv_archive_duration','stream_icon','custom_sid','category_id','stream_display_name','series_no','direct_source','direct_proxy','target_container','rtmp_output','order','tmdb_id','adaptive_link'];
            return array_values(array_intersect($cols,$wanted));
        }
        if ($table==='streams_servers') return array_values(array_intersect($cols,['server_stream_id','stream_id','server_id','pid','to_analyze','stream_status','monitor_pid','on_demand','delay_available_at','bitrate','parent_id','stream_info','video_codec','audio_codec','resolution','compatible']));
        if ($table==='mag_devices') return array_values(array_intersect($cols,['mag_id','user_id','token']));
        if ($table==='catalog_mirror_items') return array_values(array_intersect($cols,['source_uuid','kind','external_id','target_table','target_id','relation_id','position']));
        // Runtime viewing metadata never changes a line's cache/admission fields.
        if ($table==='lines') return array_values(array_diff($cols,['last_ip','last_activity','last_activity_array','updated']));
        return $cols;
    }

    private function signature(array $columns,string $salt=''): string {
        if (!$columns) return "SHA2('empty',256)";
        $parts=[]; foreach ($columns as $col) { $id=$this->id($col);$parts[]=$this->pdo->quote($col);$parts[]=$id; }
        return 'SHA2(CONCAT('.$this->pdo->quote($salt).',JSON_OBJECT('.implode(',',$parts).')),256)';
    }

    /** A range has at most WIDTH numeric ids; sparse/deleted ranges are merged with existing hash shards. */
    private function scan(string $table,string $pk): bool {
        $schema=$this->schema($table); $optional=$table==='catalog_mirror_items';
        if (!$schema && !$optional) throw new RuntimeException('CACHE_INCREMENTAL_TABLE_MISSING');
        $path=$this->dir.'index-'.$table.'/'; if (!is_dir($path)&&!@mkdir($path,0700)) throw new RuntimeException('CACHE_INCREMENTAL_INDEX_DIRECTORY');
        $oldBuckets=[]; foreach(glob($path.'*.json')?:[] as $p) { $n=pathinfo($p,PATHINFO_FILENAME);if(ctype_digit($n)&&(int)$n>$this->state['cursor'])$oldBuckets[]=(int)$n; } sort($oldBuckets,SORT_NUMERIC);
        while (true) {
            if ($this->expired()) return false;
            $start=($this->state['cursor']+1)*self::WIDTH;
            $first=null;
            if ($schema) { $q=$this->pdo->query('SELECT '.$this->id($pk).' FROM '.$this->id($table).' WHERE '.$this->id($pk).'>='.$start.' ORDER BY '.$this->id($pk).' LIMIT 1'); $v=$q->fetchColumn();if($v!==false)$first=intdiv((int)$v,self::WIDTH);$q->closeCursor(); }
            while ($oldBuckets && $oldBuckets[0]<=$this->state['cursor']) array_shift($oldBuckets);
            $oldFirst=$oldBuckets[0]??null; if ($first===null&&$oldFirst===null) return true;
            $bucket=$first===null?$oldFirst:($oldFirst===null?$first:min($first,$oldFirst));
            $file=$path.$bucket.'.json'; $old=$this->readJson($file,[]);$current=$schema?$this->range($table,$pk,$bucket):[];
            $ids=array_unique(array_merge(array_keys($old),array_keys($current)));$different=[];
            foreach($ids as $key) {
                $prior=$old[$key]??null;$now=$current[$key]??null;$comparison=$prior;if(is_array($comparison))unset($comparison['out'],$comparison['episodes_out']);
                if($comparison!==$now || ($now!==null&&!$this->outputValid($table,(int)$now['id'],$prior)))$different[$key]=[$prior,$now];
            }
            $this->stats['checked']+=count($current);$this->stats['changed']+=count($different);
            if($different) $this->changed($table,$different);
            // Dependencies/queues are durable before their input baseline moves.
            $this->saveState();
            // A targeted writer or administrator may have edited during output generation.
            if($different && $schema && $this->range($table,$pk,$bucket)!==$current) throw new RuntimeException('CACHE_INCREMENTAL_INPUT_CHANGED_RETRY');
            foreach($current as $key=>&$record){
                if(in_array($table,['lines','streams'],true))$record['out']=$this->outputHash($table,(int)$record['id']);
                elseif($table==='streams_series'&&isset($old[$key]['out'])){$record['out']=$old[$key]['out'];$record['episodes_out']=$old[$key]['episodes_out']??null;}
            }unset($record);
            $this->json($file,$current);$this->state['cursor']=$bucket;$this->saveState();
            usleep(20000);
        }
    }

    private function range(string $table,string $pk,int $bucket): array {
        $cols=$this->columns($table);$schema=$this->schema($table);$refs=array_values(array_intersect($schema,['series_id','stream_id','user_id','target_id','target_table','kind','source_uuid','external_id','type']));
        $mapCols=$table==='streams'?array_values(array_intersect($schema,['id','type','category_id','order','added'])):($table==='streams_series'?array_values(array_intersect($schema,['id','category_id'])):$cols);
        $salt=$table==='lines'?json_encode($this->state['settings']['case_sensitive_line']??null):'';
        $sql='SELECT '.$this->id($pk).' AS row_id,'.$this->signature($cols,$salt).' AS sig,'.$this->signature($mapCols).' AS map_sig';
        foreach($refs as $col)$sql.=','.$this->id($col);
        $sql.=' FROM '.$this->id($table).' WHERE '.$this->id($pk).'>='.($bucket*self::WIDTH).' AND '.$this->id($pk).'<'.(($bucket+1)*self::WIDTH).' ORDER BY '.$this->id($pk);
        if($table==='catalog_mirror_items')$sql.=',`target_table`,`kind`,`source_uuid`,`external_id`';
        $q=$this->pdo->query($sql);$out=[];while($row=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$row['row_id'];$key=$table==='catalog_mirror_items'?$id.':'.hash('sha256',json_encode(array_intersect_key($row,array_flip(['target_table','kind','source_uuid','external_id'])))):(string)$id;
            $record=['id'=>$id,'sig'=>$row['sig'],'map'=>$row['map_sig']];foreach($refs as $col)$record[$col]=$row[$col];$out[$key]=$record;
        }$q->closeCursor();return $out;
    }

    private function changed(string $table,array $changes): void {
        $ids=[];$series=[];$map=[];
        foreach($changes as [$old,$new]) {
            $r=$new??$old;$ids[(int)$r['id']]=true;
            if($table==='streams_episodes')foreach([$old,$new] as $row)if($row){$series[(int)($row['series_id']??0)]=true;$map[(int)($row['stream_id']??0)]=true;}
            if($table==='streams_servers')foreach([$old,$new] as $row)if($row)$map[(int)($row['stream_id']??0)]=true;
            if($table==='mag_devices')foreach([$old,$new] as $row)if($row)$map[(int)($row['user_id']??0)]=true;
            if($table==='streams' && ($old['map']??null)!==($new['map']??null))$this->mark('maps','groups');
            if($table==='streams_series' && (($old['map']??null)!==($new['map']??null)||!empty($this->settings['vod_sort_newest'])))$this->mark('maps','groups');
            if($table==='catalog_mirror_items')foreach([$old,$new] as $row)if($row){if(($row['target_table']??'')==='streams_series')$series[(int)$row['target_id']]=true;elseif(($row['target_table']??'')==='streams')$map[(int)$row['target_id']]=true;}
            if($table==='users_groups'&&$new===null)$this->remove($this->paths['cache'].'permissions_'.(int)$old['id']);
        }
        $ids=$this->positive(array_keys($ids));
        switch($table){
            case 'lines':$this->call('lines',$ids);break;
            case 'mag_devices':$this->call('lines',$this->positive(array_keys($map)));break;
            case 'streams':
                $this->call('streams',$ids);$this->queue('map',$ids);$this->queueSeriesForStreams($ids);break;
            case 'streams_servers':$this->call('streams',$this->positive(array_keys($map)));break;
            case 'streams_series':$this->queue('series',$ids);$this->mark('categories');break;
            case 'streams_episodes':$this->queue('series',$this->positive(array_keys($series)));$this->queue('map',$this->positive(array_keys($map)));$this->queue('rights',$this->positive(array_keys($map)));$this->mark('maps','groups');break;
            case 'catalog_mirror_items':$this->queue('series',$this->positive(array_keys($series)));$this->queueSeriesForStreams($this->positive(array_keys($map)));$this->mark('maps');break;
            case 'streams_types':$this->mark('maps','groups');$this->invalidateIndex('streams');break;
            default:$this->mark('maps','groups');break;
        }
        if($table==='bouquets'){
            // A changed bouquet may revoke rights on any previously cached item.
            // Reconcile its stream entries with the new map, after the map callback.
            $this->state['flags']['stream_rights']=true;
        }
    }

    private function queueSeriesForStreams(array $ids): void {
        if(!$ids)return;$q=$this->pdo->query('SELECT DISTINCT `series_id` FROM `streams_episodes` WHERE `stream_id` IN ('.implode(',',$ids).')');$series=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();$this->queue('series',$this->positive($series));
    }

    private function invalidateIndex(string $table): void {
        // Delete only our input hashes, never user/runtime cache entries.
        foreach(glob($this->dir.'index-'.$table.'/*.json')?:[] as $file)if(!@unlink($file)&&is_file($file))throw new RuntimeException('CACHE_INCREMENTAL_INVALIDATE_FAILED');
    }

    private function queue(string $kind,array $ids): void {
        if(!$ids)return;$dir=$this->dir.'queue-'.$kind.'/';if(!is_dir($dir)&&!@mkdir($dir,0700))throw new RuntimeException('CACHE_INCREMENTAL_QUEUE_DIRECTORY');$groups=[];
        foreach($ids as $id)$groups[intdiv($id,self::WIDTH)][$id]=true;
        foreach($groups as $bucket=>$add){$file=$dir.$bucket.'.json';$old=$this->readJson($file,[]);$this->json($file,$old+$add);}
    }

    private function drain(string $kind,int $batch): bool {
        $files=glob($this->dir.'queue-'.$kind.'/*.json')?:[];natsort($files);$flat=null;$flatDirty=false;$consumed=[];
        try{
            foreach($files as $file){
                if($this->expired())return false;$pending=$this->readJson($file,[]);
                foreach(array_chunk(array_keys($pending),$batch) as $ids){
                    if($this->expired())return false;$ids=$this->positive($ids);
                    if($kind==='series'){foreach($ids as $id){if($this->expired())return false;$this->series($id);unset($pending[$id]);$this->json($file,$pending);}}
                    elseif($kind==='rights'){$this->call('streams',$ids);foreach($ids as $id)unset($pending[$id]);$this->json($file,$pending);}
                    else{
                        if($flat===null)$flat=$this->cacheArray($this->paths['series'].'series_map');
                        $q=$this->pdo->query('SELECT e.stream_id,e.series_id FROM streams_episodes e INNER JOIN streams s ON s.id=e.stream_id AND s.type=5 WHERE e.stream_id IN ('.implode(',',$ids).') ORDER BY e.series_id ASC,e.season_num ASC,e.episode_num ASC,e.stream_id ASC');
                        $updates=[];while($r=$q->fetch(PDO::FETCH_ASSOC))if($r['stream_id']&&$r['series_id'])$updates[(int)$r['stream_id']]=(int)$r['series_id'];$q->closeCursor();
                        foreach($ids as $id){if(isset($updates[$id])){if(($flat[$id]??null)!==$updates[$id]){$flat[$id]=$updates[$id];$flatDirty=true;}}elseif(array_key_exists($id,$flat)){unset($flat[$id]);$flatDirty=true;}}
                        // The input shard is <=WIDTH, hence one batch by default.
                        // Its queue remains durable until the once-per-slice map publication below.
                    }
                    usleep(20000);
                }
                if($kind==='map')$consumed[]=$file;
                elseif(!@unlink($file)&&is_file($file))throw new RuntimeException('CACHE_INCREMENTAL_QUEUE_CONSUME');
            }
            return true;
        }finally{
            if($flatDirty&&is_array($flat))$this->put($this->paths['series'].'series_map',igbinary_serialize($flat));
            foreach($consumed as $file)if(!@unlink($file)&&is_file($file))throw new RuntimeException('CACHE_INCREMENTAL_QUEUE_CONSUME');
        }
    }

    private function series(int $id): void {
        $q=$this->pdo->prepare('SELECT * FROM streams_series WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$row){$this->remove($this->paths['series'].'series_'.$id);$this->remove($this->paths['series'].'episodes_'.$id);$this->mark('categories');return;}
        $q=$this->pdo->prepare('SELECT MAX(s.added) FROM streams_episodes e LEFT JOIN streams s ON s.id=e.stream_id WHERE e.series_id=?');$q->execute([$id]);$latest=$q->fetchColumn();$q->closeCursor();if($latest!==false&&$latest!==null)$row['last_modified']=$latest;
        $q=$this->pdo->prepare('SELECT e.stream_id,e.series_id,e.season_num,e.episode_num FROM streams_episodes e INNER JOIN streams s ON s.id=e.stream_id AND s.type=5 WHERE e.series_id=? ORDER BY e.season_num ASC,e.episode_num ASC,e.stream_id ASC');$q->execute([$id]);$seasons=[];while($r=$q->fetch(PDO::FETCH_ASSOC))if($r['stream_id']&&$r['series_id'])$seasons[$r['season_num']][]=['episode_num'=>$r['episode_num'],'stream_id'=>$r['stream_id']];$q->closeCursor();
        $seasons=CatalogMirrorOrder::grouped($seasons,$this->pdo);
        $this->put($this->paths['series'].'series_'.$id,igbinary_serialize($row));
        if($seasons)$this->put($this->paths['series'].'episodes_'.$id,igbinary_serialize($seasons));else $this->remove($this->paths['series'].'episodes_'.$id);
        $index=$this->dir.'index-streams_series/'.intdiv($id,self::WIDTH).'.json';$records=$this->readJson($index,[]);if(isset($records[$id])){$records[$id]['out']=$this->outputHash('streams_series',$id);$records[$id]['episodes_out']=$this->hashFile($this->paths['series'].'episodes_'.$id);$this->json($index,$records);}
    }

    private function seriesCategories(): void {
        $out=[];$q=$this->pdo->query('SELECT id,category_id FROM streams_series ORDER BY id');while($r=$q->fetch(PDO::FETCH_ASSOC))$out[$r['id']]=json_decode((string)$r['category_id'],true);$q->closeCursor();$this->put($this->paths['series'].'series_categories',igbinary_serialize($out));
    }

    private function call(string $name,mixed ...$args): void {
        if(!isset($this->callbacks[$name]))return;$result=($this->callbacks[$name])(...$args);if($result===false)throw new RuntimeException('CACHE_INCREMENTAL_OUTPUT_FAILED');if(is_array($result))foreach(['written','deleted'] as $key)$this->stats[$key]+=(int)($result[$key]??0);
        if($name==='maps')foreach(['bouquet_map','category_map','channel_order','series_order','bouquet_map_shards'] as $file){$path=$this->paths['cache'].$file;if(is_file($path))$this->state['global_hashes']['cache/'.$file]=$this->hashFile($path);}
        if($name==='groups')foreach(glob($this->paths['cache'].'permissions_*')?:[] as $path)$this->state['global_hashes']['cache/'.basename($path)]=$this->hashFile($path);
    }

    private function cacheArray(string $path): array {
        if(!is_file($path))return[];$raw=@file_get_contents($path);$data=$raw!==false?@igbinary_unserialize($raw):false;if(!is_array($data)){if($path===$this->paths['series'].'series_map'&&!empty($this->state['flags']['map_repair']))return[];throw new RuntimeException('CACHE_INCREMENTAL_CACHE_INVALID');}return$data;
    }

    private function checkGlobalOutputs(): void {
        foreach(['bouquet_map','category_map','channel_order'] as $name){$p=$this->paths['cache'].$name;$expected=$this->state['global_hashes']['cache/'.$name]??null;if($expected!==null&&$expected!==$this->hashFile($p)){$this->mark('maps');if($name==='bouquet_map')$this->mark('stream_rights');}}
        foreach($this->state['global_hashes']??[] as $key=>$expected)if(str_starts_with($key,'cache/permissions_')&&$expected!==$this->hashFile($this->paths['cache'].substr($key,6)))$this->mark('groups');
        $key='series/series_categories';if(isset($this->state['global_hashes'][$key])&&$this->state['global_hashes'][$key]!==$this->hashFile($this->paths['series'].'series_categories'))$this->mark('categories');
        $key='series/series_map';if(isset($this->state['global_hashes'][$key])&&$this->state['global_hashes'][$key]!==$this->hashFile($this->paths['series'].'series_map')){
            $p=$this->paths['series'].'series_map';$raw=@file_get_contents($p);$old=$raw!==false?@igbinary_unserialize($raw):false;if(is_array($old))$this->queue('map',$this->positive(array_keys($old)));
            $this->invalidateIndex('streams_episodes');$this->mark('map_repair');
        }
        $this->saveState();
    }

    private function outputHash(string $table,int $id): ?string {
        $path=match($table){'lines'=>$this->paths['lines'].'line_i_'.$id,'streams'=>$this->paths['streams'].'stream_'.$id,'streams_series'=>$this->paths['series'].'series_'.$id,default=>''};return$path===''?null:$this->hashFile($path);
    }
    private function hashFile(string $path): ?string {$h=@hash_file('sha256',$path);return is_string($h)?$h:null;}
    private function outputValid(string $table,int $id,?array $record): bool {
        if(!in_array($table,['lines','streams','streams_series'],true))return true;
        // Native streamRows deliberately INNER JOINs streams_types. A legacy
        // catalogue row with an unknown/NULL type has no cache output. Preserve
        // that row, and accept absence only after a prior successful writer
        // explicitly recorded it. A newly installed type invalidates the stream
        // index earlier in this cycle and therefore still builds its new output.
        if($table==='streams'&&is_array($record)&&array_key_exists('out',$record)&&$record['out']===null&&$this->outputHash($table,$id)===null){
            if($this->streamTypes===null){$q=$this->pdo->query('SELECT type_id FROM streams_types');$this->streamTypes=array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN));$q->closeCursor();}
            if(!in_array((string)($record['type']??''),$this->streamTypes,true))return true;
        }
        if($record===null||!isset($record['out'])||$record['out']!==$this->outputHash($table,$id))return false;
        if($table==='streams_series')return array_key_exists('episodes_out',$record)&&$record['episodes_out']===$this->hashFile($this->paths['series'].'episodes_'.$id);
        if($table==='lines'){
            $raw=@file_get_contents($this->paths['lines'].'line_i_'.$id);$line=$raw!==false?@igbinary_unserialize($raw):false;if(!is_array($line))return false;
            $key=\XcVm\Domain\User\UserRepository::credentialKey((bool)($this->settings['case_sensitive_line']??false),(string)($line['username']??''),(string)($line['password']??''));
            if((int)@file_get_contents($this->paths['lines'].'line_c_'.$key)!==$id)return false;
            $token=(string)($line['access_token']??'');if($token!==''&&!preg_match('~[/\\\\\x00]~',$token)&&(int)@file_get_contents($this->paths['lines'].'line_t_'.$token)!==$id)return false;
        }
        return true;
    }

    private function put(string $path,string $bytes): void {
        if(@file_get_contents($path)!==$bytes){if(!FileCache::writeAtomic($path,$bytes))throw new RuntimeException('CACHE_INCREMENTAL_CACHE_WRITE_FAILED');$this->stats['written']++;}
        foreach(['series_map','series_categories'] as $name)if($path===$this->paths['series'].$name){$this->state['global_hashes']['series/'.$name]=hash('sha256',$bytes);$this->saveState();}
    }
    private function remove(string $path): void {if(is_file($path)){if(!@unlink($path)&&is_file($path))throw new RuntimeException('CACHE_INCREMENTAL_CACHE_DELETE_FAILED');$this->stats['deleted']++;}}
    private function readJson(string $path,array $default): array {
        if(!file_exists($path))return$default;if(is_link($path))throw new RuntimeException('CACHE_INCREMENTAL_STATE_LINK');$data=json_decode((string)@file_get_contents($path),true);if(!is_array($data))throw new RuntimeException('CACHE_INCREMENTAL_STATE_CORRUPT');return$data;
    }
    private function json(string $path,array $value): void {
        $bytes=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);if(@file_get_contents($path)===$bytes)return;if(!FileCache::writeAtomic($path,$bytes))throw new RuntimeException('CACHE_INCREMENTAL_STATE_WRITE_FAILED');@chmod($path,0600);
    }
    private function saveState(): void {$this->json($this->dir.'state.json',$this->state);}
    private function mark(string ...$flags): void {foreach($flags as $flag)$this->state['flags'][$flag]=true;}
    private function expired(): bool {return microtime(true)>=$this->deadline;}
    private function id(string $id): string {if(!preg_match('/^[a-z_][a-z0-9_]*$/D',$id))throw new RuntimeException('CACHE_INCREMENTAL_IDENTIFIER');return'`'.$id.'`';}
    private function positive(array $ids): array {return array_values(array_unique(array_filter(array_map('intval',$ids),static fn(int $id):bool=>$id>0)));}
}
