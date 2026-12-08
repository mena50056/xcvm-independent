<?php
declare(strict_types=1);

$socket = (string) getenv('HORUS_CATALOG_TEST_SOCKET');
$database = (string) getenv('HORUS_CATALOG_TEST_DATABASE');
$directory = realpath(dirname($socket));
if ($database !== 'catalog_mirror_options_qa' || !$directory || dirname($directory) !== realpath(sys_get_temp_dir())
    || !preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D', basename($directory))
    || basename($socket) !== 'mysql.sock' || is_link($socket) || !file_exists($socket)) throw new RuntimeException('DISPOSABLE_SOURCE_OPTIONS_DATABASE_REQUIRED');
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\{Client, Store, Importer, TmdbArtwork, Engine, Normalizer, Selection};
$pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$checks = 0;
function optionCheck(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException($label); $checks++; echo 'PASS ' . $label . PHP_EOL; }
function optionReject(callable $operation, string $code, string $label): void {
    try { $operation(); } catch (RuntimeException $error) { optionCheck($error->getMessage() === $code, $label); return; }
    throw new RuntimeException('Expected rejection: ' . $label);
}
function optionMap(PDO $pdo, string $uuid): array {
    $query = $pdo->prepare('SELECT kind,external_id,target_id,content_hash,artwork_state,artwork_hash FROM catalog_mirror_items WHERE source_uuid=? ORDER BY kind,external_id');$query->execute([$uuid]);
    $out=[];foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $out[$row['kind'] . ':' . $row['external_id']] = $row;return $out;
}
function optionRow(PDO $pdo, string $table, int $id): array {
    $query=$pdo->prepare('SELECT * FROM `' . $table . '` WHERE id=?');$query->execute([$id]);return $query->fetch(PDO::FETCH_ASSOC);
}
function optionProtected(PDO $pdo): array {
    $out=[];foreach (['users','lines','settings','servers','streams_servers','signals','queue'] as $table) $out[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC)));return $out;
}

