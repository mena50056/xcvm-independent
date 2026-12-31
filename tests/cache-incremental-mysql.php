<?php
declare(strict_types=1);

// Exact-path filesystem failure injection only. All ordinary unlinks still use
// PHP's real filesystem operation, independent of root/chmod behaviour in CI.
namespace XcVm\Cli\CronJobs {
    function unlink(string $path,mixed $context=null):bool {
        if(($GLOBALS['cache_fixture_unlink_fault']??null)===$path)return false;
        return $context===null?\unlink($path):\unlink($path,$context);
    }
}
namespace XcVm\Domain\Stream {
    function unlink(string $path,mixed $context=null):bool {
        if(($GLOBALS['cache_fixture_unlink_fault']??null)===$path)return false;
        return $context===null?\unlink($path):\unlink($path,$context);
    }
}
namespace XcVm\Core\Cache {
    function unlink(string $path,mixed $context=null):bool {
        if(($GLOBALS['cache_fixture_unlink_fault']??null)===$path)return false;
        return $context===null?\unlink($path):\unlink($path,$context);
    }
}
namespace {

/** Real helper and native cache writers on an owned, SELECT-only fixture DB. */
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';

function need(bool $value, string $code): void {if (!$value) throw new RuntimeException($code);}
$work = (string)getenv('HORUS_INCREMENTAL_TEST_WORK');
$socket = (string)getenv('HORUS_INCREMENTAL_TEST_SOCKET');
$count = (int)(getenv('HORUS_INCREMENTAL_TEST_ROWS') ?: 5000);
need(is_dir($work) && !is_link($work) && dirname($socket) === $work && basename($socket) === 'mysql.sock'
    && is_file($work.'/mysql.pid') && !is_link($socket)
    && preg_match('/^cache-incremental-[A-Za-z0-9_-]+$/D', basename($work)) === 1, 'PRIVATE_FIXTURE_PATH_REQUIRED');
need($count >= 1000 && $count <= 100000 && extension_loaded('pdo_mysql') && extension_loaded('igbinary'), 'TEST_RUNTIME_REQUIRED');
$dsn = 'mysql:unix_socket=' . $socket . ';dbname=cache_incremental_qa;charset=utf8mb4';
$attributes = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false];
$admin = new PDO($dsn, 'root', '', $attributes);
need($admin->query('SELECT DATABASE()')->fetchColumn()==='cache_incremental_qa'
    &&$admin->query('SELECT @@socket')->fetchColumn()===$socket
    &&(int)$admin->query('SELECT @@skip_networking')->fetchColumn()===1
    &&realpath((string)$admin->query('SELECT @@datadir')->fetchColumn())===realpath($work.'/data'),
    'OWNED_SOCKET_DATABASE_IDENTITY_REQUIRED');
$schema = (string)file_get_contents(dirname(__DIR__) . '/panel/src/bin/install/database.sql');
$tables = ['streams_types','streams','streams_servers','streams_series','streams_episodes','lines',
    'mag_devices','bouquets','users_groups','users_packages','lines_activity','users','output_formats','hmac_keys','rtmp_ips'];
foreach ($tables as $table) {
    need(preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=[^;]+;/s', $schema, $m) === 1,
         'ACTUAL_TABLE_SCHEMA_REQUIRED');
    $admin->exec($m[0]);
}
$admin->exec('ALTER TABLE `lines` ADD COLUMN IF NOT EXISTS custom_data MEDIUMTEXT NULL');
// Native source rows are never mutated by the cache writer. These sentinels use
// the production table names, and the tested connection has SELECT privileges only.
foreach (['activation_codes','horus_migration_code_records','horus_migration_code_bindings',
          'horus_master_activation_contracts','horus_master_activation_states'] as $table) {
    $admin->exec('CREATE TABLE `' . $table . '` (id INT PRIMARY KEY, code VARCHAR(100), expires BIGINT, mac VARCHAR(40), serial VARCHAR(80), max_connections INT) ENGINE=InnoDB');
    $admin->exec("INSERT INTO `{$table}` VALUES(1,'synthetic-code-keep',2100000000,'02:00:00:00:00:01','synthetic-device',2)");
}
$admin->exec('CREATE TABLE catalog_mirror_items (source_uuid CHAR(32) NOT NULL,kind VARCHAR(16) NOT NULL,external_id VARCHAR(100) NOT NULL,target_table VARCHAR(32) NOT NULL,target_id INT NOT NULL,position INT NOT NULL,PRIMARY KEY(source_uuid,kind,external_id),KEY(target_id)) ENGINE=InnoDB');
$admin->exec("INSERT INTO streams_types(type_id,type_name,type_key,type_output,live) VALUES(1,'Live','live','live',1),(2,'Movie','movie','movie',0),(5,'Episode','series','movie',0)");
$seriesCount = max(10, min(1000, intdiv($count, 5)));
$admin->exec("INSERT INTO streams_series(id,title,category_id,last_modified,year) SELECT seq,CONCAT('Series ',seq),'[1]',NULL,2026 FROM seq_1_to_{$seriesCount}");
$admin->exec("INSERT INTO streams(id,type,stream_display_name,stream_source,category_id,added,`order`,series_no,updated,direct_source,direct_proxy) SELECT seq,5,CONCAT('Episode ',seq),'[\"http://fixture.invalid/media\"]','[1]',1000,seq,1+MOD(seq-1,{$seriesCount}),NULL,0,0 FROM seq_1_to_{$count}");
$admin->exec("INSERT INTO streams_episodes(id,series_id,season_num,episode_num,stream_id) SELECT seq,1+MOD(seq-1,{$seriesCount}),1+MOD(FLOOR((seq-1)/{$seriesCount}),3),1+FLOOR((seq-1)/{$seriesCount}),seq FROM seq_1_to_{$count}");
$admin->exec("INSERT INTO streams(id,type,stream_display_name,stream_source,category_id,added,`order`,updated,direct_source,direct_proxy) VALUES(200001,1,'Live fixture','[\"http://fixture.invalid/live\"]','[2]',1000,1,NULL,0,0),(200002,2,'Movie fixture','[\"http://fixture.invalid/movie\"]','[3]',1000,2,NULL,1,1)");
$admin->exec("INSERT INTO streams(id,type,stream_display_name,stream_source,category_id,added,`order`,updated) VALUES(200005,0,'Unsupported zero type','[]','[2]',1000,5,NULL),(200006,NULL,'Unsupported null type','[]','[2]',1000,6,NULL)");
$admin->exec('INSERT INTO streams_servers(stream_id,server_id,on_demand) VALUES(200001,1,1),(200002,1,0)');
$admin->exec("INSERT INTO `lines`(id,username,password,exp_date,bouquet,max_connections,allowed_outputs,allowed_ips,allowed_ua,access_token,updated,admin_notes,custom_data) VALUES(1,'SyntheticUser','fixture-private',2100000000,'[1]',2,'[1,2]','[]','[]','synthetic-token',NULL,'preserve note','{\"test\":true}')");
$admin->exec("INSERT INTO bouquets(id,bouquet_name,bouquet_channels,bouquet_movies,bouquet_radios,bouquet_series,bouquet_order) VALUES(1,'Synthetic bouquet','[200001,999998]','[200002]','[]','[1,2]',1),(2,'Second bouquet','[]','[]','[]','[2]',2)");
$admin->exec("INSERT INTO users_groups(group_id,group_name) VALUES(1,'Synthetic group'),(2,'Other group')");
$admin->exec("INSERT INTO users_packages(id,package_name,`groups`,bouquets,is_line,is_mag,is_e2) VALUES(1,'Synthetic package','[1]','[1]',1,0,0)");
$uuid = str_repeat('a',32);
$admin->exec("INSERT INTO catalog_mirror_items(source_uuid,kind,external_id,target_table,target_id,position) VALUES('{$uuid}','episode','first','streams',1,20),('{$uuid}','episode','second','streams'," . (1+$seriesCount) . ",10)");
$admin->exec("CREATE USER 'cache_reader'@'localhost' IDENTIFIED BY 'synthetic-readonly-only'");
$admin->exec("GRANT SELECT ON cache_incremental_qa.* TO 'cache_reader'@'localhost'");
$reader = new PDO($dsn, 'cache_reader', 'synthetic-readonly-only', $attributes);
$reader->exec('SET SESSION max_statement_time=20');
try {$reader->exec("UPDATE activation_codes SET expires=0 WHERE id=1");need(false,'READER_MUST_NOT_WRITE');}
catch (PDOException) {}

