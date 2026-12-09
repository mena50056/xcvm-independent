<?php
declare(strict_types=1);
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\ImportOptions;

$checks = 0;
function importOptionCheck(bool $ok, string $label): void {
    global $checks; if (!$ok) throw new RuntimeException($label); $checks++; echo 'PASS ' . $label . PHP_EOL;
}
function importOptionReject(callable $run, string $code, string $label): void {
    try { $run(); } catch (RuntimeException $error) { importOptionCheck($error->getMessage() === $code, $label); return; }
    throw new RuntimeException('Expected rejection: ' . $label);
}
$schema = ImportOptions::describe()['kinds'];
importOptionCheck(array_keys($schema) === ['live','movie','series','episode'], 'The editor describes every supported content kind in stable order');
foreach ($schema as $kind => $description) {
    $keys = array_column($description['fields'], 'key');
    importOptionCheck(count($keys) === count(array_unique($keys)) && ImportOptions::normalize($kind, []) === [], 'Sparse legacy ' . $kind . ' profiles do not invent local settings');
    foreach (['id','type','stream_source','source_url','order','position','stream_icon','cover','backdrop_path'] as $forbidden)
        importOptionCheck(!in_array($forbidden, $keys, true), $kind . ' never exposes managed identity, order, origin or image field ' . $forbidden);
}
foreach ([['live','stream_source'],['movie','id'],['episode','type'],['series','cover'],['movie','order']] as [$kind,$field])
    importOptionReject(static fn()=>ImportOptions::normalize($kind,[$field=>'forged'],true),'MIRROR_ADDITION_FIELD','Reject arbitrary SQL or provider-owned field ' . $field);
importOptionReject(static fn()=>ImportOptions::normalize('movie',['name'=>'Client movie']),'MIRROR_ADDITION_FIELD','Names cannot be applied accidentally as a library-wide default');
importOptionReject(static fn()=>ImportOptions::normalize('movie',['tmdb_id'=>99]),'MIRROR_ADDITION_FIELD','TMDB identity is item-only');
foreach([['episode','bouquet_mode','append'],['episode','bouquet_ids',[1]],['movie','movie_symlink',true]] as [$kind,$key,$value])
    importOptionReject(static fn()=>ImportOptions::normalize($kind,[$key=>$value],true),'MIRROR_ADDITION_FIELD','Unavailable addition operation is rejected rather than silently ignored: '.$key);
$metadata = ImportOptions::normalize('movie',['name'=>'فيلم العميل','rating'=>'7.25','tmdb_id'=>'42','year'=>'2024'],true);
importOptionCheck($metadata === ['name'=>'فيلم العميل','rating'=>7.25,'tmdb_id'=>42,'year'=>2024], 'Item metadata is typed without losing Arabic or decimal ratings');
foreach ([['name'=>' '],['name'=>str_repeat('ع',256)],['rating'=>INF],['rating'=>11],['rating'=>'7oops'],['read_native'=>2],['epg_id'=>true],['notes'=>"bad\0value"]] as $bad) {
    $kind=array_key_exists('rating',$bad)?'movie':'live';
    importOptionReject(static fn()=>ImportOptions::normalize($kind, $bad, true),'MIRROR_ADDITION_INVALID','Malformed values cannot enter an addition profile');
}
foreach ([['servers'=>[['id'=>1,'parent_id'=>1]]],['servers'=>[['id'=>1,'parent_id'=>2],['id'=>2,'parent_id'=>1]]],['servers'=>[['id'=>1],['id'=>1]]],['servers'=>[['id'=>1,'unexpected'=>true]]]] as $bad)
    importOptionReject(static fn()=>ImportOptions::normalize('live',$bad),'MIRROR_ADDITION_SERVER_INVALID','Malformed or cyclic relay topology is rejected');
foreach ([['category_ids'=>[1,1]],['bouquet_ids'=>[0]],['auto_restart'=>['days'=>['Monday','Monday'],'at'=>'01:00']],['auto_restart'=>['days'=>['Monday'],'at'=>'25:00']]] as $bad)
    importOptionReject(static fn()=>ImportOptions::normalize('live',$bad),'MIRROR_ADDITION_INVALID','Routing IDs and restart schedules reject ambiguous input');