$state=$directory . '/source-options-state';$store=new Store($state);$calls=[];$artCalls=[];$reviews=[];
$marker='https://source-options-art.invalid/private.jpg';
$catalog=[
    'get_live_categories'=>[['category_id'=>'9','category_name'=>'Source Live'],['category_id'=>'2','category_name'=>'Source Sports']],
    'get_vod_categories'=>[['category_id'=>'4','category_name'=>'Source Cinema'],['category_id'=>'5','category_name'=>'Source Documentary']],
    'get_series_categories'=>[['category_id'=>'7','category_name'=>'Source Shows'],['category_id'=>'8','category_name'=>'Source Cartoons']],
    'get_live_streams'=>[['stream_id'=>'101','name'=>'Source News','category_id'=>'9','stream_icon'=>$marker],['stream_id'=>'102','name'=>'Source Sports','category_id'=>'2','stream_icon'=>$marker]],
    'get_vod_streams'=>[['stream_id'=>'201','name'=>'Source Movie','year'=>2020,'tmdb_id'=>10,'category_id'=>'4','stream_icon'=>$marker],['stream_id'=>'202','name'=>'Source Doc','year'=>2021,'tmdb_id'=>11,'category_id'=>'5','stream_icon'=>$marker]],
    'get_series'=>[['series_id'=>'301','name'=>'Source Show','year'=>2022,'tmdb_id'=>20,'category_id'=>'7','cover'=>$marker],['series_id'=>'302','name'=>'Source Cartoon','year'=>2023,'tmdb_id'=>21,'category_id'=>'8','cover'=>$marker]],
];
$episodes=['301'=>['episodes'=>[1=>[['id'=>'401','title'=>'Source Show S1E1','episode_num'=>1,'info'=>['movie_image'=>$marker]]]]], '302'=>['episodes'=>[1=>[['id'=>'402','title'=>'Source Cartoon S1E1','episode_num'=>1,'cover'=>$marker]]]]];
$clients=static function(array $credentials) use (&$calls,&$catalog,&$episodes): Client {
    return new Client($credentials,static function(string $action,array $parameters) use ($credentials,&$calls,&$catalog,&$episodes): array {
        $calls[]=['user'=>$credentials['username'],'action'=>$action,'parameters'=>$parameters];
        if ($action==='') return ['user_info'=>['auth'=>1,'status'=>'Active','allowed_output_formats'=>['ts']]];
        if ($action==='get_series_info') return $episodes[(string)$parameters['series_id']];
        return $catalog[$action];
    });
};
$tmdb=[
    '/movie/10'=>['id'=>10,'title'=>'Source Movie','release_date'=>'2020-01-01','poster_path'=>'/sourceMovie.jpg'],
    '/movie/11'=>['id'=>11,'title'=>'Source Doc','release_date'=>'2021-01-01','poster_path'=>'/sourceDoc.jpg'],
    '/tv/20'=>['id'=>20,'name'=>'Source Show','first_air_date'=>'2022-01-01','poster_path'=>'/sourceShow.jpg'],
    '/tv/21'=>['id'=>21,'name'=>'Source Cartoon','first_air_date'=>'2023-01-01','poster_path'=>'/sourceCartoon.jpg'],
    '/tv/20/season/1'=>['season_number'=>1,'episodes'=>[['id'=>2001,'season_number'=>1,'episode_number'=>1,'still_path'=>'/sourceEpisode.jpg']]],
    '/tv/21/season/1'=>['season_number'=>1,'episodes'=>[['id'=>2101,'season_number'=>1,'episode_number'=>1,'still_path'=>'/sourceCartoonEpisode.jpg']]],
];
$artworks=static function() use (&$tmdb,&$artCalls): TmdbArtwork {
    return new TmdbArtwork(static function(string $path,array $parameters) use (&$tmdb,&$artCalls): ?array {$artCalls[]=[$path,$parameters];return $tmdb[$path]??null;},['tmdb_api_key'=>'OPTIONS_FIXTURE_KEY']);
};
$drain=static function(string $jobId) use ($store,$pdo,$clients,$artworks,&$reviews): array {
    for ($tick=0;$tick<150;$tick++) {
        (new Engine($store,$pdo,$clients,$artworks,null,static fn(): bool=>false))->work(1.0,3);
        $job=$store->publicJob($store->rawJob($jobId));
        if ($job['state']==='awaiting_approval') {
            $review=$store->categoryReview($jobId,0,100);$reviews[$jobId]=$review;
            $decisions=[];foreach ($review['items'] as $item) if ($item['kind']==='live'&&$item['id']==='9'&&$item['status']==='pending') $decisions[]=['kind'=>'live','id'=>'9','name'=>'Approved Source Live'];
            $store->approveCategories($jobId,$decisions,true,$review['token'],$pdo);continue;
        }
        if ($job['state']==='failed') throw new RuntimeException('Source options job failed: '.$job['error']);
        if ($job['state']==='succeeded') return $job;
    }
    throw new RuntimeException('Source options fixture did not finish');
};
$rules=[['find'=>'Source ','replace'=>'AZ ','scope'=>'all'],['find'=>'Movie','replace'=>'Cinema','scope'=>'movie'],['find'=>'Show','replace'=>'Series','scope'=>'series'],['find'=>'Show ','replace'=>'Episode ','scope'=>'episode']];
$base=['name'=>'Source library','url'=>'https://fixture.example','username'=>'OPTIONS_ALL','password'=>'OPTIONS_PRIVATE','refresh_minutes'=>0,'name_rules'=>$rules];
$protected=optionProtected($pdo);
$options=Selection::options($clients(['url'=>'https://fixture.example','username'=>'CATEGORY_OPTIONS','password'=>'OPTIONS_PRIVATE']),['live','series']);
$optionCalls=array_column(array_filter($calls,static fn(array $call): bool=>$call['user']==='CATEGORY_OPTIONS'),'action');
optionCheck($optionCalls===['','get_live_categories','get_series_categories'],'Loading category choices authenticates and requests only the selected category endpoints');
optionCheck(optionProtected($pdo)===$protected&&(int)$store->db->query('SELECT COUNT(*) FROM sources')->fetchColumn()===0&&(int)$store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'Read-only category discovery creates no source configuration, job or business data');