$paths = [];
foreach (['cache','streams','lines','series'] as $name) {
    $paths[$name] = $work . '/' . $name . '/';mkdir($paths[$name],0700);
}
foreach (['CACHE_TMP_PATH'=>'cache','STREAMS_TMP_PATH'=>'streams','LINES_TMP_PATH'=>'lines','SERIES_TMP_PATH'=>'series'] as $constant=>$name)
    define($constant,$paths[$name]);
define('BIN_PATH',$work.'/fixture-bin/');define('CIDR_TMP_PATH',$work.'/fixture-cidr/');

/** A thin adapter over the real SELECT-only PDO, not a data/query simulation. */
$db = new class($reader) {
    public ?PDOStatement $result = null;
    public function __construct(public PDO $dbh) {}
    public function query(string $sql, mixed ...$binds): bool {
        $this->result = $this->dbh->prepare($sql);return $this->result->execute($binds);
    }
    public function get_rows(bool $escape = true, ?string $key = null): array {
        $rows=$this->result?->fetchAll(PDO::FETCH_ASSOC)??[];$this->result?->closeCursor();$this->result=null;
        if($key===null)return $rows;$out=[];foreach($rows as $row)$out[$row[$key]]=$row;return $out;
    }
    public function get_row(): array {return $this->result?->fetch(PDO::FETCH_ASSOC)?:[];}
};
$GLOBALS['db']=$db;
$settings=['enable_cache'=>1,'cache_changes'=>1,'cache_thread_count'=>1,'case_sensitive_line'=>1,
    'channel_number_type'=>'bouquet','vod_sort_newest'=>0];
\XcVm\Core\Config\SettingsManager::set($settings);
\XcVm\Core\Cluster\SettingsAudit::useDir(false);
// Inject only the existing untyped repository seam; constructing the full
// DatabaseHandler would boot configured credentials instead of this private PDO.
(new ReflectionProperty(\XcVm\Domain\Bouquet\BouquetService::class,'db'))->setValue(null,$db);
(new ReflectionProperty(\XcVm\Cli\CronJobs\CacheCronJob::class,'db'))->setValue(null,$db);
$job=new \XcVm\Cli\CronJobs\CacheEngineCronJob();
(new ReflectionProperty($job,'rIncremental'))->setValue($job,true);
$calls=['lines'=>[],'streams'=>[],'groups'=>0,'maps'=>0,'dynamic'=>0];
$reflection=new ReflectionClass($job);
$lineWriter=$reflection->getMethod('generateLines');$streamWriter=$reflection->getMethod('generateStreams');$groupWriter=$reflection->getMethod('generateGroups');
$mapWriter=new ReflectionMethod(\XcVm\Cli\CronJobs\CacheCronJob::class,'catalogMaps');
$callbacks=[
    'lines'=>static function(array $ids)use(&$calls,$lineWriter,$job):void{$calls['lines'][]=$ids;$lineWriter->invoke($job,null,null,$ids);if(is_file(CACHE_TMP_PATH.\XcVm\Infrastructure\Cache\CacheRunState::FAILED))throw new RuntimeException('CACHE_INCREMENTAL_NATIVE_WRITER_FAILED');},
    'streams'=>static function(array $ids)use(&$calls,$streamWriter,$job):void{$calls['streams'][]=$ids;$streamWriter->invoke($job,null,null,$ids);if(is_file(CACHE_TMP_PATH.\XcVm\Infrastructure\Cache\CacheRunState::FAILED))throw new RuntimeException('CACHE_INCREMENTAL_NATIVE_WRITER_FAILED');},
    'groups'=>static function()use(&$calls,$groupWriter,$job):void{$calls['groups']++;$groupWriter->invoke($job);if(is_file(CACHE_TMP_PATH.\XcVm\Infrastructure\Cache\CacheRunState::FAILED))throw new RuntimeException('CACHE_INCREMENTAL_NATIVE_WRITER_FAILED');},
    'maps'=>static function()use(&$calls):void{
        $calls['maps']++;need((new \XcVm\Cli\CronJobs\CacheCronJob())->refreshCatalog(),'REAL_MAP_PUBLICATION_FAILED');
    },
    'dynamic'=>static function()use(&$calls):void{$calls['dynamic']++;},
];

