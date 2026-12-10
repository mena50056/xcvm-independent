<?php
declare(strict_types=1);

/** Real SQL/DML and worker checks, permitted only on the disposable QA socket. */
$socket=(string)getenv('HORUS_CATALOG_TEST_SOCKET');$database=(string)getenv('HORUS_CATALOG_TEST_DATABASE');$directory=realpath(dirname($socket));
if($database!=='catalog_mirror_incremental_qa'||!$directory||dirname($directory)!==realpath(sys_get_temp_dir())||!preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D',basename($directory))||basename($socket)!=='mysql.sock'||is_link($socket)||!file_exists($socket))throw new RuntimeException('DISPOSABLE_INCREMENTAL_DATABASE_REQUIRED');
require dirname(__DIR__).'/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\{Importer,Store,Client,Normalizer,Engine,TmdbArtwork};
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");$checks=0;
function incrementalCheck(bool $value,string $label): void {global $checks;if(!$value)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function incrementalRow(PDO $pdo,string $table,int $id): array {$q=$pdo->prepare('SELECT * FROM `'.$table.'` WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:[];}
function incrementalAddition(array $profile=[],bool $force=false,string $revision='fixture:1'): array {return ['profile'=>$profile,'apply_existing'=>$force,'revision'=>$revision];}
function incrementalAudit(PDO $pdo,?array $tables=null): int {$sql='SELECT COUNT(*) FROM incremental_dml';if($tables)$sql.=' WHERE table_name IN ('.implode(',',array_map([$pdo,'quote'],$tables)).')';return (int)$pdo->query($sql)->fetchColumn();}
function incrementalResetAudit(PDO $pdo): void {$pdo->exec('DELETE FROM incremental_dml');}
function incrementalClear(Importer $writer): void {while($rows=$writer->pendingChanges(200))$writer->ackChanges($rows);}

$uuid=str_repeat('a',32);$job=str_repeat('1',32);$client=new Client(['url'=>'https://fixture.example','username'=>'INCREMENTAL_USER','password'=>'PRIVATE_INCREMENTAL_PASSWORD']);$writer=new Importer($pdo,$uuid,$job);
$auditTables=['streams','streams_categories','streams_series','streams_episodes','bouquets','streams_options','streams_servers','catalog_mirror_items','catalog_mirror_local_state'];
$pdo->exec('CREATE TABLE incremental_dml(id BIGINT AUTO_INCREMENT PRIMARY KEY,table_name VARCHAR(64) NOT NULL,operation_name CHAR(1) NOT NULL) ENGINE=InnoDB');
foreach($auditTables as $index=>$table)foreach(['INSERT'=>'I','UPDATE'=>'U','DELETE'=>'D'] as $operation=>$code)$pdo->exec('CREATE TRIGGER incremental_'.$index.'_'.$code.' AFTER '.$operation.' ON `'.$table.'` FOR EACH ROW INSERT INTO incremental_dml(table_name,operation_name) VALUES('.$pdo->quote($table).','.$pdo->quote($code).')');
$catLive=Normalizer::category('live',['category_id'=>'1','category_name'=>'Live'],1);$catMovie=Normalizer::category('movie',['category_id'=>'1','category_name'=>'Movies'],1);$catSeries=Normalizer::category('series',['category_id'=>'1','category_name'=>'Series'],1);
foreach([$catLive,$catMovie,$catSeries] as $category)$writer->upsert($category,$client);
$live=Normalizer::item('live',['stream_id'=>'10','name'=>'Fixture live','category_id'=>'1','epg_channel_id'=>'fixture.epg'],1);
$movie=Normalizer::item('movie',['stream_id'=>'20','name'=>'Fixture movie','category_id'=>'1','tmdb_id'=>42,'rating'=>7],1);
$series=Normalizer::item('series',['series_id'=>'30','name'=>'Fixture series','category_id'=>'1','tmdb_id'=>52],1);
$episode=Normalizer::episode(['id'=>'40','title'=>'Fixture episode','episode_num'=>1],$series,1,1);
$liveId=$writer->upsert($live,$client);$movieId=$writer->upsert($movie,$client);$seriesId=$writer->upsert($series,$client);$episodeId=$writer->upsert($episode,$client);
$art=['state'=>'matched','tmdb_id'=>42,'poster'=>'https://image.tmdb.org/t/p/w500/fixture.jpg','backdrops'=>[]];$writer->artwork($movie,$art);
$lists=['live'=>[$liveId],'movie'=>[$movieId],'series'=>[$seriesId]];$bouquetId=$writer->bouquet('Incremental fixture',$lists);
foreach([$catLive,$catMovie,$catSeries] as $category)$writer->parent($category);
incrementalCheck((bool)$writer->pendingChanges(),'Initial mutations durably queue publication intents');
incrementalClear($writer);incrementalResetAudit($pdo);$seriesModified=incrementalRow($pdo,'streams_series',$seriesId)['last_modified'];
foreach([$catLive,$catMovie,$catSeries,$live,$movie,$series,$episode] as $item){$writer->upsert($item,$client);incrementalCheck(!$writer->changed(),'An identical '.$item['kind'].' has no runtime change');}
$writer->bouquet('Incremental fixture',$lists);foreach([$catLive,$catMovie,$catSeries] as $category)$writer->parent($category);
incrementalCheck(incrementalAudit($pdo)===0,'An unchanged repeat executes zero business, mapping or baseline INSERT/UPDATE/DELETE statements');
incrementalCheck($writer->pendingChanges()===[]&&!$writer->needsArtwork($movie),'Unchanged matched artwork creates neither publication intents nor TMDB work');
incrementalCheck(incrementalRow($pdo,'streams_series',$seriesId)['last_modified']===$seriesModified,'A stable series does not acquire a synthetic modification timestamp');

$changedLive=array_replace($live,['rating'=>8.25,'epg_id'=>'updated.epg']);incrementalResetAudit($pdo);$writer->upsert($changedLive,$client);
incrementalCheck($writer->changed()&&(float)incrementalRow($pdo,'streams',$liveId)['rating']===8.25&&incrementalRow($pdo,'streams',$liveId)['channel_id']==='updated.epg','Rating and EPG changes are detected independently of the artwork identity hash');
incrementalCheck(incrementalAudit($pdo,['streams'])===1,'A single source change updates only its stream row once');
incrementalCheck(in_array(['kind'=>'stream','target_id'=>$liveId],$writer->pendingChanges(),true),'Changed content queues its own stream for cache publication');incrementalClear($writer);
$movedMovie=array_replace($movie,['position'=>9]);incrementalResetAudit($pdo);$writer->upsert($movedMovie,$client);
incrementalCheck((int)incrementalRow($pdo,'streams',$movieId)['order']===9&&$writer->changed(),'Source order participates in incremental change detection');
$rotatedClient=new Client(['url'=>'https://rotated.fixture.example','username'=>'ROTATED_USER','password'=>'ROTATED_PRIVATE_PASSWORD']);$writer->upsert($movedMovie,$rotatedClient);
incrementalCheck(json_decode(incrementalRow($pdo,'streams',$movieId)['stream_source'],true)[0]==='https://rotated.fixture.example/movie/ROTATED_USER/ROTATED_PRIVATE_PASSWORD/20.mp4','Rotating provider host and credentials refreshes watch URLs even when metadata is unchanged');

$pdo->prepare('UPDATE streams SET stream_display_name=?,rating=9.5,stream_icon=? WHERE id=?')->execute(['Manual movie','https://local.fixture.invalid/manual.jpg',$movieId]);
$manualProps=json_decode(incrementalRow($pdo,'streams',$movieId)['movie_properties'],true);$manualProps['name']='Manual movie';$manualProps['plot']='Keep local plot';$pdo->prepare('UPDATE streams SET movie_properties=? WHERE id=?')->execute([Store::json($manualProps),$movieId]);
incrementalClear($writer);incrementalResetAudit($pdo);$writer->upsert($movedMovie,$rotatedClient);
incrementalCheck(incrementalAudit($pdo)===0&&!$writer->changed(),'Identical upstream content leaves administrator edits completely unwritten');
$renamedMovie=array_replace($movedMovie,['name'=>'Provider movie renamed','rating'=>5,'year'=>2025]);$writer->upsert($renamedMovie,$rotatedClient);$row=incrementalRow($pdo,'streams',$movieId);
incrementalCheck($row['stream_display_name']==='Manual movie'&&(float)$row['rating']===9.5&&$row['stream_icon']==='https://local.fixture.invalid/manual.jpg'&&json_decode($row['movie_properties'],true)['plot']==='Keep local plot','A changed provider record still preserves local title, rating, image and plot');
$future=incrementalAddition(['name'=>'Future default'],false,'fixture:future');$writer->upsert($renamedMovie,$rotatedClient,[],[],$future);
incrementalCheck(incrementalRow($pdo,'streams',$movieId)['stream_display_name']==='Manual movie','Publishing a future-only default cannot seize existing manual metadata');
$force=incrementalAddition(['name'=>'Explicit applied title'],true,'fixture:force');$writer->upsert($renamedMovie,$rotatedClient,[],[],$force);
incrementalCheck(incrementalRow($pdo,'streams',$movieId)['stream_display_name']==='Explicit applied title','A new one-shot apply revision is not skipped by the incremental path');
$pdo->prepare('UPDATE streams SET stream_display_name=? WHERE id=?')->execute(['Manual after apply',$movieId]);incrementalResetAudit($pdo);$writer->upsert($renamedMovie,$rotatedClient,[],[],$force);
incrementalCheck(incrementalRow($pdo,'streams',$movieId)['stream_display_name']==='Manual after apply'&&incrementalAudit($pdo)===0,'Retrying an applied revision never overwrites a later administrator edit');

$relation=(int)$writer->mapping('episode','40')['relation_id'];$pdo->prepare('DELETE FROM streams_episodes WHERE id=?')->execute([$relation]);$writer->upsert($episode,$client);
$relation=(int)$writer->mapping('episode','40')['relation_id'];
incrementalCheck($relation>0&&incrementalRow($pdo,'streams_episodes',$relation)['stream_id']==$episodeId,'An unchanged episode repairs a missing relation instead of incorrectly fast-skipping it');
$pdo->prepare('DELETE FROM streams WHERE id=?')->execute([$liveId]);$recreatedId=$writer->upsert($changedLive,$client);
incrementalCheck($recreatedId!==$liveId&&incrementalRow($pdo,'streams',$recreatedId)['stream_display_name']===$changedLive['name'],'A deleted owned target is recreated even when the provider fingerprint is unchanged');
$categoryId=(int)$writer->mapping('category_movie','1')['target_id'];$pdo->prepare('DELETE FROM streams_categories WHERE id=?')->execute([$categoryId]);$newCategoryId=$writer->upsert($catMovie,$client);$writer->upsert($renamedMovie,$rotatedClient,[],[],$force);
incrementalCheck($newCategoryId!==$categoryId&&in_array($newCategoryId,json_decode(incrementalRow($pdo,'streams',$movieId)['category_id'],true),true),'Remapped parent category IDs invalidate the content fingerprint');

incrementalClear($writer);$durableMovie=array_replace($renamedMovie,['position'=>12]);$writer->upsert($durableMovie,$rotatedClient,[],[],$force);$beforePending=$writer->pendingChanges();unset($writer);
$reopened=new Importer($pdo,$uuid,$job);incrementalCheck($reopened->pendingChanges()===$beforePending&&$beforePending!==[],'Unacknowledged publication intents survive worker reconstruction');
$reopened->upsert($durableMovie,$rotatedClient,[],[],$force);
incrementalCheck(!$reopened->changed()&&$reopened->pendingChanges()===$beforePending,'A no-op retry after the MySQL commit retains its earlier publication intent');
$otherJob=new Importer($pdo,$uuid,str_repeat('2',32));$otherSource=new Importer($pdo,str_repeat('b',32),$job);
incrementalCheck($otherJob->pendingChanges()===[]&&$otherSource->pendingChanges()===[],'Publication intents are isolated by both job and source');
$bounded=$reopened->pendingChanges(1);$reopened->ackChanges($bounded);
incrementalCheck(count($bounded)===1&&count($reopened->pendingChanges())===count($beforePending)-1,'Publication acknowledgment removes only the exact bounded delivered intents');incrementalClear($reopened);
$reopened->upsert(array_replace($durableMovie,['position'=>13]),$rotatedClient,[],[],$force);$previousIntents=$reopened->pendingChanges();
$otherSource->upsert(array_replace($catLive,['name'=>'Other source category']),$client);$unrelatedIntents=$otherSource->pendingChanges();$otherJob->recoverChanges();
incrementalCheck($reopened->pendingChanges()===[]&&$otherJob->pendingChanges()===$previousIntents,'A later job explicitly recovers unacknowledged intents from its failed or interrupted predecessor');
incrementalCheck($unrelatedIntents!==[]&&$otherSource->pendingChanges()===$unrelatedIntents,'Recovering a source never adopts or deletes another source publication work');incrementalClear($otherJob);incrementalClear($otherSource);
$beforeRollback=incrementalRow($pdo,'streams',$movieId);$pdo->exec("CREATE TRIGGER incremental_reject_update BEFORE UPDATE ON streams FOR EACH ROW BEGIN IF NEW.stream_display_name='Rollback fixture' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FIXTURE_ROLLBACK'; END IF; END");
try{$reopened->upsert($durableMovie,$rotatedClient,[],[],incrementalAddition(['name'=>'Rollback fixture'],true,'fixture:rollback'));throw new RuntimeException('EXPECTED_INCREMENTAL_ROLLBACK');}catch(PDOException $expected){}
incrementalCheck(incrementalRow($pdo,'streams',$movieId)===$beforeRollback&&$reopened->pendingChanges()===[],'Failed business transactions publish neither partial content nor stale outbox work');$pdo->exec('DROP TRIGGER incremental_reject_update');
$ledger=implode('',$pdo->query('SELECT state_json FROM catalog_mirror_local_state')->fetchAll(PDO::FETCH_COLUMN));
incrementalCheck(!str_contains($ledger,'PRIVATE_INCREMENTAL_PASSWORD')&&!str_contains($ledger,'ROTATED_PRIVATE_PASSWORD'),'Incremental fingerprints never store provider credentials in plaintext');
$replaceLive=array_replace($live,['id'=>'11','name'=>'Replace bouquet route']);$replaceId=$reopened->upsert($replaceLive,$client,[],[],incrementalAddition(['bouquet_mode'=>'replace','bouquet_ids'=>[]]));
$legacyLive=array_replace($live,['id'=>'12','name'=>'Legacy bouquet route']);$legacyId=$reopened->upsert($legacyLive,$client);$pdo->prepare('DELETE FROM catalog_mirror_local_state WHERE source_uuid=? AND kind="live" AND external_id="12"')->execute([$uuid]);
$beforeQuestions=(int)$pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];$targets=$reopened->bouquetTargets('live',['10','11','12','404']);$afterQuestions=(int)$pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
incrementalCheck(($targets['10']??null)===['target_id'=>$recreatedId,'source_bouquet'=>true]&&($targets['11']??null)===['target_id'=>$replaceId,'source_bouquet'=>false]&&($targets['12']??null)===['target_id'=>$legacyId,'source_bouquet'=>true]&&!isset($targets['404']),'A bounded bouquet page distinguishes source, replacement, legacy and missing ownership routes');
incrementalCheck($afterQuestions-$beforeQuestions<=3,'Bouquet page inspection avoids one MySQL lookup per item');
try{$reopened->bouquetTargets('live',array_fill(0,1001,'10'));throw new RuntimeException('EXPECTED_BOUQUET_PAGE_BOUND');}catch(RuntimeException $error){incrementalCheck($error->getMessage()==='MIRROR_SOURCE_SIZE','Oversize bouquet lookup pages fail before an unbounded SQL request');}

// Exercise the real bounded engine, not just its writer: repeated jobs must
// skip both complete cache passes and already matched TMDB requests.
$state=$directory.'/incremental-engine-state';$store=new Store($state);$source=$store->save(['name'=>'Engine incremental','url'=>'https://engine.fixture.example','username'=>'ENGINE_FIXTURE','password'=>'ENGINE_PRIVATE_FIXTURE']);
incrementalCheck($source['refresh_minutes']===0,'A new source is manual-only until its administrator explicitly selects automatic synchronization');
$catalog=['get_live_categories'=>[['category_id'=>'9','category_name'=>'Engine Live']],'get_vod_categories'=>[['category_id'=>'9','category_name'=>'Engine Movies']],'get_series_categories'=>[],'get_live_streams'=>[],'get_vod_streams'=>[],'get_series'=>[]];
for($i=1;$i<=128;$i++)$catalog['get_live_streams'][]=['stream_id'=>(string)$i,'name'=>'Engine live '.$i,'category_id'=>'9'];
for($i=1;$i<=12;$i++)$catalog['get_vod_streams'][]=['stream_id'=>(string)(1000+$i),'name'=>'Engine movie '.$i,'category_id'=>'9','tmdb_id'=>1000+$i,'year'=>2024];
$apiCalls=0;$artCalls=0;$notified=[];$tailSeen=[];
$clients=static function(array $credentials)use(&$catalog,&$apiCalls):Client{return new Client($credentials,static function(string $action)use(&$catalog,&$apiCalls):array{$apiCalls++;if($action==='')return ['user_info'=>['auth'=>1,'status'=>'Active']];if(!array_key_exists($action,$catalog))throw new RuntimeException('UNEXPECTED_INCREMENTAL_PROVIDER_CALL');return $catalog[$action];});};
$artworks=static function()use(&$artCalls):TmdbArtwork{return new TmdbArtwork(static function(string $path)use(&$artCalls):array{$artCalls++;if(!preg_match('~^/movie/(10[0-9]{2})$~D',$path,$match))throw new RuntimeException('UNEXPECTED_INCREMENTAL_TMDB_CALL');$id=(int)$match[1];return ['id'=>$id,'title'=>'Engine movie '.($id-1000),'release_date'=>'2024-01-01','poster_path'=>'/incremental'.$id.'.jpg'];},['tmdb_api_key'=>'INCREMENTAL_FIXTURE_KEY','tmdb_language'=>'en-US']);};
$notify=static function(array $streams,?int $bouquet,array $series=[])use(&$notified):void{$notified[]=['streams'=>$streams,'bouquet'=>$bouquet,'series'=>$series];};
$drain=static function(string $id)use($state,$pdo,$clients,$artworks,$notify,&$tailSeen):array{for($tick=0;$tick<300;$tick++){$fresh=new Store($state);(new Engine($fresh,$pdo,$clients,$artworks,$notify,static fn()=>false))->work(1.0,7);$raw=$fresh->rawJob($id);$cursor=json_decode($raw['cursor'],true)?:[];if(isset($cursor['finalize']))$tailSeen[$id][]=Store::json($cursor['finalize']);$job=$fresh->publicJob($raw);if($job['state']==='awaiting_approval'){$review=$fresh->categoryReview($id);$fresh->approveCategories($id,[],true,$review['token'],$pdo);continue;}if($job['state']==='failed')throw new RuntimeException('INCREMENTAL_ENGINE_FAILED:'.$job['error']);if($job['state']==='succeeded')return $job;}throw new RuntimeException('INCREMENTAL_ENGINE_BUDGET_EXHAUSTED');};
$first=$store->queue($source['id'],'sync');$firstJob=$drain($first['id']);incrementalCheck($firstJob['state']==='succeeded'&&$artCalls===12&&count($notified)>0,'The first engine job publishes all selected records and matches movie art');
incrementalCheck(count(array_unique($tailSeen[$first['id']]??[]))>=2,'Large source-bouquet assembly resumes its bounded tail across fresh worker instances');
$beforeArt=$artCalls;$notified=[];incrementalResetAudit($pdo);$second=$store->queue($source['id'],'sync');$secondJob=$drain($second['id']);
incrementalCheck(incrementalAudit($pdo)===0,'A second real engine job over 140 unchanged items makes zero MySQL business or ownership mutations');
incrementalCheck($notified===[]&&$artCalls===$beforeArt,'A second real engine job performs zero cache notifications and zero TMDB requests');
$catalog['get_live_streams'][63]['epg_channel_id']='changed.engine.epg';$notified=[];incrementalResetAudit($pdo);$third=$store->queue($source['id'],'sync');$drain($third['id']);
incrementalCheck(incrementalAudit($pdo,['streams'])===1,'Changing one of 140 upstream items updates exactly one stream');
$engineWriter=new Importer($pdo,$store->source($source['id'])['uuid']);$changedId=(int)$engineWriter->mapping('live','64')['target_id'];$notifiedStreams=[];foreach($notified as $notice)foreach($notice['streams'] as $id)$notifiedStreams[$id]=true;
incrementalCheck(array_keys($notifiedStreams)===[$changedId]&&$artCalls===$beforeArt,'Incremental engine publication touches only the changed stream and reuses all artwork');
$catalog['get_live_streams'][]=['stream_id'=>'129','name'=>'Engine new live','category_id'=>'9'];$notified=[];incrementalResetAudit($pdo);$fourth=$store->queue($source['id'],'sync');$drain($fourth['id']);
$newId=(int)$engineWriter->mapping('live','129')['target_id'];$notifiedStreams=[];foreach($notified as $notice)foreach($notice['streams'] as $id)$notifiedStreams[$id]=true;
incrementalCheck(incrementalAudit($pdo,['streams'])===1&&array_keys($notifiedStreams)===[$newId]&&$artCalls===$beforeArt,'A newly discovered item is inserted and published without rewriting the previous 140 records');
$engineBouquet=(int)$engineWriter->mapping('bouquet','1')['target_id'];$members=json_decode(incrementalRow($pdo,'bouquets',$engineBouquet)['bouquet_channels'],true);
incrementalCheck(count($members)===129&&end($members)===$newId&&count(array_unique($members))===129,'Incremental additions retain source order and do not duplicate existing bouquet membership');
$notified=[];$legacy=$store->queue($source['id'],'sync');$legacyCounts=json_decode($store->rawJob($legacy['id'])['counts'],true)?:[];unset($legacyCounts['_incremental']);$store->change($legacy['id'],['counts'=>$legacyCounts]);$legacyJob=$drain($legacy['id']);
incrementalCheck($legacyJob['state']==='succeeded'&&count(array_unique($tailSeen[$legacy['id']]??[]))>=2,'A resumed legacy job also checkpoints its large publication tail across fresh workers');
$legacyStreams=[];foreach($notified as $notice)foreach($notice['streams'] as $id)$legacyStreams[$id]=true;
incrementalCheck(count($legacyStreams)===count($catalog['get_live_streams'])+count($catalog['get_vod_streams'])&&$artCalls===$beforeArt,'Legacy jobs retain full cache-publication recovery while reusing their matched artwork');
$oldJob=str_repeat('3',32);$oldWriter=new Importer($pdo,$store->source($source['id'])['uuid'],$oldJob);$dirtyItem=Normalizer::item('live',array_replace($catalog['get_live_streams'][63],['epg_channel_id'=>'dirty.zero.epg']),64);$oldWriter->upsert($dirtyItem,new Client($store->secret($store->source($source['id']))));
$catalog['get_live_streams']=[];$catalog['get_vod_streams']=[];$notified=[];incrementalResetAudit($pdo);$zero=$store->queue($source['id'],'sync');$zeroJob=$drain($zero['id']);$zeroStreams=[];foreach($notified as $notice)foreach($notice['streams'] as $id)$zeroStreams[$id]=true;
incrementalCheck($zeroJob['state']==='succeeded'&&$zeroJob['progress']['done']===$zeroJob['progress']['total']&&array_keys($zeroStreams)===[$changedId]&&$oldWriter->pendingChanges()===[],'A zero-match job still recovers and publishes a predecessor committed change before reporting completion');
incrementalCheck(incrementalAudit($pdo)===0&&incrementalRow($pdo,'streams',$changedId)['channel_id']==='dirty.zero.epg','Zero-match publication recovery leaves existing content and ownership rows unwritten');
echo json_encode(['accepted'=>true,'incremental_sql_checks'=>$checks,'unchanged_engine_records'=>140,'unchanged_dml'=>0,'unchanged_notifications'=>0,'unchanged_tmdb_requests'=>0,'private_socket_only'=>true,'production_touched'=>false]).PHP_EOL;