$all=$store->save($base);$sourceId=$all['id'];$uuid=$store->source($sourceId)['uuid'];
optionCheck($all['name_rules']===$rules&&$all['content_types']===['live','movie','series']&&$all['category_filter']===['live'=>null,'movie'=>null,'series'=>null],'Old source defaults select every type and category while preserving ordered explicit rules');
$firstId=$store->queue($sourceId,'sync')['id'];$frozen=$store->rawJob($firstId);
optionReject(static fn()=>$store->save(array_merge($base,['id'=>$sourceId,'name_rules'=>[]])),'MIRROR_JOB_BUSY','An active job prevents configuration edits that could change its frozen options');
$done=$drain($firstId);$map=optionMap($pdo,$uuid);
optionCheck($done['counts']['live']===2&&$done['counts']['movie']===2&&$done['counts']['series']===2&&$done['counts']['episode']===2,'Default selection still imports every content kind and series episodes');
$id=static fn(string $key): int=>(int)$map[$key]['target_id'];
optionCheck(optionRow($pdo,'streams',$id('live:101'))['stream_display_name']==='AZ News'&&optionRow($pdo,'streams',$id('movie:201'))['stream_display_name']==='AZ Cinema'
    &&optionRow($pdo,'streams_series',$id('series:301'))['title']==='AZ Series'&&optionRow($pdo,'streams',$id('episode:401'))['stream_display_name']==='AZ Episode S1E1','Rules rewrite only the selected content display-name scopes');
optionCheck(optionRow($pdo,'streams_categories',$id('category_live:9'))['category_name']==='Approved Source Live'&&optionRow($pdo,'bouquets',$id('bouquet:1'))['bouquet_name']==='Source library','Content rules never rename approved category aliases or the source bouquet');
optionCheck(optionRow($pdo,'streams',$id('movie:201'))['stream_icon']==='https://image.tmdb.org/t/p/w500/sourceMovie.jpg'
    &&optionRow($pdo,'streams_series',$id('series:301'))['cover']==='https://image.tmdb.org/t/p/w500/sourceShow.jpg'
    &&optionRow($pdo,'streams',$id('episode:401'))['stream_icon']==='https://image.tmdb.org/t/p/w780/sourceEpisode.jpg','TMDB still matches original provider titles after local display names have changed');
optionCheck(json_decode(optionRow($pdo,'streams',$id('movie:201'))['movie_properties'],true)['name']==='AZ Cinema','Movie metadata exposes the same rewritten title as its display-name column');
optionCheck($store->recordById($frozen['snapshot'],'movie','201')['name']==='Source Movie'&&$map['movie:201']['content_hash']===Normalizer::hash($store->recordById($frozen['snapshot'],'movie','201')),'Normalized source names and identity hashes remain original rather than transformed');
optionCheck(optionRow($pdo,'streams',$id('live:101'))['stream_icon']===''&&!str_contains(Store::json($pdo->query('SELECT * FROM streams')->fetchAll(PDO::FETCH_ASSOC)),$marker)
    &&!str_contains(implode('',$store->db->query('SELECT data FROM records')->fetchAll(PDO::FETCH_COLUMN)),$marker),'Rules and category selection preserve empty live logos and discard all upstream artwork');