function databaseDigest(PDO $pdo): array {
    $out=[];
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table){
        $cols=$pdo->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
        $pk=array_column(array_filter($cols,static fn($r)=>$r['Key']==='PRI'),'Field');
        $q=$pdo->query('SELECT * FROM `'.$table.'`'.($pk?' ORDER BY '.implode(',',array_map(static fn($x)=>'`'.$x.'`',$pk)):''));
        $hash=hash_init('sha256');$n=0;while($row=$q->fetch(PDO::FETCH_ASSOC)){hash_update($hash,serialize($row)."\n");$n++;}
        $out[$table]=['rows'=>$n,'sha256'=>hash_final($hash)];
    }
    return $out;
}
function cached(string $path): mixed {return igbinary_unserialize((string)file_get_contents($path));}
function entryFiles(array $paths): array {
    $out=[];
    foreach($paths as $name=>$dir){foreach(new DirectoryIterator($dir) as $file){
        if(!$file->isFile()||$file->isLink())continue;$base=$file->getFilename();
        if(!preg_match('/^(?:stream_\d+|line_[ict]_.+|series_\d+|episodes_\d+|series_map|series_categories|bouquet_map(?:_\d+)?|category_map|channel_order|series_order|permissions_\d+)$/D',$base))continue;
        clearstatcache(true,$file->getPathname());$out[$name.'/'.$base]=['sha256'=>hash_file('sha256',$file->getPathname()),'inode'=>fileinode($file->getPathname()),'mtime'=>filemtime($file->getPathname())];
    }}ksort($out);return $out;
}
function hashDirectory(string $directory): array {
    $out=[];foreach(glob($directory.'/*.json')?:[] as $file)$out[basename($file)]=hash_file('sha256',$file);ksort($out);return $out;
}
function drain(PDO $reader,array $paths,array $callbacks,array $settings,int $maxPasses=20,int $batchSize=500): array {
    $reports=[];
    for($i=0;$i<$maxPasses;$i++){
        \XcVm\Infrastructure\Cache\CacheRunState::started(CACHE_TMP_PATH);
        $r=(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$callbacks,$settings))->run(200,$batchSize);$reports[]=$r;
        if(($r['complete']??false)===true){\XcVm\Infrastructure\Cache\CacheRunState::finished(CACHE_TMP_PATH,false);return $reports;}
        need(in_array($r['reason']??'', ['budget','locked'],true),'INCREMENTAL_PASS_FAILED');
    }
    throw new RuntimeException('INCREMENTAL_DRAIN_BUDGET_EXCEEDED');
}

$checks=[];$baseline=databaseDigest($admin);$started=microtime(true);$initialAt=microtime(true);
$initial=drain($reader,$paths,$callbacks,$settings);
$initialSeconds=microtime(true)-$initialAt;
need(databaseDigest($admin)===$baseline,'INITIAL_CACHE_MUTATED_DATABASE');
need(is_file(STREAMS_TMP_PATH.'stream_200001')&&is_file(LINES_TMP_PATH.'line_i_1')&&is_file(SERIES_TMP_PATH.'episodes_1'),'NATIVE_CACHE_ENTRIES_REQUIRED');
$checks[]='initial_actual_cache_writers_and_readonly_database';
$beforeFiles=entryFiles($paths);$callsBefore=$calls;
$noopAt=microtime(true);$noop=drain($reader,$paths,$callbacks,$settings);$noopSeconds=microtime(true)-$noopAt;
$afterFiles=entryFiles($paths);
if($afterFiles!==$beforeFiles){$different=[];foreach(array_unique(array_merge(array_keys($beforeFiles),array_keys($afterFiles))) as $key)if(($beforeFiles[$key]??null)!==($afterFiles[$key]??null))$different[]=$key;fwrite(STDERR,json_encode(['diagnostic'=>'UNCHANGED_REWRITE','changed_file_count'=>count($different),'changed_file_sample'=>array_slice($different,0,6),'initial_reports'=>$initial,'noop_reports'=>$noop,'line_callbacks_after'=>count($calls['lines'])-count($callsBefore['lines']),'stream_callbacks_after'=>count($calls['streams'])-count($callsBefore['streams'])],JSON_THROW_ON_ERROR)."\n");}
need($afterFiles===$beforeFiles,'UNCHANGED_SECOND_RUN_REWROTE_CACHE');
need($calls['lines']===$callsBefore['lines']&&$calls['streams']===$callsBefore['streams'],'UNCHANGED_RUN_INVOKED_ENTITY_WRITERS');
need(databaseDigest($admin)===$baseline,'NOOP_MUTATED_DATABASE');
$checks[]='unchanged_second_run_zero_entry_rewrites';
need(!is_file(STREAMS_TMP_PATH.'stream_200005')&&!is_file(STREAMS_TMP_PATH.'stream_200006')
    &&(int)$admin->query('SELECT COUNT(*) FROM streams WHERE id IN(200005,200006)')->fetchColumn()===2,
    'UNSUPPORTED_STREAM_TYPES_WERE_PUBLISHED_OR_SOURCE_ROWS_REMOVED');
