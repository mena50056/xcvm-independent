<?php
declare(strict_types=1);
$socket=(string)getenv('HORUS_CATALOG_TEST_SOCKET');$database=(string)getenv('HORUS_CATALOG_TEST_DATABASE');$directory=realpath(dirname($socket));
if($database!=='catalog_mirror_addition_qa'||!$directory||dirname($directory)!==realpath(sys_get_temp_dir())||!preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D',basename($directory))||basename($socket)!=='mysql.sock'||is_link($socket)||!file_exists($socket))throw new RuntimeException('DISPOSABLE_ADDITION_DATABASE_REQUIRED');
require dirname(__DIR__).'/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\{ImportOptions,Importer,Store,Client,Normalizer,Engine,AdditionStore,CacheInvalidator};
use XcVm\Core\Config\SettingsManager;
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
$cacheRoot=$directory.'/addition-cache';foreach(['cache','streams','series','config'] as $child)mkdir($cacheRoot.'/'.$child,0700,true);
foreach(['CACHE_TMP_PATH'=>'cache','STREAMS_TMP_PATH'=>'streams','SERIES_TMP_PATH'=>'series','CONFIG_PATH'=>'config'] as $constant=>$child)define($constant,$cacheRoot.'/'.$child.'/');SettingsManager::set(['enable_cache'=>1]);
$reader=new class($pdo){public ?PDOStatement $result=null;public function __construct(private PDO $pdo){}public function query(string $sql,mixed ...$args):bool{if(!preg_match('/^\s*SELECT\b/i',$sql))throw new RuntimeException('ADDITION_CACHE_READ_ONLY');$this->result=$this->pdo->prepare($sql);return $this->result->execute($args);}};
$checks=0;
function additionCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function additionReject(callable $run,string $code,string $label):void{try{$run();}catch(Throwable $e){additionCheck($e->getMessage()===$code,$label);return;}throw new RuntimeException('Expected '.$label);}
function additionRow(PDO $pdo,string $table,int $id):array{$q=$pdo->prepare('SELECT * FROM `'.$table.'` WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);}
function additionNodes(PDO $pdo,int $id):array{$q=$pdo->prepare('SELECT server_id,parent_id,on_demand FROM streams_servers WHERE stream_id=? ORDER BY server_stream_id');$q->execute([$id]);return array_map(fn($r)=>['id'=>(int)$r['server_id'],'parent_id'=>(int)($r['parent_id']??0),'on_demand'=>(bool)$r['on_demand']],$q->fetchAll(PDO::FETCH_ASSOC));}
function additionArguments(PDO $pdo,int $id):array{$q=$pdo->prepare('SELECT argument_id,value FROM streams_options WHERE stream_id=? ORDER BY argument_id');$q->execute([$id]);return $q->fetchAll(PDO::FETCH_KEY_PAIR);}
function additionBusiness(PDO $pdo):array{$out=[];foreach(['streams','streams_series','streams_categories','streams_servers','streams_options','streams_episodes','bouquets','catalog_mirror_items','catalog_mirror_local_state'] as $table)$out[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1,2')->fetchAll(PDO::FETCH_ASSOC)));return $out;}
function additionFrozen(array $profile,bool $apply=false,string $revision='fixture:1'):array{return ['profile'=>$profile,'apply_existing'=>$apply,'revision'=>$revision];}
$pdo->exec("UPDATE servers SET server_name='Fixture MAIN',server_ip='127.0.0.1',enabled=1,server_type=0,is_main=1,timeshift_only=0 WHERE id=1");
$pdo->exec("INSERT INTO servers(id,server_name,server_ip,enabled,server_type,is_main,timeshift_only) VALUES(2,'Fixture LB','127.0.0.2',1,0,0,0),(3,'Disabled fixture','127.0.0.3',0,0,0,0),(4,'Proxy fixture','127.0.0.4',1,1,0,0)");
$pdo->exec("INSERT INTO streams_categories(id,category_type,category_name) VALUES(900001,'live','Local live'),(900002,'movie','Local movie'),(900003,'series','Local series')");
$pdo->exec("INSERT INTO bouquets(id,bouquet_name,bouquet_channels,bouquet_movies,bouquet_series,bouquet_radios) VALUES(900001,'Local chosen bouquet','[]','[]','[]','[]')");
$pdo->exec("INSERT INTO profiles(profile_id,profile_name,profile_options) VALUES(901,'Fixture transcode','{}')");
$protected=[];foreach(['users','lines','settings','servers','signals','queue','crontab'] as $table)$protected[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC)));
$store=new Store($directory.'/addition-real-state');$source=$store->save(['name'=>'Configured source','url'=>'https://fixture.example','username'=>'FIXTURE_SOURCE','password'=>'FIXTURE_PASSWORD','refresh_minutes'=>0]);$uuid=$store->source($source['id'])['uuid'];$writer=new Importer($pdo,$uuid);$client=new Client(['url'=>'https://fixture.example','username'=>'FIXTURE_SOURCE','password'=>'FIXTURE_PASSWORD']);
foreach(['live'=>'9','movie'=>'4','series'=>'7'] as $kind=>$id)$writer->upsert(Normalizer::category($kind,['category_id'=>$id,'category_name'=>'Source '.$kind],1),$client);
$live=Normalizer::item('live',['stream_id'=>'101','name'=>'Source live','category_id'=>'9','epg_channel_id'=>'provider.epg'],1);
$movie=Normalizer::item('movie',['stream_id'=>'201','name'=>'Source movie','category_id'=>'4','year'=>2020,'tmdb_id'=>10,'rating'=>5],1);
$show=Normalizer::item('series',['series_id'=>'301','name'=>'Source show','category_id'=>'7','year'=>2021,'tmdb_id'=>20],1);
$episode=Normalizer::episode(['id'=>'401','title'=>'Source episode','episode_num'=>1],$show,1,1);
$rootNode=['id'=>1,'parent_id'=>0,'on_demand'=>false];$lbNode=['id'=>2,'parent_id'=>1,'on_demand'=>true];
$liveProfile=['mode'=>'protected','servers'=>[$rootNode],'user_agent'=>'ADD_PRIVATE_UA','cookie'=>'ADD_PRIVATE_COOKIE','category_mode'=>'append','category_ids'=>[900001],'bouquet_mode'=>'append','bouquet_ids'=>[900001]];
$movieProfile=['mode'=>'relay','servers'=>[$rootNode,$lbNode],'transcode_profile_id'=>901,'target_container'=>'mkv','read_native'=>false,'name'=>'فيلم العميل','rating'=>7.25,'tmdb_id'=>42,'plot'=>'Local plot','country'=>'Local country'];
$showProfile=['name'=>'Client series','rating'=>8,'tmdb_id'=>52,'plot'=>'Local series plot'];
$liveID=$writer->upsert($live,$client,[],[],additionFrozen($liveProfile));$movieID=$writer->upsert($movie,$client,[],[],additionFrozen($movieProfile));$showID=$writer->upsert($show,$client,[],[],additionFrozen($showProfile));$episodeID=$writer->upsert($episode,$client,[],[],additionFrozen(['mode'=>'protected','servers'=>[$rootNode],'name'=>'Client episode']));
$row=additionRow($pdo,'streams',$liveID);$args=additionArguments($pdo,$liveID);
additionCheck((int)$row['direct_source']===1&&(int)$row['direct_proxy']===1&&additionNodes($pdo,$liveID)===[$rootNode],'Protected defaults create exactly the explicit enabled relay without a producer task');
additionCheck(($args[1]??null)==='ADD_PRIVATE_UA'&&($args[17]??null)==='ADD_PRIVATE_COOKIE','Configured protected fetch options use the real stream argument IDs');
additionCheck(in_array(900001,array_map('intval',json_decode($row['category_id'],true)),true)&&in_array($liveID,json_decode(additionRow($pdo,'bouquets',900001)['bouquet_channels'],true),true),'Configured category and bouquet append routes preserve source membership and add the chosen local targets');
$row=additionRow($pdo,'streams',$movieID);$props=json_decode($row['movie_properties'],true);
additionCheck((int)$row['direct_source']===0&&(int)$row['direct_proxy']===0&&(int)$row['enable_transcode']===1&&(int)$row['transcode_profile_id']===901&&$row['target_container']==='mkv'&&additionNodes($pdo,$movieID)===[$rootNode,$lbNode],'Relay defaults retain nested node parents, On Demand and an explicit transcode profile');
additionCheck($row['stream_display_name']==='فيلم العميل'&&(float)$row['rating']===7.25&&(int)$row['tmdb_id']===42&&$props['name']==='فيلم العميل'&&$props['plot']==='Local plot','Per-item movie metadata reaches both numeric SQL fields and consistent movie properties');
$beforeSparse=additionBusiness($pdo);
additionReject(fn()=>$writer->upsert($live,$client,[],[],additionFrozen(['servers'=>[]],true,'sparse-orphan:1')),'MIRROR_ADDITION_SERVER_REQUIRED','A sparse one-shot apply cannot orphan a row whose existing effective policy remains protected');
additionCheck(additionBusiness($pdo)===$beforeSparse,'Final-row protection validation rolls back content, nodes and ownership baselines together');
additionCheck(additionRow($pdo,'streams_series',$showID)['title']==='Client series'&&additionRow($pdo,'streams',$episodeID)['stream_display_name']==='Client episode','Series and episode overrides stay separate from the same library defaults');
$art=['state'=>'matched','tmdb_id'=>42,'poster'=>'https://image.tmdb.org/t/p/w500/fixture.jpg','backdrops'=>['https://image.tmdb.org/t/p/w1280/fixture-back.jpg']];
$writer->artwork($movie,$art,[],additionFrozen($movieProfile));$row=additionRow($pdo,'streams',$movieID);$props=json_decode($row['movie_properties'],true);
additionCheck($row['stream_display_name']==='فيلم العميل'&&$props['name']==='فيلم العميل'&&$props['plot']==='Local plot'&&$row['stream_icon']===$art['poster'],'TMDB enrichment publishes allowed images without undoing a configured local display title or plot');
additionCheck($writer->matchingItem($movie,additionFrozen($movieProfile))['name']==='Source movie'&&$writer->matchingItem($movie,additionFrozen($movieProfile))['tmdb_id']===42,'TMDB uses the original provider title and the deliberately applied local TMDB hint');
$bouquet=$writer->bouquet('Configured source',['live'=>[$liveID],'movie'=>[$movieID],'series'=>[$showID]]);CacheInvalidator::refresh($pdo,$reader,[$liveID,$movieID,$episodeID],$bouquet,[$showID]);
$cache=igbinary_unserialize(file_get_contents(STREAMS_TMP_PATH.'stream_'.$liveID));
additionCheck((int)$cache['info']['direct_proxy']===1&&isset($cache['servers'][1])&&in_array(900001,$cache['bouquets'],true),'Actual cache publication immediately includes configured protection, relay and appended local bouquet');
$before=additionBusiness($pdo);$writer->upsert($live,$client,[],[],additionFrozen($liveProfile));$writer->upsert($movie,$client,[],[],additionFrozen($movieProfile));
additionCheck((int)$pdo->query('SELECT COUNT(*) FROM streams_servers WHERE stream_id IN ('.$liveID.','.$movieID.')')->fetchColumn()===3&&(int)$writer->mapping('movie','201')['target_id']===$movieID,'Repeating an import keeps every existing target and avoids duplicate relay assignments');

// Simulate ordinary administrator changes through their stored SQL shape.
$pdo->prepare('UPDATE streams SET direct_source=0,direct_proxy=0,read_native=0,allow_record=1,tv_archive_duration=5,custom_ffmpeg=?,transcode_profile_id=901,enable_transcode=1 WHERE id=?')->execute(['-c:v copy',$liveID]);
$pdo->prepare('UPDATE streams_options SET value=? WHERE stream_id=? AND argument_id=1')->execute(['MANUAL_PRIVATE_UA',$liveID]);$pdo->prepare('UPDATE streams_servers SET on_demand=1 WHERE stream_id=?')->execute([$liveID]);
$manualProps=json_decode(additionRow($pdo,'streams',$movieID)['movie_properties'],true);$manualProps['name']='Manual movie';$manualProps['plot']='Manual plot';$manualProps['movie_image']='https://local.fixture.invalid/manual.jpg';$manualProps['tmdb_id']=77;
$pdo->prepare('UPDATE streams SET stream_display_name=?,rating=9,tmdb_id=77,stream_icon=?,movie_properties=? WHERE id=?')->execute(['Manual movie','https://local.fixture.invalid/manual.jpg',Store::json($manualProps),$movieID]);
additionCheck($writer->matchingItem($movie,additionFrozen($movieProfile))['tmdb_id']===77,'A later administrator TMDB edit wins over an older applied hint when selecting the enrichment request');
$changedLive=array_replace($live,['name'=>'Provider renamed live','position'=>8]);$changedMovie=array_replace($movie,['name'=>'Provider renamed movie','year'=>2024,'tmdb_id'=>11]);$changedClient=new Client(['url'=>'https://changed.fixture.example','username'=>'FIXTURE_SOURCE','password'=>'FIXTURE_PASSWORD']);
$writer->upsert($changedLive,$changedClient,[],[],additionFrozen($liveProfile));$writer->upsert($changedMovie,$changedClient,[],[],additionFrozen($movieProfile));$writer->artwork($changedMovie,array_replace($art,['tmdb_id'=>42,'poster'=>'https://image.tmdb.org/t/p/w500/new.jpg']),[],additionFrozen($movieProfile));
$row=additionRow($pdo,'streams',$liveID);
additionCheck((int)$row['direct_source']===0&&(int)$row['direct_proxy']===0&&(int)$row['allow_record']===1&&(int)$row['tv_archive_duration']===5&&$row['custom_ffmpeg']==='-c:v copy'&&(int)$row['transcode_profile_id']===901,'A later source refresh preserves every manually edited technical field instead of resetting it to import defaults');
additionCheck(additionNodes($pdo,$liveID)[0]['on_demand']===true&&additionArguments($pdo,$liveID)[1]==='MANUAL_PRIVATE_UA','Automatic synchronization preserves administrator server attributes and sensitive fetch-option edits');
additionCheck((int)$row['order']===8&&str_starts_with(json_decode($row['stream_source'],true)[0],'https://changed.fixture.example/'),'Source-owned watch URLs and positions still refresh while local settings stay intact');
$row=additionRow($pdo,'streams',$movieID);$props=json_decode($row['movie_properties'],true);
additionCheck($row['stream_display_name']==='Manual movie'&&(float)$row['rating']===9.0&&(int)$row['tmdb_id']===77&&$props['name']==='Manual movie'&&$props['plot']==='Manual plot'&&$row['stream_icon']==='https://local.fixture.invalid/manual.jpg'&&$props['movie_image']==='https://local.fixture.invalid/manual.jpg','Both import and artwork phases preserve manual movie title, rating, TMDB identity, plot and image edits');
$force=additionFrozen($liveProfile,true,'fixture:2');$writer->upsert($changedLive,$changedClient,[],[],$force);
additionCheck((int)additionRow($pdo,'streams',$liveID)['direct_proxy']===1&&additionNodes($pdo,$liveID)===[$rootNode]&&additionArguments($pdo,$liveID)[1]==='ADD_PRIVATE_UA','An explicit one-shot apply can intentionally replace selected local policy, nodes and fetch settings');
$pdo->prepare('UPDATE streams SET direct_source=0,direct_proxy=0 WHERE id=?')->execute([$liveID]);$writer->upsert($changedLive,$changedClient,[],[],$force);
additionCheck((int)additionRow($pdo,'streams',$liveID)['direct_proxy']===0,'Retrying the same one-shot apply revision does not overwrite a later administrator edit a second time');
$newRoot=['id'=>2,'parent_id'=>0,'on_demand'=>false];$newDefaults=array_replace($liveProfile,['servers'=>[$newRoot]]);$writer->upsert($changedLive,$changedClient,[],[],additionFrozen($newDefaults,false,'fixture:3'));
additionCheck((int)additionRow($pdo,'streams',$liveID)['direct_proxy']===0&&additionNodes($pdo,$liveID)===[$rootNode]&&additionArguments($pdo,$liveID)[1]==='ADD_PRIVATE_UA','A newly published default does not retroactively replace existing local settings without explicit apply');
$newLive=array_replace($live,['id'=>'102','name'=>'New source live','position'=>9]);$newID=$writer->upsert($newLive,$client,[],[],additionFrozen($newDefaults,false,'fixture:3'));
additionCheck((int)additionRow($pdo,'streams',$newID)['direct_proxy']===1&&additionNodes($pdo,$newID)===[$newRoot],'The same newly published default applies to newly discovered content');
$directItem=array_replace($live,['id'=>'104','name'=>'Direct override']);$directID=$writer->upsert($directItem,$client,[],[],additionFrozen(ImportOptions::effective($liveProfile,['mode'=>'direct'])));
additionCheck((int)additionRow($pdo,'streams',$directID)['direct_source']===1&&(int)additionRow($pdo,'streams',$directID)['direct_proxy']===0&&additionNodes($pdo,$directID)===[]&&additionArguments($pdo,$directID)===[],
    'A new item can explicitly choose Direct over protected library defaults without inheriting unusable nodes or secrets');
$autoMovie=array_replace($movie,['id'=>'202','name'=>'Auto matched movie']);$autoProfile=['tmdb_id'=>0];$autoID=$writer->upsert($autoMovie,$client,[],[],additionFrozen($autoProfile));
$writer->artwork($autoMovie,array_replace($art,['tmdb_id'=>88,'poster'=>'https://image.tmdb.org/t/p/w500/automatic.jpg']),[],additionFrozen($autoProfile));$writer->upsert($autoMovie,$client,[],[],additionFrozen($autoProfile));
additionCheck((int)additionRow($pdo,'streams',$autoID)['tmdb_id']===88&&additionRow($pdo,'streams',$autoID)['stream_icon']==='https://image.tmdb.org/t/p/w500/automatic.jpg',
    'An explicit zero TMDB hint permits automatic resolution and does not erase the resolved identity on the next synchronization');
$legacyLive=array_replace($live,['id'=>'103','name'=>'Legacy owned source']);$legacyID=$writer->upsert($legacyLive,$client);$pdo->prepare('DELETE FROM catalog_mirror_local_state WHERE source_uuid=? AND kind="live" AND external_id="103"')->execute([$uuid]);
$pdo->prepare('UPDATE streams SET direct_source=0,direct_proxy=0,read_native=0,allow_record=1,stream_display_name=? WHERE id=?')->execute(['Legacy manual title',$legacyID]);$writer->upsert(array_replace($legacyLive,['name'=>'Provider changed legacy']),$changedClient);
additionCheck(additionRow($pdo,'streams',$legacyID)['stream_display_name']==='Legacy manual title'&&(int)additionRow($pdo,'streams',$legacyID)['allow_record']===1&&(int)additionRow($pdo,'streams',$legacyID)['direct_source']===0,'Legacy owned content without a baseline keeps uncertain local metadata and technical settings');
$ledger=$pdo->query('SELECT state_json FROM catalog_mirror_local_state')->fetchAll(PDO::FETCH_COLUMN);
additionCheck(!str_contains(implode('',$ledger),'ADD_PRIVATE_')&&!str_contains(implode('',$ledger),'MANUAL_PRIVATE_'),'The SQL ownership ledger stores hashes instead of plaintext sensitive option values');
$before=additionBusiness($pdo);
foreach([
 [['mode'=>'protected'],'MIRROR_ADDITION_SERVER_REQUIRED'],
 [['mode'=>'protected','servers'=>[['id'=>3,'parent_id'=>0,'on_demand'=>false]]],'MIRROR_ADDITION_SERVER_INVALID'],
 [['mode'=>'protected','servers'=>[['id'=>4,'parent_id'=>0,'on_demand'=>false]]],'MIRROR_ADDITION_SERVER_INVALID'],
 [['mode'=>'protected','servers'=>[$rootNode,$lbNode]],'MIRROR_ADDITION_SERVER_INVALID'],
 [['mode'=>'direct','servers'=>[$rootNode]],'MIRROR_ADDITION_INCOMPATIBLE'],
 [['mode'=>'relay','servers'=>[$rootNode],'transcode_profile_id'=>99999],'MIRROR_ADDITION_REFERENCE'],
 [['category_mode'=>'append','category_ids'=>[900002]],'MIRROR_ADDITION_REFERENCE']
] as [$profile,$code]){additionReject(fn()=>ImportOptions::validate($pdo,'live',$profile),$code,'Invalid addition references and incompatible delivery fail with '.$code);additionCheck(additionBusiness($pdo)===$before,'Profile validation writes no content, runtime node, source option or ownership row');}
additionReject(fn()=>ImportOptions::validate($pdo,'movie',['mode'=>'protected','servers'=>[['id'=>2,'parent_id'=>0,'on_demand'=>false]]]),'MIRROR_ADDITION_VOD_MAIN','Protected VOD cannot be assigned to a serve-only load balancer without its PHP admission capability');
additionCheck(additionBusiness($pdo)===$before,'Unsupported protected VOD placement is rejected without target or ownership writes');
additionReject(fn()=>ImportOptions::validate($pdo,'live',['mode'=>'relay','servers'=>[$rootNode],'headers'=>"X-Emoji: \u{1F600}\r\n"]),'MIRROR_UNSUPPORTED_TEXT','Four-byte header text is rejected against the actual legacy source-options charset before import');
additionCheck(additionBusiness($pdo)===$before,'A source-options charset failure preserves every target, runtime assignment and ownership row');

// Freeze a two-item invalid draft, then execute the real engine. Even its first
// valid item and categories must remain unwritten because preflight checks all.
$bad=$store->save(['name'=>'Preflight fixture','url'=>'https://fixture.example','username'=>'PREFLIGHT','password'=>'FIXTURE','refresh_minutes'=>0]);$preview=$store->queue($bad['id'],'preview');$raw=$store->rawJob($preview['id']);
$store->record($raw['snapshot'],Normalizer::category('live',['category_id'=>'9','category_name'=>'Preflight category'],1));foreach(['1','2'] as $external)$store->record($raw['snapshot'],Normalizer::item('live',['stream_id'=>$external,'name'=>'Preflight '.$external,'category_id'=>'9'],(int)$external));
$token=$store->planReady($raw,['live'=>2,'movie'=>0,'series'=>0,'episode'=>0,'categories'=>1]);$addition=new AdditionStore($store);$draft=$addition->draft($bad['id'],$preview['id'],$token);$saved=$addition->save(['draft'=>$draft['draft'],'version'=>1,'defaults'=>['live'=>['mode'=>'protected','servers'=>[$rootNode]]],'items'=>[['kind'=>'live','id'=>'2','settings'=>['servers'=>[['id'=>3,'parent_id'=>0,'on_demand'=>false]]]]]]);
$queued=$store->queue($bad['id'],'import',$token,['draft'=>$draft['draft'],'version'=>$saved['version']]);$before=additionBusiness($pdo);
for($tick=0;$tick<4;$tick++){(new Engine($store,$pdo,static fn($credentials)=>new Client($credentials,static function(){throw new RuntimeException('NO_SOURCE_NETWORK_IN_PREFLIGHT_FIXTURE');}),null,null,static fn()=>false))->work(1.0,3);$job=$store->publicJob($store->rawJob($queued['id']));if($job['state']==='awaiting_approval'){$review=$store->categoryReview($job['id']);$store->approveCategories($job['id'],[],true,$review['token'],$pdo);}if($job['state']==='failed')break;}
additionCheck($job['state']==='failed'&&$job['error']==='MIRROR_ADDITION_SERVER_INVALID'&&additionBusiness($pdo)===$before,'Whole-job preflight rejects a later invalid item before creating even the first category or content row');
foreach($protected as $table=>$hash)additionCheck(hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC)))===$hash,'Addition imports never modify unrelated operational table '.$table);
echo json_encode(['accepted'=>true,'addition_sql_checks'=>$checks,'private_socket_only'=>true,'production_touched'=>false,'manual_edits_preserved'=>true]).PHP_EOL;