$watch=json_decode(optionRow($pdo,'streams',$id('live:101'))['stream_source'],true)[0];
optionCheck($watch==='https://fixture.example/live/OPTIONS_ALL/OPTIONS_PRIVATE/101.ts','Title changes never alter upstream credentials, source stream ID or playback URL');
$bouquetBefore=optionRow($pdo,'bouquets',$id('bouquet:1'));
$stableIds=array_map(static fn(array $row):int=>(int)$row['target_id'],$map);
$protectedTargets=[$id('live:101'),$id('movie:201'),$id('episode:401')];
foreach ($protectedTargets as $target) {
    $pdo->prepare('UPDATE streams SET direct_source=1,direct_proxy=1 WHERE id=?')->execute([$target]);
    $pdo->prepare('INSERT INTO streams_servers (stream_id,server_id,parent_id,pid,stream_status,on_demand,bitrate) VALUES (?,17,NULL,0,0,1,777)')->execute([$target]);
}
$protectedNodes=$pdo->query('SELECT * FROM streams_servers ORDER BY server_stream_id')->fetchAll(PDO::FETCH_ASSOC);
// These three node rows are deliberate fixture input, not importer output.
$protected['streams_servers']=optionProtected($pdo)['streams_servers'];
$again=$drain($store->queue($sourceId,'sync')['id']);
optionCheck($again['state']==='succeeded'&&array_map(static fn(array $row):int=>(int)$row['target_id'],optionMap($pdo,$uuid))===$stableIds&&optionRow($pdo,'streams',$id('live:101'))['stream_display_name']==='AZ News','Repeated synchronization reuses every target and never compounds rewritten titles');
optionCheck(count(array_filter($protectedTargets,static fn(int $target):bool=>(int)optionRow($pdo,'streams',$target)['direct_proxy']===1))===3
    &&$pdo->query('SELECT * FROM streams_servers ORDER BY server_stream_id')->fetchAll(PDO::FETCH_ASSOC)===$protectedNodes,'An unchanged sync preserves per-content proxy protection and the administrator-selected node rows');
$store->save(array_merge($base,['id'=>$sourceId,'url'=>'https://relay-source.fixture.example']));
$drain($store->queue($sourceId,'sync')['id']);
optionCheck(count(array_filter($protectedTargets,static function(int $target)use($pdo):bool{$row=optionRow($pdo,'streams',$target);return (int)$row['direct_proxy']===1&&(int)$row['direct_source']===1&&str_starts_with(json_decode($row['stream_source'],true)[0],'https://relay-source.fixture.example/');}))===3,'Changing an upstream source updates live, movie and episode links without disabling their local protection');
optionCheck(array_map(static fn(array $row):int=>(int)$row['target_id'],optionMap($pdo,$uuid))===$stableIds
    &&$pdo->query('SELECT * FROM streams_servers ORDER BY server_stream_id')->fetchAll(PDO::FETCH_ASSOC)===$protectedNodes,'Source changes preserve every target ID and relay node without creating duplicate assignments');
$store->save(array_merge($base,['id'=>$sourceId]));