$checks[]='unsupported_zero_and_null_types_remain_unpublished_without_repeated_changes';
if(getenv('HORUS_INCREMENTAL_BENCHMARK_ONLY')==='1'){
    echo json_encode(['accepted'=>true,'benchmark_only'=>true,'fixture_rows'=>$count,'checks'=>$checks,
        'initial_passes'=>count($initial),'unchanged_passes'=>count($noop),'initial_seconds'=>round($initialSeconds,4),
        'unchanged_seconds'=>round($noopSeconds,4),'initial_reports'=>$initial,'unchanged_reports'=>$noop,
        'read_only_reader_verified'=>true,'production_contacted'=>false,'php_peak_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

$admin->exec("SET SESSION sql_mode=CONCAT(@@sql_mode,',NO_AUTO_VALUE_ON_ZERO')");
$admin->exec("INSERT INTO streams_types(type_id,type_name,type_key,type_output,live) VALUES(0,'Now supported zero','movie','movie',0)");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(is_array(cached(STREAMS_TMP_PATH.'stream_200005'))&&!file_exists(STREAMS_TMP_PATH.'stream_200006'),
    'NEW_SUPPORTED_TYPE_DID_NOT_PUBLISH_ONLY_MATCHING_STREAM');
need(databaseDigest($admin)===$expectedDatabase,'TYPE_ADDITION_CACHE_MUTATED_SOURCE');
$admin->exec('DELETE FROM streams_types WHERE type_id=0');$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(!file_exists(STREAMS_TMP_PATH.'stream_200005')&&!file_exists(STREAMS_TMP_PATH.'stream_200006')
    &&(int)$admin->query('SELECT COUNT(*) FROM streams WHERE id IN(200005,200006)')->fetchColumn()===2,
    'REMOVED_TYPE_LEFT_CACHE_OR_REMOVED_SOURCE_ROWS');
need(databaseDigest($admin)===$expectedDatabase,'TYPE_REMOVAL_CACHE_MUTATED_SOURCE');
$checks[]='stream_type_definition_addition_and_removal_updates_only_eligible_cache';

$stable=entryFiles($paths);
$admin->exec("UPDATE streams SET stream_display_name='Changed live title',updated=NULL WHERE id=200001");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(cached(STREAMS_TMP_PATH.'stream_200001')['info']['stream_display_name']==='Changed live title','NULL_TIMESTAMP_STREAM_EDIT_MISSED');
need(entryFiles($paths)['streams/stream_200002']===$stable['streams/stream_200002'],'UNCHANGED_MOVIE_REWRITTEN_FOR_LIVE_EDIT');
need(databaseDigest($admin)===$expectedDatabase,'STREAM_CACHE_EDIT_MUTATED_DATABASE');
$checks[]='nullable_timestamp_stream_edit_is_targeted';

$admin->exec("UPDATE streams SET stream_source='[\"http://fixture.invalid/changed-file\"]',updated=NULL WHERE id=200002");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(cached(STREAMS_TMP_PATH.'stream_200002')['info']['stream_source']==='["http://fixture.invalid/changed-file"]','DIRECT_PROXY_SOURCE_EDIT_MISSED');
need(databaseDigest($admin)===$expectedDatabase,'SOURCE_EDIT_CACHE_MUTATED_DATABASE');$checks[]='direct_proxy_source_edit_with_null_timestamp';

$oldLine=cached(LINES_TMP_PATH.'line_i_1');
$oldKey=\XcVm\Domain\User\UserRepository::credentialKey(true,$oldLine['username'],$oldLine['password']);
$admin->exec("UPDATE `lines` SET username='SyntheticRenamed',access_token='synthetic-new-token',updated=NULL WHERE id=1");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
$newLine=cached(LINES_TMP_PATH.'line_i_1');$newKey=\XcVm\Domain\User\UserRepository::credentialKey(true,$newLine['username'],$newLine['password']);
need($newLine['username']==='SyntheticRenamed'&&$newLine['exp_date']===$oldLine['exp_date']&&$newLine['max_connections']===$oldLine['max_connections'],'LINE_CACHE_EDIT_OR_TERM_CHANGED');
need(!file_exists(LINES_TMP_PATH.'line_c_'.$oldKey)&&!file_exists(LINES_TMP_PATH.'line_t_synthetic-token')
    &&is_file(LINES_TMP_PATH.'line_c_'.$newKey)&&is_file(LINES_TMP_PATH.'line_t_synthetic-new-token'),'LINE_OLD_LOOKUPS_NOT_REVOKED');
need(databaseDigest($admin)===$expectedDatabase,'LINE_CACHE_EDIT_MUTATED_DATABASE');
$checks[]='nullable_timestamp_credentials_change_revokes_only_old_lookups';

$admin->exec("INSERT INTO `lines`(id,username,password,exp_date,bouquet,max_connections,allowed_outputs,updated) VALUES(2,'SyntheticNew','fixture-two',2100000000,'[1]',2,'[1,2]',NULL)");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);need(is_file(LINES_TMP_PATH.'line_i_2'),'NEW_LINE_CACHE_MISSING');
need(databaseDigest($admin)===$expectedDatabase,'LINE_ADDITION_CACHE_MUTATED_DATABASE');
$admin->exec('DELETE FROM `lines` WHERE id=2');$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(!is_file(LINES_TMP_PATH.'line_i_2')&&is_file(LINES_TMP_PATH.'line_c_'.$newKey),'LINE_DELETION_TOUCHED_OTHER_ACCOUNT');
need(databaseDigest($admin)===$expectedDatabase,'LINE_DELETION_CACHE_MUTATED_DATABASE');$checks[]='line_addition_and_deletion_are_local';

$admin->exec("INSERT INTO streams(id,type,stream_display_name,stream_source,category_id,added,`order`,updated) VALUES(200003,1,'New fixture','[\"http://fixture.invalid/new\"]','[2]',1001,3,NULL)");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);need(is_file(STREAMS_TMP_PATH.'stream_200003'),'NEW_STREAM_CACHE_MISSING');
need(databaseDigest($admin)===$expectedDatabase,'STREAM_ADDITION_CACHE_MUTATED_DATABASE');
$admin->exec('DELETE FROM streams WHERE id=200003');$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(!is_file(STREAMS_TMP_PATH.'stream_200003')&&is_file(STREAMS_TMP_PATH.'stream_200001'),'STREAM_DELETION_TOUCHED_OTHER_STREAM');
need(databaseDigest($admin)===$expectedDatabase,'STREAM_DELETION_CACHE_MUTATED_DATABASE');$checks[]='stream_addition_and_deletion_are_local';

$beforeEpisodes1=cached(SERIES_TMP_PATH.'episodes_1');$beforeEpisodes2=cached(SERIES_TMP_PATH.'episodes_2');
$admin->exec('UPDATE streams_episodes SET series_id=2,season_num=9,episode_num=17 WHERE id=1');
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
$afterEpisodes1=cached(SERIES_TMP_PATH.'episodes_1');$afterEpisodes2=cached(SERIES_TMP_PATH.'episodes_2');
$idsIn=static function(array $seasons):array{$ids=[];foreach($seasons as $rows)foreach($rows as $row)$ids[]=(int)$row['stream_id'];return $ids;};
need(!in_array(1,$idsIn($afterEpisodes1),true)&&in_array(1,$idsIn($afterEpisodes2),true),'EPISODE_REASSIGNMENT_OLD_OR_NEW_SERIES_STALE');
need($beforeEpisodes1!==$afterEpisodes1&&$beforeEpisodes2!==$afterEpisodes2,'RELATION_EDIT_MISSED_WITHOUT_TIMESTAMP');
need(databaseDigest($admin)===$expectedDatabase,'EPISODE_REASSIGNMENT_CACHE_MUTATED_DATABASE');$checks[]='episode_reassignment_and_renumber_without_timestamps';

$admin->exec("UPDATE streams_series SET title='New series title',category_id='[7]',last_modified=NULL WHERE id=2");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(cached(SERIES_TMP_PATH.'series_2')['title']==='New series title','NULL_TIMESTAMP_SERIES_EDIT_MISSED');
need(databaseDigest($admin)===$expectedDatabase,'SERIES_METADATA_CACHE_MUTATED_DATABASE');$checks[]='series_metadata_change_with_null_last_modified';

$admin->exec('INSERT INTO streams_episodes(series_id,season_num,episode_num,stream_id) VALUES(2,9,17,1),(3,1,1,1)');
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
$duplicates=array_values(array_filter($idsIn(cached(SERIES_TMP_PATH.'episodes_2')),static fn($id)=>$id===1));
need(count($duplicates)===2,'DUPLICATE_EPISODE_RELATION_WAS_DROPPED');
need(in_array(1,$idsIn(cached(SERIES_TMP_PATH.'episodes_3')),true),'MULTISERIES_EPISODE_REFERENCE_DROPPED');
need(databaseDigest($admin)===$expectedDatabase,'DUPLICATE_RELATION_CACHE_MUTATED_DATABASE');$checks[]='duplicate_and_multiple_series_references_preserved';

$admin->exec('UPDATE streams SET type=2,updated=NULL WHERE id=1');$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(!in_array(1,$idsIn(cached(SERIES_TMP_PATH.'episodes_2')),true)&&!in_array(1,$idsIn(cached(SERIES_TMP_PATH.'episodes_3')),true),'NON_EPISODE_STREAM_REMAINED_IN_EPISODE_CACHE');
need(databaseDigest($admin)===$expectedDatabase,'STREAM_TYPE_CACHE_MUTATED_DATABASE');$checks[]='stream_type_change_removes_episode_membership_only';

$ownedOther=3+$seriesCount;
$admin->exec('UPDATE streams_episodes SET season_num=1,episode_num=2 WHERE stream_id='.$ownedOther);
$admin->exec("INSERT INTO catalog_mirror_items(source_uuid,kind,external_id,target_table,target_id,position) VALUES('{$uuid}','episode','order-third','streams',3,20),('{$uuid}','episode','order-fourth','streams',{$ownedOther},10)");
drain($reader,$paths,$callbacks,$settings);
$beforeOrdered=$idsIn(cached(SERIES_TMP_PATH.'episodes_3'));
$admin->exec("UPDATE catalog_mirror_items SET position=CASE WHEN target_id=3 THEN 5 ELSE 30 END WHERE target_id IN(3,{$ownedOther})");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);$afterOrdered=$idsIn(cached(SERIES_TMP_PATH.'episodes_3'));
need(array_search($ownedOther,$beforeOrdered,true)<array_search(3,$beforeOrdered,true)
    &&array_search(3,$afterOrdered,true)<array_search($ownedOther,$afterOrdered,true),'SOURCE_ORDER_CHANGE_WITHOUT_EPISODE_EDIT_MISSED');
