<?php
declare(strict_types=1);
$socket=(string)getenv('HORUS_CATALOG_TEST_SOCKET');$database=(string)getenv('HORUS_CATALOG_TEST_DATABASE');$directory=realpath(dirname($socket));
if($database!=='catalog_mirror_selection_qa'||!$directory||dirname($directory)!==realpath(sys_get_temp_dir())||!preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D',basename($directory))||basename($socket)!=='mysql.sock'||is_link($socket)||!file_exists($socket))throw new RuntimeException('DISPOSABLE_SELECTION_DATABASE_REQUIRED');
require dirname(__DIR__).'/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\{Store,AdditionStore,Engine,Client,TmdbArtwork,Normalizer,Importer};
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$state=$directory.'/selection-state';$store=new Store($state);$addition=new AdditionStore($store);$checks=0;$notifications=[];$artCalls=[];
function selectionCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function selectionMap(PDO $pdo,string $uuid):array{$q=$pdo->prepare('SELECT * FROM catalog_mirror_items WHERE source_uuid=? ORDER BY kind,external_id');$q->execute([$uuid]);$out=[];foreach($q->fetchAll(PDO::FETCH_ASSOC)as$r)$out[$r['kind'].':'.$r['external_id']]=$r;return $out;}
function selectionBusiness(PDO $pdo):array{$out=[];foreach(['streams','streams_series','streams_categories','streams_servers','streams_options','streams_episodes','bouquets','catalog_mirror_items','catalog_mirror_local_state'] as $table)$out[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1,2')->fetchAll(PDO::FETCH_ASSOC)));return $out;}
$catalog=[];for($i=1;$i<=100;$i++)$catalog[]=['stream_id'=>(string)$i,'name'=>'Source live '.$i,'category_id'=>'9','stream_icon'=>'https://UNTRUSTED_ART/image.jpg'];
$clients=static function(array $credentials)use(&$catalog):Client{return new Client($credentials,static function(string $action,array $extra)use($credentials,&$catalog):array{
 if($action==='')return ['user_info'=>['auth'=>1,'status'=>'Active','allowed_output_formats'=>['ts']]];
 if($credentials['username']==='SELECT_SERIES')return match($action){'get_series_categories'=>[['category_id'=>'7','category_name'=>'Series category']], 'get_series'=>[['series_id'=>'301','name'=>'Excluded series','category_id'=>'7','tmdb_id'=>20],['series_id'=>'302','name'=>'Included series','category_id'=>'7','tmdb_id'=>21]],'get_series_info'=>['episodes'=>[1=>[['id'=>(string)$extra['series_id']==='301'?'401':'402','title'=>'Source episode','episode_num'=>1]]]],default=>[]};
 return match($action){'get_live_categories'=>[['category_id'=>'9','category_name'=>'Selected child','parent_id'=>'2'],['category_id'=>'2','category_name'=>'Required parent'],['category_id'=>'8','category_name'=>'Unused category']],'get_live_streams'=>$catalog,default=>[]};
 });};
$artworks=static function()use(&$artCalls):TmdbArtwork{return new TmdbArtwork(static function(string $path)use(&$artCalls):?array{$artCalls[]=$path;if(str_starts_with($path,'/tv/20'))throw new RuntimeException('EXCLUDED_ARTWORK_REQUEST');return match($path){'/tv/21'=>['id'=>21,'name'=>'Included series','poster_path'=>'/included.jpg'],'/tv/21/season/1'=>['season_number'=>1,'episodes'=>[['id'=>2101,'season_number'=>1,'episode_number'=>1,'still_path'=>'/included-episode.jpg']]],default=>null};},['tmdb_api_key'=>'FIXTURE_NO_NETWORK']);};
$notify=static function(array $ids,?int $bouquet,array $series=[])use(&$notifications):void{$notifications[]=[$ids,$series];};
$drain=static function(string $id)use($state,$pdo,$clients,$artworks,$notify):array{
 for($tick=0;$tick<200;$tick++){$fresh=new Store($state);(new Engine($fresh,$pdo,$clients,$artworks,$notify,static fn()=>false))->work(1.0,17);$job=$fresh->publicJob($fresh->rawJob($id));if($job['state']==='awaiting_approval'){$review=$fresh->categoryReview($id,0,50);$fresh->approveCategories($id,[],true,$review['token'],$pdo);continue;}if($job['state']==='failed')throw new RuntimeException('SELECTION_JOB_FAILED_'.$job['error']);if($job['state']==='succeeded')return $job;}
 throw new RuntimeException('SELECTION_JOB_DID_NOT_FINISH');
};
$source=$store->save(['name'=>'Ten of one hundred','url'=>'https://fixture.example','username'=>'SELECT_LIVE','password'=>'FIXTURE','refresh_minutes'=>0,'content_types'=>['live']]);$sourceId=$source['id'];$uuid=$store->source($sourceId)['uuid'];$preview=$drain($store->queue($sourceId,'preview')['id']);$draft=$addition->draft($sourceId,$preview['id'],$preview['plan']['token']);
$decisions=[];for($i=1;$i<=10;$i++)$decisions[]=['kind'=>'live','id'=>(string)$i,'settings'=>['include'=>true,'mode'=>'direct']];
// Invalid dynamic references on excluded rows must not block a safe selected
// subset. Selected Direct overrides drop inherited protected server settings.
$defaults=['live'=>['include'=>false,'mode'=>'protected','servers'=>[['id'=>99999,'parent_id'=>0,'on_demand'=>false]]]];
$saved=$addition->save(['draft'=>$draft['draft'],'version'=>1,'defaults'=>$defaults,'items'=>$decisions]);$page=$addition->items(['draft'=>$draft['draft'],'kind'=>'live','offset'=>0,'limit'=>50]);
selectionCheck($page['selection']['included']===10&&$page['selection']['excluded']===90&&$page['selection']['total']===100&&count(array_filter($page['items'],fn($r)=>$r['included']))===10,'A bounded page and global summary distinguish ten selected items from one hundred discovered rows');
$addition->validateDraft($draft['draft'],$saved['version'],$pdo);$queued=$store->queue($sourceId,'import',$preview['plan']['token'],['draft'=>$draft['draft'],'version'=>$saved['version']]);$job=$drain($queued['id']);$map=selectionMap($pdo,$uuid);
$liveMaps=array_filter($map,fn($r)=>$r['kind']==='live');$categoryMaps=array_filter($map,fn($r)=>$r['kind']==='category_live');
selectionCheck(count($liveMaps)===10&&count($categoryMaps)===2&&!isset($map['live:11'],$map['category_live:8']),'Only selected items, required categories and ancestors acquire target rows and ownership mappings');
selectionCheck($job['state']==='succeeded'&&$job['progress']['done']===$job['progress']['total']&&$store->additionSelection($store->rawJob($job['id']))['included']===10,'A partially selected job advances through every bounded phase and reports terminal progress honestly');
$bouquet=(int)$map['bouquet:1']['target_id'];$members=json_decode($pdo->query('SELECT bouquet_channels FROM bouquets WHERE id='.$bouquet)->fetchColumn(),true);$selectedTargets=array_map(fn($id)=>(int)$map['live:'.$id]['target_id'],range(1,10));
selectionCheck($members===$selectedTargets,'The automatic bouquet contains only the selected content in source order');
$notified=[];foreach($notifications as[$ids,$series])$notified=[...$notified,...$ids];selectionCheck(!array_diff($notified,$selectedTargets)&&$artCalls===[],'Excluded content receives no cache notifications or artwork requests');

$first=(int)$map['live:1']['target_id'];$rowBefore=$pdo->query('SELECT * FROM streams WHERE id='.$first)->fetch(PDO::FETCH_ASSOC);$mappingBefore=$map['live:1'];$catalog[0]['name']='Changed but excluded';
$nextPreview=$drain($store->queue($sourceId,'preview')['id']);$nextDraft=$addition->draft($sourceId,$nextPreview['id'],$nextPreview['plan']['token']);$saved=$addition->save(['draft'=>$nextDraft['draft'],'version'=>1,'items'=>[['kind'=>'live','id'=>'1','settings'=>['include'=>false]]]]);$nextJob=$drain($store->queue($sourceId,'import',$nextPreview['plan']['token'],['draft'=>$nextDraft['draft'],'version'=>$saved['version']])['id']);
selectionCheck($pdo->query('SELECT * FROM streams WHERE id='.$first)->fetch(PDO::FETCH_ASSOC)===$rowBefore&&selectionMap($pdo,$uuid)['live:1']===$mappingBefore,'Excluding a previously imported item preserves its target and ownership row despite upstream changes');
selectionCheck(json_decode($pdo->query('SELECT bouquet_channels FROM bouquets WHERE id='.$bouquet)->fetchColumn(),true)===$members,'A later exclusion does not remove previously owned or unrelated bouquet members');

$zeroPreview=$drain($store->queue($sourceId,'preview')['id']);$zeroDraft=$addition->draft($sourceId,$zeroPreview['id'],$zeroPreview['plan']['token']);$clear=[];for($i=1;$i<=10;$i++)$clear[]=['kind'=>'live','id'=>(string)$i,'settings'=>null];$saved=$addition->save(['draft'=>$zeroDraft['draft'],'version'=>1,'defaults'=>['live'=>['include'=>false]],'items'=>$clear]);
$jobsBefore=(int)$store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn();$publishedBefore=$addition->exportSource($sourceId);$businessBefore=selectionBusiness($pdo);
try{$store->queue($sourceId,'import',$zeroPreview['plan']['token'],['draft'=>$zeroDraft['draft'],'version'=>$saved['version']]);throw new RuntimeException('EMPTY_SELECTION_ACCEPTED');}catch(RuntimeException $e){selectionCheck($e->getMessage()==='MIRROR_ADDITION_EMPTY','An all-excluded explicit Apply is rejected before publishing or queueing');}
selectionCheck((int)$store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$jobsBefore&&$addition->exportSource($sourceId)===$publishedBefore&&selectionBusiness($pdo)===$businessBefore,'Rejected empty selection leaves published defaults, job count and all target data unchanged');

$seriesSource=$store->save(['name'=>'Family selection','url'=>'https://fixture.example','username'=>'SELECT_SERIES','password'=>'FIXTURE','refresh_minutes'=>0,'content_types'=>['series']]);$seriesUuid=$store->source($seriesSource['id'])['uuid'];$seriesPreview=$drain($store->queue($seriesSource['id'],'preview')['id']);$seriesDraft=$addition->draft($seriesSource['id'],$seriesPreview['id'],$seriesPreview['plan']['token']);
$saved=$addition->save(['draft'=>$seriesDraft['draft'],'version'=>1,'defaults'=>['series'=>['include'=>false]],'items'=>[['kind'=>'series','id'=>'302','settings'=>['include'=>true]],['kind'=>'episode','id'=>'401','settings'=>['include'=>true]]]]);$episodes=$addition->items(['draft'=>$seriesDraft['draft'],'kind'=>'episode','limit'=>50]);
$blocked=array_values(array_filter($episodes['items'],fn($r)=>$r['id']==='401'))[0];$allowed=array_values(array_filter($episodes['items'],fn($r)=>$r['id']==='402'))[0];
selectionCheck($blocked['parent_excluded']===true&&$blocked['included']===false&&$allowed['included']===true,'An excluded series blocks its episodes even when a child is explicitly checked, while an included series inherits its episodes');
$familyJob=$drain($store->queue($seriesSource['id'],'import',$seriesPreview['plan']['token'],['draft'=>$seriesDraft['draft'],'version'=>$saved['version']])['id']);$familyMap=selectionMap($pdo,$seriesUuid);
selectionCheck(isset($familyMap['series:302'],$familyMap['episode:402'])&&!isset($familyMap['series:301'],$familyMap['episode:401']),'Family selection imports only valid included parents and episodes without orphan mappings');
selectionCheck(!array_filter($artCalls,fn($path)=>str_starts_with($path,'/tv/20'))&&in_array('/tv/21',$artCalls,true),'TMDB enrichment is requested only for included series and episodes');

// A provider may later remove every specifically selected ID. Automatic sync
// must complete as a no-op, retain existing items and never broaden to all.
$catalog=array_slice($catalog,10);$beforeNoop=selectionBusiness($pdo);$automatic=$drain($store->queue($sourceId,'sync')['id']);
selectionCheck($automatic['state']==='succeeded'&&$store->additionSelection($store->rawJob($automatic['id']))['included']===0&&selectionBusiness($pdo)===$beforeNoop,'A scheduled zero-match selection succeeds without writes, deletion or expanding the remaining provider catalog');

// A worker must scan skipped records independently of its bounded TMDB budget.
// Exercise real frozen options, mappings and artwork state across fresh workers.
$budgetSource=$store->save(['name'=>'Artwork work budgets','url'=>'https://fixture.example','username'=>'ARTWORK_BUDGET','password'=>'FIXTURE','refresh_minutes'=>0,'content_types'=>['movie']]);
$budgetPreview=$store->queue($budgetSource['id'],'preview');$budgetRaw=$store->rawJob($budgetPreview['id']);$budgetCategory=Normalizer::category('movie',['category_id'=>'1','category_name'=>'Artwork budget'],1);$store->record($budgetRaw['snapshot'],$budgetCategory);
$budgetRows=[];for($i=1;$i<=230;$i++){$item=Normalizer::item('movie',['stream_id'=>(string)$i,'name'=>'Budget movie '.$i,'category_id'=>'1','tmdb_id'=>1000+$i],$i);$store->record($budgetRaw['snapshot'],$item);$budgetRows[$i]=$item;}
$budgetCounts=['live'=>0,'movie'=>230,'series'=>0,'episode'=>0,'categories'=>1];$budgetToken=$store->planReady($budgetRaw,$budgetCounts);$budgetDraft=$addition->draft($budgetSource['id'],$budgetPreview['id'],$budgetToken);$budgetDecisions=[];
for($i=201;$i<=230;$i++)$budgetDecisions[]=['kind'=>'movie','id'=>(string)$i,'settings'=>['include'=>true]];
$budgetSaved=$addition->save(['draft'=>$budgetDraft['draft'],'version'=>1,'defaults'=>['movie'=>['include'=>false]],'items'=>$budgetDecisions]);$budgetJob=$store->queue($budgetSource['id'],'import',$budgetToken,['draft'=>$budgetDraft['draft'],'version'=>$budgetSaved['version']]);$budgetRaw=$store->rawJob($budgetJob['id']);
$store->prepareCategoryReview($budgetJob['id'],$pdo);$review=$store->categoryReview($budgetJob['id']);$store->approveCategories($budgetJob['id'],[],true,$review['token'],$pdo);
$budgetUuid=$store->source($budgetSource['id'])['uuid'];$budgetWriter=new Importer($pdo,$budgetUuid);$budgetClient=new Client($store->secret($store->source($budgetSource['id'])));$budgetWriter->upsert($budgetCategory,$budgetClient);$budgetTargets=[];
for($i=201;$i<=230;$i++){$options=$store->additionOptions($budgetRaw,'movie',(string)$i);$budgetTargets[]=$budgetWriter->upsert($budgetRows[$i],$budgetClient,[],[],$options);if($i<=205)$budgetWriter->artwork($budgetRows[$i],['state'=>'matched','tmdb_id'=>1000+$i,'poster'=>'https://image.tmdb.org/t/p/w500/cached.jpg'],[],$options);}
$artState=$pdo->prepare('SELECT artwork_state FROM catalog_mirror_items WHERE source_uuid=? AND kind="movie" AND external_id IN ("201","202","203","204","205")');$artState->execute([$budgetUuid]);$savedArtStates=$artState->fetchAll(PDO::FETCH_COLUMN);$freshBudgetWriter=new Importer($pdo,$budgetUuid);
selectionCheck(count($savedArtStates)===5&&!array_diff($savedArtStates,['matched'])&&!$freshBudgetWriter->needsArtwork($budgetRows[201]),'Matched artwork persists a scalar status and a fresh worker does not refetch it');
$budgetBouquet=$budgetWriter->bouquet('Artwork work budgets',['live'=>[],'movie'=>$budgetTargets,'series'=>[]]);$budgetCounts+=['bouquet_id'=>$budgetBouquet,'included'=>30,'excluded'=>200,'included_live'=>0,'included_movie'=>30,'included_series'=>0,'included_episode'=>0,'copied'=>30];
$store->additionPreflight($budgetRaw,$pdo);$budgetWriter->preflight($store,$budgetRaw['snapshot'],'Artwork work budgets',$budgetJob['id'],[]);
$budgetCounts['_preflight_complete']=true;$budgetCounts['_preflight_proxy_safe']=false;
$store->change($budgetJob['id'],['state'=>'queued','phase'=>'artwork','cursor'=>[],'done'=>0,'total'=>230,'counts'=>$budgetCounts]);$budgetCalls=[];
$budgetArtworks=static function()use(&$budgetCalls):TmdbArtwork{return new TmdbArtwork(static function(string $path)use(&$budgetCalls):?array{$budgetCalls[]=$path;if(!preg_match('~^/movie/([0-9]+)$~D',$path,$match))throw new RuntimeException('UNEXPECTED_ARTWORK_BUDGET_REQUEST');return ['id'=>(int)$match[1],'title'=>'Budget movie '.((int)$match[1]-1000),'poster_path'=>'/budget.jpg'];},['tmdb_api_key'=>'FIXTURE_NO_NETWORK']);};
$budgetTick=static function(int $max=20)use($state,$pdo,$clients,$budgetArtworks,$budgetJob):array{$fresh=new Store($state);(new Engine($fresh,$pdo,$clients,$budgetArtworks,static function():void{},static fn()=>false))->work(40.0,$max);$raw=$fresh->rawJob($budgetJob['id']);if($raw['state']==='failed')throw new RuntimeException('ARTWORK_BUDGET_JOB_FAILED_'.$raw['error']);return $raw;};
$scan=$budgetTick();$cursor=json_decode($scan['cursor'],true);
selectionCheck($scan['phase']==='artwork'&&$cursor===['kind'=>1,'offset'=>200]&&(int)$scan['done']===200&&$budgetCalls===[],'One artwork invocation advances exactly two hundred excluded records without spending a TMDB attempt');
$scan=$budgetTick();$cursor=json_decode($scan['cursor'],true);
if(!($scan['phase']==='artwork'&&$cursor===['kind'=>1,'offset'=>225]&&(int)$scan['done']===225&&count($budgetCalls)===20))echo json_encode(['artwork_budget_diagnostic'=>['phase'=>$scan['phase'],'cursor'=>$cursor,'done'=>(int)$scan['done'],'calls'=>count($budgetCalls),'paths'=>$budgetCalls,'first_selected_needs_art'=>array_map(static fn($i)=>$budgetWriter->needsArtwork($budgetRows[$i]),range(201,206))]]).PHP_EOL;
selectionCheck($scan['phase']==='artwork'&&$cursor===['kind'=>1,'offset'=>225]&&(int)$scan['done']===225&&count($budgetCalls)===20,'A fresh worker skips cached rows and stops before its twenty-first unresolved TMDB request');
$scan=$budgetTick();selectionCheck(count($budgetCalls)===25&&count(array_unique($budgetCalls))===25,'The next invocation resumes the remaining five titles without repeating any enrichment request');
$store->change($budgetJob['id'],['phase'=>'artwork','cursor'=>[],'done'=>0,'total'=>230]);$scan=$budgetTick(2);$cursor=json_decode($scan['cursor'],true);
selectionCheck($scan['phase']==='artwork'&&$cursor===['kind'=>1,'offset'=>20]&&count($budgetCalls)===25,'A smaller two-attempt worker also bounds skipped scanning to twenty records');
$store->change($budgetJob['id'],['phase'=>'artwork','cursor'=>['kind'=>1,'offset'=>200],'done'=>200,'total'=>230]);$scan=$budgetTick();
selectionCheck(count($budgetCalls)===25&&$scan['phase']==='final_cache','Already resolved selected titles advance to final cache without duplicate TMDB calls');
echo json_encode(['accepted'=>true,'selection_sql_checks'=>$checks,'private_socket_only'=>true,'production_touched'=>false,'ten_of_hundred'=>true,'excluded_existing_preserved'=>true]).PHP_EOL;