$caseSources=[];
foreach ([['live'],['movie'],['series'],['live','movie']] as $types) {
    $user='ONLY_'.implode('_',$types);$source=$store->save(array_merge($base,['name'=>$user,'username'=>$user,'content_types'=>$types]));
    $caseSources[implode('+',$types)]=$source;
    $jobId=$store->queue($source['id'],'sync')['id'];$result=$drain($jobId);$actions=array_column(array_filter($calls,static fn(array $call):bool=>$call['user']===$user),'action');
    $expected=[''];foreach (['live'=>['get_live_categories','get_live_streams'],'movie'=>['get_vod_categories','get_vod_streams'],'series'=>['get_series_categories','get_series']] as $kind=>$pair) if(in_array($kind,$types,true))array_push($expected,...$pair);
    $actual=array_values(array_unique(array_filter($actions,static fn(string $action):bool=>$action!=='get_series_info')));sort($actual);sort($expected);
    optionCheck($actual===$expected,'Selected '.implode('+',$types).' only requests its own catalog and categories');
    optionCheck($result['counts']['live']===(in_array('live',$types,true)?2:0)&&$result['counts']['movie']===(in_array('movie',$types,true)?2:0)
        &&$result['counts']['series']===(in_array('series',$types,true)?2:0)&&$result['counts']['episode']===(in_array('series',$types,true)?2:0),'Selected '.implode('+',$types).' counts exclude every unselected kind');
    $reviewKinds=array_values(array_unique(array_column($reviews[$jobId]['items'],'kind')));sort($reviewKinds);$expectedKinds=$types;sort($expectedKinds);
    optionCheck($reviewKinds===$expectedKinds,'Category approval includes only selected '.implode('+',$types).' types');
    optionCheck(count(array_filter($actions,static fn(string $action):bool=>$action==='get_series_info'))===(in_array('series',$types,true)?2:0),'Episodes are fetched only when their series type is selected');
    $freshMap=optionMap($pdo,$store->source($source['id'])['uuid']);$freshContent=array_filter($freshMap,static fn(array $row):bool=>in_array($row['kind'],['live','movie','episode'],true));
    optionCheck(!array_filter($freshContent,static fn(array $row):bool=>(int)optionRow($pdo,'streams',(int)$row['target_id'])['direct_proxy']!==0),'New '.implode('+',$types).' content remains an unprotected redirect until the administrator explicitly changes it');
}
$movieSource=$caseSources['movie'];$movieUuid=$store->source($movieSource['id'])['uuid'];$movieMapBefore=optionMap($pdo,$movieUuid);$movieId=(int)$movieMapBefore['movie:201']['target_id'];$movieBefore=optionRow($pdo,'streams',$movieId);$artBefore=count($artCalls);
$store->save(['id'=>$movieSource['id'],'name'=>$movieSource['name'],'url'=>'https://fixture.example','username'=>'','password'=>'','refresh_minutes'=>0,'name_rules'=>[['find'=>'Source ','replace'=>'Customer ','scope'=>'all']]]);
$drain($store->queue($movieSource['id'],'sync')['id']);$movieAfter=optionRow($pdo,'streams',$movieId);$movieMapAfter=optionMap($pdo,$movieUuid);
optionCheck($movieAfter['stream_display_name']==='Customer Movie'&&json_decode($movieAfter['movie_properties'],true)['name']==='Customer Movie','Editing replacement rules updates already enriched movie metadata and display names together');
optionCheck($movieAfter['stream_icon']===$movieBefore['stream_icon']&&$movieMapAfter['movie:201']['content_hash']===$movieMapBefore['movie:201']['content_hash']&&$movieMapAfter['movie:201']['artwork_hash']===$movieMapBefore['movie:201']['artwork_hash']&&count($artCalls)===$artBefore,'Rule-only edits retain original identity hashes and matched TMDB artwork without refetching or clearing images');
$pdo->prepare('UPDATE streams SET direct_proxy=1 WHERE id=?')->execute([$movieId]);
$pdo->prepare('DELETE FROM streams WHERE id=?')->execute([$movieId]);
$drain($store->queue($movieSource['id'],'sync')['id']);$recreatedMap=optionMap($pdo,$movieUuid);$recreatedMovie=optionRow($pdo,'streams',(int)$recreatedMap['movie:201']['target_id']);
optionCheck((int)$recreatedMovie['id']!==$movieId&&(int)$recreatedMovie['direct_source']===1&&(int)$recreatedMovie['direct_proxy']===0
    &&count($recreatedMap)===count($movieMapBefore),'A deleted target recreated from ownership metadata uses fresh unprotected defaults without duplicate mappings');