need(databaseDigest($admin)===$expectedDatabase,'SOURCE_ORDER_CACHE_MUTATED_DATABASE');$checks[]='mirror_position_change_without_episode_update';

$admin->exec("UPDATE bouquets SET bouquet_channels='[200001,200002,999998]',bouquet_order=5 WHERE id=2");
$admin->exec("UPDATE users_packages SET `groups`='[1,2]',is_mag=1 WHERE id=1");
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
$movie=cached(STREAMS_TMP_PATH.'stream_200002');
need(in_array(2,array_map('intval',$movie['bouquets']),true),'BOUQUET_MEMBERSHIP_CACHE_STALE');
need(!empty(cached(CACHE_TMP_PATH.'permissions_2')['create_mag']),'PACKAGE_PERMISSION_CACHE_STALE');
need(in_array(999998,array_map('intval',array_keys(cached(CACHE_TMP_PATH.'bouquet_map'))),true),'DANGLING_BOUQUET_REFERENCE_PRUNED');
need(databaseDigest($admin)===$expectedDatabase,'BOUQUET_OR_PACKAGE_CACHE_MUTATED_DATABASE');$checks[]='bouquet_membership_order_package_permissions_and_dangling_refs';

// Missing or corrupt content cache must be repaired without a DB timestamp edit.
$unaffected=entryFiles($paths)['streams/stream_200001'];unlink(STREAMS_TMP_PATH.'stream_200002');
file_put_contents(SERIES_TMP_PATH.'series_2','corrupt-cache-fixture');
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(is_array(cached(STREAMS_TMP_PATH.'stream_200002'))&&cached(SERIES_TMP_PATH.'series_2')['title']==='New series title','MISSING_OR_CORRUPT_CACHE_NOT_REPAIRED');
need(entryFiles($paths)['streams/stream_200001']===$unaffected,'CACHE_REPAIR_REWROTE_UNRELATED_ENTRY');
need(databaseDigest($admin)===$expectedDatabase,'CACHE_REPAIR_MUTATED_DATABASE');$checks[]='missing_and_corrupt_cache_repair_is_targeted';