$defaults=['mode'=>'relay','servers'=>[['id'=>1,'parent_id'=>0,'on_demand'=>false]],'read_native'=>true,'notes'=>'default'];
$override=['read_native'=>false,'notes'=>'','servers'=>[['id'=>2,'parent_id'=>0,'on_demand'=>true]]];
$effective=ImportOptions::effective($defaults,$override);
importOptionCheck($effective['read_native'] === false && $effective['notes'] === '' && $effective['servers'] === $override['servers'] && $effective['mode'] === 'relay', 'Explicit false, empty and replacement-server values override defaults instead of being treated as inheritance');
importOptionCheck($defaults['read_native'] === true && $defaults['servers'][0]['id'] === 1 && count($override) === 3, 'Resolving an item does not mutate source defaults or its override');
$direct=ImportOptions::effective($defaults+['user_agent'=>'PRIVATE_UA'],['mode'=>'direct']);
importOptionCheck($direct===['mode'=>'direct','notes'=>'default'],'An explicit Direct item mode removes inherited relay nodes, processing and fetch options');
$contradictory=ImportOptions::effective($defaults,['mode'=>'direct','servers'=>$defaults['servers']]);
importOptionCheck(isset($contradictory['servers']),'Explicit contradictory item settings remain visible for authoritative validation');
importOptionCheck(ImportOptions::effective(['category_mode'=>'append','category_ids'=>[1]],['category_mode'=>'source'])===['category_mode'=>'source'],'Returning a route to Source drops only inherited target IDs');
$columns=ImportOptions::columns('movie',$metadata+['mode'=>'protected']);
importOptionCheck($columns['fields']['direct_source'] === 1 && $columns['fields']['direct_proxy'] === 1 && $columns['fields']['stream_display_name'] === 'فيلم العميل'
    && $columns['properties']['name'] === 'فيلم العميل' && $columns['properties']['rating'] === 7.25, 'Protected movie metadata maps to the real SQL fields and consistent movie properties');
$columns=ImportOptions::columns('live',['mode'=>'relay','user_agent'=>'PRIVATE_UA','cookie'=>'PRIVATE_COOKIE','headers'=>"X-Fixture: PRIVATE_HEADER\r\n",'skip_ffprobe'=>true,'max_height'=>1080,'transcode_profile_id'=>4]);
importOptionCheck($columns['fields']['direct_source'] === 0 && $columns['fields']['direct_proxy'] === 0 && $columns['fields']['enable_transcode'] === 1
    && $columns['options'] === [1=>'PRIVATE_UA',17=>'PRIVATE_COOKIE',19=>"X-Fixture: PRIVATE_HEADER\r\n",21=>'1',22=>'1080'], 'Relay fields and source options use their actual runtime columns and argument IDs');
$secretProfile=['mode'=>'relay','user_agent'=>'PRIVATE_UA','http_proxy'=>'http://PRIVATE_PROXY','cookie'=>'PRIVATE_COOKIE','headers'=>'PRIVATE_HEADER','custom_ffmpeg'=>'PRIVATE_FFMPEG','external_push'=>[1=>['rtmp://PRIVATE_PUSH/live']]];
$redacted=ImportOptions::redact($secretProfile);
importOptionCheck(!str_contains(json_encode($redacted),'PRIVATE_') && $redacted['mode'] === 'relay' && count(array_filter(ImportOptions::secretStatus($secretProfile))) === 6,
    'Every sensitive source option is masked while presence indicators remain available');
importOptionCheck(ImportOptions::secretStatus(['cookie'=>'','external_push'=>[]]) === ['cookie'=>false,'external_push'=>false], 'Explicitly empty secrets are distinguishable from retained nonempty values');
echo json_encode(['accepted'=>true,'addition_option_checks'=>$checks,'mysql_used'=>false,'network_used'=>false,'production_touched'=>false]) . PHP_EOL;