// Narrow the original imported source. Existing excluded targets and bouquet
// membership must survive; only the selected category can receive new names.
$excludedLive=optionRow($pdo,'streams',$id('live:102'));$excludedMovie=optionRow($pdo,'streams',$id('movie:201'));$excludedSeries=optionRow($pdo,'streams_series',$id('series:301'));
$newRules=[['find'=>'Source ','replace'=>'Client ','scope'=>'all']];
$selection=['live'=>['9'],'movie'=>null,'series'=>null];
$edited=$store->save(array_merge($base,['id'=>$sourceId,'name_rules'=>$newRules,'content_types'=>['live'],'category_filter'=>$selection]));
optionCheck($edited['name_rules']===$newRules&&$edited['content_types']===['live']&&$edited['category_filter']===$selection,'Source edits persist the exact rules, selected content types and category IDs');
foreach (['name_rules','content_types','category_filter'] as $field) optionCheck($store->rawJob($firstId)[$field]===$frozen[$field],'A completed job keeps its frozen '.$field.' after later source edits');
$catalog['get_live_streams'][0]['name']='Source News Updated';$catalog['get_live_streams'][]=['stream_id'=>'999','name'=>'Excluded newly added channel','category_id'=>'2'];
$catalog['get_live_streams'][]=['stream_id'=>'998','name'=>str_repeat('X',600),'category_id'=>'2'];
$scopedId=$store->queue($sourceId,'sync')['id'];$scoped=$drain($scopedId);
optionCheck($scoped['counts']['live']===1&&$scoped['counts']['movie']===0&&$scoped['counts']['series']===0&&$scoped['counts']['episode']===0,'A single selected category limits content counts before import');
optionCheck(!isset(optionMap($pdo,$uuid)['live:998']),'An excluded category is filtered before validating its unrelated malformed title');
array_pop($catalog['get_live_streams']);
optionCheck(optionRow($pdo,'streams',$id('live:101'))['stream_display_name']==='Client News Updated'&&optionRow($pdo,'streams',$id('live:102'))===$excludedLive
    &&optionRow($pdo,'streams',$id('movie:201'))===$excludedMovie&&optionRow($pdo,'streams_series',$id('series:301'))===$excludedSeries,'Narrowing types and categories leaves every excluded existing row intact');
$currentMap=optionMap($pdo,$uuid);
optionCheck(!isset($currentMap['live:999']),'New content outside the selected categories is never imported');
$bouquetAfter=optionRow($pdo,'bouquets',$id('bouquet:1'));
optionCheck($bouquetAfter['bouquet_channels']===$bouquetBefore['bouquet_channels']&&$bouquetAfter['bouquet_movies']===$bouquetBefore['bouquet_movies']&&$bouquetAfter['bouquet_series']===$bouquetBefore['bouquet_series'],'Narrowing scope preserves excluded channel, movie and series bouquet members in their existing order');
$preserved=$store->save(['id'=>$sourceId,'name'=>'Source library','url'=>'https://fixture.example','username'=>'','password'=>'','refresh_minutes'=>0]);
optionCheck($preserved['name_rules']===$newRules&&$preserved['content_types']===['live']&&$preserved['category_filter']===$selection,'Older edit forms that omit the new options preserve the stored selection and rules');

// A selected episode lives in streams, while its series lives in streams_series.
// Give each an extra existing membership outside the chosen source scope; a
// scoped refresh must retain both independently across repeated syncs.
$seriesSource=$caseSources['series'];$seriesUuid=$store->source($seriesSource['id'])['uuid'];$seriesMap=optionMap($pdo,$seriesUuid);$seriesStable=array_map(static fn(array $row):int=>(int)$row['target_id'],$seriesMap);
$seriesTarget=(int)$seriesMap['series:301']['target_id'];$episodeTarget=(int)$seriesMap['episode:401']['target_id'];$extraCategories=[(int)$seriesMap['category_series:7']['target_id'],(int)$seriesMap['category_series:8']['target_id']];
foreach ([['streams_series',$seriesTarget],['streams',$episodeTarget]] as [$table,$target]) {$q=$pdo->prepare('UPDATE `'.$table.'` SET category_id=? WHERE id=?');$q->execute([Store::json($extraCategories),$target]);}
$excludedShow=optionRow($pdo,'streams_series',(int)$seriesMap['series:302']['target_id']);$excludedEpisode=optionRow($pdo,'streams',(int)$seriesMap['episode:402']['target_id']);$seriesBouquet=optionRow($pdo,'bouquets',(int)$seriesMap['bouquet:1']['target_id']);
$store->save(['id'=>$seriesSource['id'],'name'=>$seriesSource['name'],'url'=>'https://fixture.example','username'=>'','password'=>'','refresh_minutes'=>0,'category_filter'=>['live'=>[],'movie'=>[],'series'=>['7']]]);
for ($repeat=0;$repeat<2;$repeat++) {$scopedSeries=$drain($store->queue($seriesSource['id'],'sync')['id']);optionCheck($scopedSeries['counts']['series']===1&&$scopedSeries['counts']['episode']===1,'Scoped series refresh '.($repeat+1).' imports only the selected parent and its episode');}
optionCheck(json_decode(optionRow($pdo,'streams_series',$seriesTarget)['category_id'],true)===$extraCategories&&json_decode(optionRow($pdo,'streams',$episodeTarget)['category_id'],true)===$extraCategories,'Scoped series and episode refreshes each preserve their own excluded category memberships');
optionCheck(optionRow($pdo,'streams_series',(int)$seriesMap['series:302']['target_id'])===$excludedShow&&optionRow($pdo,'streams',(int)$seriesMap['episode:402']['target_id'])===$excludedEpisode,'Repeated scoped series refreshes leave excluded shows and episodes unchanged');
optionCheck(optionRow($pdo,'bouquets',(int)$seriesMap['bouquet:1']['target_id'])['bouquet_series']===$seriesBouquet['bouquet_series']&&array_map(static fn(array $row):int=>(int)$row['target_id'],optionMap($pdo,$seriesUuid))===$seriesStable,'Repeated scoped series refreshes preserve excluded bouquet members, source order and every target ID');