$admin->exec('DELETE FROM streams_episodes WHERE series_id=4');$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(!is_file(SERIES_TMP_PATH.'episodes_4')&&is_file(SERIES_TMP_PATH.'series_4'),'EMPTY_SERIES_EPISODES_NOT_REMOVED');
need(databaseDigest($admin)===$expectedDatabase,'EMPTY_SERIES_CACHE_MUTATED_DATABASE');
$admin->exec('DELETE FROM streams_series WHERE id=4');$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(!is_file(SERIES_TMP_PATH.'series_4')&&!is_file(SERIES_TMP_PATH.'episodes_4'),'DELETED_SERIES_CACHE_REMAINS');
need(databaseDigest($admin)===$expectedDatabase,'DELETED_SERIES_CACHE_MUTATED_DATABASE');$checks[]='empty_then_deleted_series_cache_cleanup';

// The real reader deliberately fails one metadata read. Cached media and the
// affected input hashes must stay intact, then the normal reader resumes it.
final class FailingCacheRead extends PDO {
    public bool $fail=true;
    public function query(string $query,?int $fetchMode=null,mixed ...$args):PDOStatement|false{
        if($this->fail&&str_contains($query,' FROM `streams`')){$this->fail=false;throw new PDOException('SYNTHETIC_CACHE_READ_FAILURE');}
        return $fetchMode===null?parent::query($query):parent::query($query,$fetchMode,...$args);
    }
}
$admin->exec("UPDATE streams SET stream_display_name='Recovery title',updated=NULL WHERE id=200002");
$expectedDatabase=databaseDigest($admin);$beforeFault=entryFiles($paths);$beforeIndex=hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams');$failed=false;
$fault=new FailingCacheRead($dsn,'cache_reader','synthetic-readonly-only',$attributes);
try{(new \XcVm\Core\Cache\IncrementalCatalogCache($fault,$paths,$callbacks,$settings))->run(200,500);}
catch(PDOException $e){$failed=$e->getMessage()==='SYNTHETIC_CACHE_READ_FAILURE';}
need($failed,'SYNTHETIC_READ_FAILURE_NOT_OBSERVED');
need(entryFiles($paths)===$beforeFault&&hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams')===$beforeIndex,'FAILED_READ_CONSUMED_HASH_OR_CACHE');
need(databaseDigest($admin)===$expectedDatabase,'FAILED_READ_MUTATED_DATABASE');
drain($reader,$paths,$callbacks,$settings);need(cached(STREAMS_TMP_PATH.'stream_200002')['info']['stream_display_name']==='Recovery title','FAILED_READ_NOT_RECOVERED');
$checks[]='failed_database_read_preserves_cache_and_input_hash_then_recovers';

$admin->exec("UPDATE streams SET stream_display_name='Output retry title',updated=NULL WHERE id=200002");
$expectedDatabase=databaseDigest($admin);$beforeFault=entryFiles($paths);$beforeIndex=hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams');$failed=false;$faultCallbacks=$callbacks;
$faultCallbacks['streams']=static function(array $ids):bool{return false;};
try{(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$faultCallbacks,$settings))->run(200,500);}
catch(RuntimeException $e){$failed=$e->getMessage()==='CACHE_INCREMENTAL_OUTPUT_FAILED';}
need($failed,'SYNTHETIC_OUTPUT_FAILURE_NOT_OBSERVED');
need(entryFiles($paths)===$beforeFault&&hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams')===$beforeIndex,'FAILED_OUTPUT_CONSUMED_HASH_OR_CACHE');
need(databaseDigest($admin)===$expectedDatabase,'FAILED_OUTPUT_MUTATED_DATABASE');
drain($reader,$paths,$callbacks,$settings);need(cached(STREAMS_TMP_PATH.'stream_200002')['info']['stream_display_name']==='Output retry title','FAILED_OUTPUT_NOT_RECOVERED');
$checks[]='failed_output_preserves_cache_and_input_hash_then_recovers';

$admin->exec("UPDATE streams SET stream_display_name='Native output retry',updated=NULL WHERE id=200002");
$expectedDatabase=databaseDigest($admin);$blocked=STREAMS_TMP_PATH.'stream_200002';$saved=$work.'/saved-native-stream-cache';rename($blocked,$saved);mkdir($blocked,0700);$beforeIndex=hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams');$failed=false;
ob_start();
try{(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$callbacks,$settings))->run(200,500);}
catch(RuntimeException $e){$failed=$e->getMessage()==='CACHE_INCREMENTAL_NATIVE_WRITER_FAILED';}
finally{ob_end_clean();rmdir($blocked);rename($saved,$blocked);}
need($failed&&hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams')===$beforeIndex,'NATIVE_WRITE_FAILURE_CONSUMED_INPUT_HASH');
need(databaseDigest($admin)===$expectedDatabase,'NATIVE_WRITE_FAILURE_MUTATED_DATABASE');
drain($reader,$paths,$callbacks,$settings);need(cached(STREAMS_TMP_PATH.'stream_200002')['info']['stream_display_name']==='Native output retry','NATIVE_WRITE_FAILURE_NOT_RECOVERED');
$checks[]='native_atomic_writer_failure_retries_without_advancing_input';

$admin->exec("UPDATE streams SET stream_display_name='Budget title',updated=NULL WHERE id=200001");
$expectedDatabase=databaseDigest($admin);$slowCallbacks=$callbacks;$slowCallbacks['streams']=static function(array $ids)use($callbacks):void{($callbacks['streams'])($ids);usleep(1100000);};
$slice=(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$slowCallbacks,$settings))->run(1,1);
need(($slice['complete']??true)===false&&($slice['reason']??'')==='budget','BUDGET_SLICE_DID_NOT_YIELD');
need(databaseDigest($admin)===$expectedDatabase,'BUDGET_SLICE_MUTATED_DATABASE');
drain($reader,$paths,$callbacks,$settings);need(cached(STREAMS_TMP_PATH.'stream_200001')['info']['stream_display_name']==='Budget title','BUDGET_RESUME_LOST_CHANGE');
$checks[]='time_budget_yield_and_durable_resume';

$admin->exec("UPDATE streams SET stream_display_name='Before concurrent title',updated=NULL WHERE id=200001");
$concurrentCallbacks=$callbacks;$changedDuringOutput=false;
$concurrentCallbacks['streams']=static function(array $ids)use($callbacks,$admin,&$changedDuringOutput):void{
    ($callbacks['streams'])($ids);
    if(!$changedDuringOutput&&in_array(200001,$ids,true)){
        $changedDuringOutput=true;$admin->exec("UPDATE streams SET stream_display_name='Concurrent fresh title',updated=NULL WHERE id=200001");
        ($callbacks['streams'])([200001]);
    }
};
$failed=false;
try{(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$concurrentCallbacks,$settings))->run(200,500);}
catch(RuntimeException $e){$failed=$e->getMessage()==='CACHE_INCREMENTAL_INPUT_CHANGED_RETRY';}
need($changedDuringOutput&&$failed,'CONCURRENT_INPUT_CHANGE_NOT_RETRIED');
need(cached(STREAMS_TMP_PATH.'stream_200001')['info']['stream_display_name']==='Concurrent fresh title','NEW_TARGETED_CACHE_WAS_OVERWRITTEN');
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);need(databaseDigest($admin)===$expectedDatabase,'CONCURRENT_RECOVERY_MUTATED_DATABASE');
$checks[]='concurrent_targeted_update_wins_and_incremental_retries';

$beforeLocked=entryFiles($paths);$lock=fopen(CACHE_TMP_PATH.'cache_engine.lock','c');need(is_resource($lock)&&flock($lock,LOCK_EX|LOCK_NB),'FIXTURE_LOCK_FAILED');
try{$locked=(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$callbacks,$settings))->run(1,1);}
finally{flock($lock,LOCK_UN);fclose($lock);}
need(($locked['complete']??true)===false&&($locked['reason']??'')==='locked'&&entryFiles($paths)===$beforeLocked,'CONCURRENT_RECONCILER_DID_NOT_STAND_DOWN');
$checks[]='shared_lock_prevents_concurrent_reconciliation';

$lineBefore=cached(LINES_TMP_PATH.'line_i_1');$oldOwnedKey=\XcVm\Domain\User\UserRepository::credentialKey(true,$lineBefore['username'],$lineBefore['password']);$oldLookup=LINES_TMP_PATH.'line_c_'.$oldOwnedKey;
need(is_file($oldLookup)&&(int)file_get_contents($oldLookup)===1,'OWNED_LOOKUP_FIXTURE_REQUIRED');
$admin->exec("UPDATE `lines` SET username='SyntheticFinal',updated=NULL WHERE id=1");$expectedDatabase=databaseDigest($admin);$beforeIndex=hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-lines');$failed=false;
$GLOBALS['cache_fixture_unlink_fault']=$oldLookup;
\XcVm\Infrastructure\Cache\CacheRunState::started(CACHE_TMP_PATH);
try{(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$callbacks,$settings))->run(200,500);}
catch(RuntimeException $e){$failed=in_array($e->getMessage(),['CACHE_INCREMENTAL_NATIVE_WRITER_FAILED','CACHE_INCREMENTAL_CACHE_DELETE_FAILED'],true);}
finally{unset($GLOBALS['cache_fixture_unlink_fault']);}
need($failed&&is_file($oldLookup)&&hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-lines')===$beforeIndex,'OWNED_LOOKUP_DELETE_FAILURE_WAS_ACKNOWLEDGED');
need(databaseDigest($admin)===$expectedDatabase,'OWNED_LOOKUP_FAILURE_MUTATED_DATABASE');
drain($reader,$paths,$callbacks,$settings);$finalLine=cached(LINES_TMP_PATH.'line_i_1');$finalKey=\XcVm\Domain\User\UserRepository::credentialKey(true,$finalLine['username'],$finalLine['password']);
need(!file_exists($oldLookup)&&is_file(LINES_TMP_PATH.'line_c_'.$finalKey)&&$finalLine['username']==='SyntheticFinal','OWNED_LOOKUP_DELETE_RETRY_LOST_OLD_KEY');
$checks[]='owned_credential_lookup_delete_failure_preserves_retry_evidence';

$admin->exec("INSERT INTO streams(id,type,stream_display_name,stream_source,category_id,added,`order`,updated) VALUES(200004,1,'Delete failure fixture','[\"http://fixture.invalid/delete\"]','[2]',1001,4,NULL)");drain($reader,$paths,$callbacks,$settings);
$ownedStream=STREAMS_TMP_PATH.'stream_200004';need(is_file($ownedStream),'OWNED_STREAM_FIXTURE_REQUIRED');
$admin->exec('DELETE FROM streams WHERE id=200004');$expectedDatabase=databaseDigest($admin);$beforeIndex=hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams');$failed=false;$GLOBALS['cache_fixture_unlink_fault']=$ownedStream;
\XcVm\Infrastructure\Cache\CacheRunState::started(CACHE_TMP_PATH);
try{(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$callbacks,$settings))->run(200,500);}
catch(RuntimeException $e){$failed=in_array($e->getMessage(),['CACHE_INCREMENTAL_NATIVE_WRITER_FAILED','CACHE_INCREMENTAL_CACHE_DELETE_FAILED'],true);}
finally{unset($GLOBALS['cache_fixture_unlink_fault']);}
need($failed&&is_file($ownedStream)&&hashDirectory(CACHE_TMP_PATH.'incremental-v1/index-streams')===$beforeIndex,'OWNED_STREAM_DELETE_FAILURE_WAS_ACKNOWLEDGED');
need(databaseDigest($admin)===$expectedDatabase,'OWNED_STREAM_FAILURE_MUTATED_DATABASE');
drain($reader,$paths,$callbacks,$settings);need(!file_exists($ownedStream),'OWNED_STREAM_DELETE_NOT_RETRIED');
$checks[]='owned_stream_cache_delete_failure_is_retried';