$mixed=$store->save(array_merge($base,['name'=>'Mixed category selection','username'=>'MIXED_CATEGORIES','content_types'=>['live','movie'],'category_filter'=>['live'=>['2'],'movie'=>['4'],'series'=>[]]]));
$mixedId=$store->queue($mixed['id'],'sync')['id'];$mixedJob=$drain($mixedId);$mixedUuid=$store->source($mixed['id'])['uuid'];$mixedMap=optionMap($pdo,$mixedUuid);
optionCheck($mixedJob['counts']['live']===2&&$mixedJob['counts']['movie']===1&&$mixedJob['counts']['series']===0&&$mixedJob['counts']['categories']===2,'Mixed category selection filters each content type before category approval and import');
optionCheck(!isset($mixedMap['live:101'])&&!isset($mixedMap['movie:202'])&&!isset($mixedMap['series:301']),'Category filtering never expands to unrelated source IDs');
$series=$store->save(array_merge($base,['name'=>'Selected series category','username'=>'ONE_SERIES_CATEGORY','content_types'=>['series'],'category_filter'=>['live'=>[],'movie'=>[],'series'=>['7']]]));
$seriesId=$store->queue($series['id'],'sync')['id'];$seriesJob=$drain($seriesId);$seriesActions=array_values(array_filter($calls,static fn(array $call):bool=>$call['user']==='ONE_SERIES_CATEGORY'&&$call['action']==='get_series_info'));
optionCheck($seriesJob['counts']['series']===1&&$seriesJob['counts']['episode']===1&&count($seriesActions)===1&&(string)$seriesActions[0]['parameters']['series_id']==='301','Series-category selection fetches episodes only for selected parent series');
$ordered=$store->save(array_merge($base,['name'=>'Reverse category selection','username'=>'REVERSE_CATEGORY_ORDER','content_types'=>['live'],'category_filter'=>['live'=>['2','9'],'movie'=>[],'series'=>[]]]));
$drain($store->queue($ordered['id'],'sync')['id']);$orderedMap=optionMap($pdo,$store->source($ordered['id'])['uuid']);$orderedBouquet=optionRow($pdo,'bouquets',(int)$orderedMap['bouquet:1']['target_id']);
optionCheck(json_decode($orderedBouquet['bouquet_channels'],true)===[(int)$orderedMap['live:101']['target_id'],(int)$orderedMap['live:102']['target_id'],(int)$orderedMap['live:999']['target_id']], 'The order of selected category IDs never overrides the original source content order');

$unknown=$store->save(array_merge($base,['name'=>'Missing selected category','username'=>'UNKNOWN_CATEGORY','content_types'=>['live'],'category_filter'=>['live'=>['999999'],'movie'=>[],'series'=>[]]]));
$unknownId=$store->queue($unknown['id'],'sync')['id'];$unknownJob=$drain($unknownId);$unknownMap=optionMap($pdo,$store->source($unknown['id'])['uuid']);
optionCheck($unknownJob['counts']['live']===0&&!array_filter(array_keys($unknownMap),static fn(string $key):bool=>str_starts_with($key,'live:')),'A disappeared or unknown selected category produces no channels and never falls back to all');