$expectedFlatMap=cached(SERIES_TMP_PATH.'series_map');$expectedCategories=cached(SERIES_TMP_PATH.'series_categories');$unaffected=entryFiles($paths)['streams/stream_200001'];
unlink(SERIES_TMP_PATH.'series_map');file_put_contents(SERIES_TMP_PATH.'series_categories','corrupt-global-fixture');unlink(CACHE_TMP_PATH.'bouquet_map');unlink(CACHE_TMP_PATH.'permissions_1');
$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(cached(SERIES_TMP_PATH.'series_map')==$expectedFlatMap&&cached(SERIES_TMP_PATH.'series_categories')===$expectedCategories,'GLOBAL_SERIES_CACHE_NOT_REPAIRED');
need(is_array(cached(CACHE_TMP_PATH.'bouquet_map'))&&is_array(cached(CACHE_TMP_PATH.'permissions_1')),'GLOBAL_RIGHTS_CACHE_NOT_REPAIRED');
need(entryFiles($paths)['streams/stream_200001']===$unaffected,'GLOBAL_CACHE_REPAIR_REWROTE_UNCHANGED_STREAM');
need(databaseDigest($admin)===$expectedDatabase,'GLOBAL_CACHE_REPAIR_MUTATED_DATABASE');$checks[]='missing_global_map_permissions_and_corrupt_categories_repair';

$corruptIndex=CACHE_TMP_PATH.'incremental-v1/index-streams/400.json';need(is_file($corruptIndex),'STATE_CORRUPTION_FIXTURE_REQUIRED');$savedIndex=file_get_contents($corruptIndex);file_put_contents($corruptIndex,'corrupt-state-fixture');$beforeFault=entryFiles($paths);$failed=false;
try{(new \XcVm\Core\Cache\IncrementalCatalogCache($reader,$paths,$callbacks,$settings))->run(200,500);}
catch(RuntimeException $e){$failed=$e->getMessage()==='CACHE_INCREMENTAL_STATE_CORRUPT';}
finally{file_put_contents($corruptIndex,$savedIndex);}
need($failed&&entryFiles($paths)===$beforeFault,'CORRUPT_INTERNAL_STATE_DID_NOT_FAIL_CLOSED');
drain($reader,$paths,$callbacks,$settings);need(databaseDigest($admin)===$expectedDatabase,'STATE_RECOVERY_MUTATED_DATABASE');$checks[]='corrupt_internal_state_fails_closed_and_restored_evidence_resumes';

$previousLine=cached(LINES_TMP_PATH.'line_i_1');$sensitiveKey=\XcVm\Domain\User\UserRepository::credentialKey(true,$previousLine['username'],$previousLine['password']);$insensitiveKey=\XcVm\Domain\User\UserRepository::credentialKey(false,$previousLine['username'],$previousLine['password']);need($sensitiveKey!==$insensitiveKey,'CASE_POLICY_FIXTURE_REQUIRED');
$settings['case_sensitive_line']=0;\XcVm\Core\Config\SettingsManager::set($settings);$expectedDatabase=databaseDigest($admin);drain($reader,$paths,$callbacks,$settings);
need(!file_exists(LINES_TMP_PATH.'line_c_'.$sensitiveKey)&&is_file(LINES_TMP_PATH.'line_c_'.$insensitiveKey),'CASE_POLICY_CHANGE_LEFT_OLD_CREDENTIAL_LOOKUP');
need(databaseDigest($admin)===$expectedDatabase,'CASE_POLICY_CACHE_MUTATED_DATABASE');$checks[]='case_policy_change_revokes_owned_previous_lookup';

$beforeRecoveryReset=entryFiles($paths);$expectedDatabase=databaseDigest($admin);
\XcVm\Core\Cache\IncrementalCatalogCache::resetAfterFullRebuild(CACHE_TMP_PATH);
need(!is_dir(CACHE_TMP_PATH.'incremental-v1')&&count(glob(CACHE_TMP_PATH.'incremental-v1.pre-force-*')?:[])===1
    &&entryFiles($paths)===$beforeRecoveryReset,'EXPLICIT_RECOVERY_RESET_TOUCHED_RUNTIME_CACHE');
need(databaseDigest($admin)===$expectedDatabase,'EXPLICIT_RECOVERY_RESET_MUTATED_DATABASE');$checks[]='explicit_recovery_reset_quarantines_only_private_hash_state';

echo json_encode(['accepted'=>true,'fixture_rows'=>$count,'checks'=>$checks,'initial_passes'=>count($initial),
    'unchanged_passes'=>count($noop),'initial_seconds'=>round($initialSeconds,4),'unchanged_seconds'=>round($noopSeconds,4),
    'test_seconds'=>round(microtime(true)-$started,4),
    'read_only_reader_verified'=>true,'production_contacted'=>false,'php_peak_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";
}