// Exercise the real installed column cap rather than only the generic 255-char
// title limit. This temporary schema change is confined to this guarded QA DB.
$titleColumn=$pdo->query("SHOW FULL COLUMNS FROM streams_series WHERE Field='title'")->fetch(PDO::FETCH_ASSOC);
$suffix=' COLLATE '.$titleColumn['Collation'].($titleColumn['Null']==='YES'?' NULL':' NOT NULL').($titleColumn['Default']===null?' DEFAULT NULL':' DEFAULT '.$pdo->quote($titleColumn['Default']));
$shortSource=$store->save(array_merge($base,['name'=>'Narrow target schema','username'=>'NARROW_TARGET','name_rules'=>[],'content_types'=>['series'],'category_filter'=>['live'=>[],'movie'=>[],'series'=>['7']]]));
$catalog['get_series'][0]['name']=str_repeat('Y',255);$beforeNarrow=[];foreach (['streams_categories','streams_series','streams','streams_episodes','bouquets','catalog_mirror_items'] as $table)$beforeNarrow[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY '.($table==='catalog_mirror_items'?'source_uuid,kind,external_id':'id'))->fetchAll(PDO::FETCH_ASSOC)));
try {
    $pdo->exec('ALTER TABLE streams_series MODIFY title VARCHAR(254)'.$suffix);$narrowJob=$store->queue($shortSource['id'],'sync')['id'];
    for ($tick=0;$tick<100;$tick++) {
        (new Engine($store,$pdo,$clients,$artworks,null,static fn():bool=>false))->work(1.0,3);$narrow=$store->publicJob($store->rawJob($narrowJob));
        if ($narrow['state']==='awaiting_approval') {$review=$store->categoryReview($narrowJob,0,100);$store->approveCategories($narrowJob,[],true,$review['token'],$pdo);}
        if (in_array($narrow['state'],['failed','succeeded'],true))break;
    }
    optionCheck($narrow['state']==='failed'&&$narrow['error']==='MIRROR_TARGET_TEXT_LIMIT','A custom target VARCHAR limit is checked before any category or content write');
    $afterNarrow=[];foreach (array_keys($beforeNarrow) as $table)$afterNarrow[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY '.($table==='catalog_mirror_items'?'source_uuid,kind,external_id':'id'))->fetchAll(PDO::FETCH_ASSOC)));
    optionCheck($afterNarrow===$beforeNarrow,'Rejected target-width preflight preserves every business row, ownership map and bouquet');
} finally {$pdo->exec('ALTER TABLE streams_series MODIFY title '.$titleColumn['Type'].$suffix);$catalog['get_series'][0]['name']='Source Show';}

$recovery=$store->exportRecovery();$copy=$directory.'/source-options-recovery';mkdir($copy,0700);copy($state.'/source.key',$copy.'/source.key');file_put_contents($copy.'/sources.recovery.json',$recovery);
$restored=new Store($copy);$restoredSource=$restored->source($sourceId);
optionCheck($restoredSource['uuid']===$uuid&&json_decode($restoredSource['name_rules'],true)===$newRules&&json_decode($restoredSource['content_types'],true)===['live']&&json_decode($restoredSource['category_filter'],true)===$selection,'Source-only recovery preserves option values and ownership identity without replaying jobs');
optionCheck($restoredSource['last_synced']===null&&$restored->next()===null,'Restoring title and category options never automatically starts a new import');
optionCheck(optionProtected($pdo)===$protected,'Source selection and replacement never rewrite accounts, server settings, signals or task data');
echo json_encode(['source_option_checks'=>$checks,'private_socket_only'=>true,'production_touched'=>false,'original_tmdb_titles_verified'=>true,'excluded_members_preserved'=>true]).PHP_EOL;
