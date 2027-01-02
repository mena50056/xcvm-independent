<?php
declare(strict_types=1);

namespace XcVm\Core\Config {
    final class DomainResolver { public static function resolve(int $server): string { return 'https://play.example/'; } }
}
namespace XcVm\Core\Util {
    final class ImageUtils { public static function validateURL(mixed $value): string { return is_string($value) ? $value : ''; } }
}
namespace XcVm\Domain\Stream {
    final class StreamSorter {
        public static function formatTitle(mixed $title, mixed $year): string { return (string) $title; }
        public static function sortChannels(array $ids, array $user): array { return array_reverse($ids); }
        public static function sortSeries(array $ids, array $user): array { return array_reverse($ids); }
    }
    final class CategoryService { public static function getFromDatabase(): array { return []; } }
    final class CategoryTemplateService { public static function getCustomCategoryConfig(mixed $custom, string $type): array { return ['hide_ids'=>[], 'renamed'=>[]]; } }
}
namespace XcVm\Domain\Bouquet { final class ResellerBouquetPolicy { public static function hasCustomOrder(array $user): bool { return false; } } }
namespace XcVm\Infrastructure\Database { trait DatabaseAware { private static function db(): object { return $GLOBALS['db']; } } }
namespace {
require dirname(__DIR__) . '/panel/src/Domain/External/CatalogMirrorOrder.php';
require dirname(__DIR__) . '/panel/src/Domain/Stream/PlaylistGenerator.php';
require dirname(__DIR__) . '/panel/src/Public/Controllers/Api/PlayerApiController.php';
use XcVm\Domain\External\CatalogMirrorOrder as Order;
use XcVm\Domain\Stream\PlaylistGenerator;
use XcVm\Public\Controllers\Api\PlayerApiController;

if (!function_exists('igbinary_serialize')) { function igbinary_serialize(mixed $value): string { return serialize($value); } }
if (!function_exists('igbinary_unserialize')) { function igbinary_unserialize(string $value): mixed { return unserialize($value); } }
$checks = [];
function check(bool $condition, string $label): void { global $checks; if (!$condition) throw new RuntimeException($label); $checks[] = $label; }
final class OrderPDO extends PDO {
    public array $batches = [];
    public function __construct() { parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); }
    public function prepare(string $query, array $options = []): PDOStatement|false { if (str_contains($query, 'catalog_mirror_items')) $this->batches[] = substr_count($query, '?'); return parent::prepare($query, $options); }
}
function database(): OrderPDO {
    $pdo = new OrderPDO();
    $pdo->exec('CREATE TABLE streams(id INTEGER PRIMARY KEY,series_no INTEGER); CREATE TABLE streams_series(id INTEGER PRIMARY KEY); CREATE TABLE catalog_mirror_items(source_uuid TEXT,kind TEXT,target_table TEXT,target_id INTEGER,position INTEGER)');
    return $pdo;
}
function own(PDO $pdo, int $id, int $series, int $position, string $uuid = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): void {
    $pdo->prepare('INSERT INTO streams VALUES(?,?)')->execute([$id,$series]);
    $pdo->prepare('INSERT INTO catalog_mirror_items VALUES(?,\'episode\',\'streams\',?,?)')->execute([$uuid,$id,$position]);
}
$pdo = database();
foreach ([[111,10,3],[121,10,2],[131,10,1],[201,20,2],[202,20,1]] as [$id,$series,$position]) own($pdo,$id,$series,$position);
foreach (['movie'=>[301=>2,302=>1],'live'=>[401=>2,402=>1]] as $kind=>$items) foreach($items as $id=>$position){
    $pdo->prepare('INSERT INTO streams VALUES(?,0)')->execute([$id]);
    $pdo->prepare('INSERT INTO catalog_mirror_items VALUES(?,?,\'streams\',?,?)')->execute([str_repeat('a',32),$kind,$id,$position]);
}
foreach ([20=>1,10=>2] as $id=>$position){$pdo->prepare('INSERT INTO streams_series VALUES(?)')->execute([$id]);$pdo->prepare('INSERT INTO catalog_mirror_items VALUES(?,\'series\',\'streams_series\',?,?)')->execute([str_repeat('a',32),$id,$position]);}
$row = static fn(int $id): array => ['stream_id'=>$id];
$input = [$row(111),$row(121),$row(999),$row(131)];
check(array_column(Order::rows($input,$pdo),'stream_id') === [131,121,999,111], 'Owned episode order changes inside its slots; a manual episode stays in place');
check(Order::ids([201,111,202,121,131],$pdo) === [202,131,201,121,111], 'Different local series retain their original bouquet slots');
check(Order::rows(['first'=>$row(111),'manual'=>$row(999),'last'=>$row(131)],$pdo) === ['last'=>$row(131),'manual'=>$row(999),'first'=>$row(111)], 'Keyed rows retain their key/value identity while manual keys remain fixed');
$seasons = [1=>[$row(111)],2=>[$row(121),$row(131)]];
$ordered = Order::grouped($seasons,$pdo);
check(array_keys($ordered) === [2,1] && array_column($ordered[2],'stream_id') === [131,121], 'Owned seasons and episodes follow source positions rather than numeric season or episode order');
$mixed = [1=>[$row(111),$row(999)],2=>[$row(121),$row(131)]];
$mixedOrder = Order::grouped($mixed,$pdo);
check(array_keys($mixedOrder) === [1,2] && $mixedOrder[1][1] === $row(999), 'A mixed manual season and its manual episode slot stay unchanged');
$fixed = Order::grouped([1=>[$row(111)],9=>[$row(999)],2=>[$row(121),$row(131)]],$pdo);
check(array_keys($fixed) === [2,9,1] && $fixed[9] === [$row(999)], 'Unowned season slots do not move when owned seasons change order');
$all = Order::collections([20=>[1=>[$row(201),$row(202)]],10=>$seasons],$pdo);
check(array_keys($all) === [20,10] && array_column($all[20][1],'stream_id') === [202,201], 'Bulk cache ordering preserves outer series order');
check(Order::playlist([111,201,999,121,202,131],[202,201,131,121,111],$pdo) === [202,201,999,131,121,111], 'A generic playlist sorter cannot override the prepared source episode order or move manual slots');
$catalog=[['stream_id'=>301,'num'=>1],['stream_id'=>999,'num'=>2],['stream_id'=>302,'num'=>3]];
check(Order::catalog($catalog,'movie','stream_id',$pdo)===[['stream_id'=>302,'num'=>1],['stream_id'=>999,'num'=>2],['stream_id'=>301,'num'=>3]], 'Movie source order overrides newest defaults while display numbers follow their unchanged output slots');
check(Order::catalog([['series_id'=>10],['series_id'=>20]],'series','series_id',$pdo)===[['series_id'=>20],['series_id'=>10]], 'Series source order is independent of generated IDs and newest-first settings');
check(Order::seriesIds(['10',999,301,20,302],$pdo)===[20,999,301,'10',302], 'Series ID paging restores source positions while preserving manual slots, value types and unrelated movie order');
check(Order::ids([301,401,302,402],$pdo)===[302,402,301,401], 'Live and movie groups keep source order without crossing type slots');
$absent = new OrderPDO();
check(Order::rows($input,$absent) === $input && Order::grouped($seasons,$absent) === $seasons, 'Installations without a mapping table preserve their original output exactly');
$unowned = [7=>[['stream_id'=>888]],3=>[['stream_id'=>999]]];
check(Order::grouped($unowned,$pdo) === $unowned, 'Unimported series keep their season keys and original byte/order shape');
$bulk = database();
for ($id=1;$id<=1001;$id++) own($bulk,$id,1,1002-$id);
$bulk->batches=[];
check(Order::ids(range(1,1001),$bulk) === range(1001,1), 'Large source order remains exact across database read batches');
check($bulk->batches === [500,500,1], 'Ordering uses bounded batch reads, never a query for each episode');

final class OrderFixtureDB {
    public array $rows = [];
    public array $seriesOrder = [20,10];
    public function __construct(public PDO $dbh, public array $episodes, public array $series, public array $streams) {}
    public function query(string $sql, mixed ...$values): bool {
        if (str_contains($sql,'FROM `output_formats`')) $this->rows=[['output_ext'=>'ts']];
        elseif (str_contains($sql,'FROM `output_devices`')) $this->rows=[['device_key'=>'m3u','device_filename'=>'order.m3u','device_header'=>'#EXTM3U','device_conf'=>"#EXTINF:-1,{CHANNEL_NAME}\n{URL}",'device_footer'=>'']];
        elseif (str_contains($sql,'FROM `streams_series`')) {
            $this->rows=str_contains($sql,'WHERE `id` = ?')?[$this->series[$values[0]]]:array_values($this->series);
            if(str_contains($sql,'ORDER BY `last_modified_stream`'))$this->rows=array_reverse($this->rows);
        } elseif (str_contains($sql,'FROM `streams_episodes`')) {
            $rows=$this->episodes;
            if (str_contains($sql,'WHERE t1.series_id = ?')) $rows=array_values(array_filter($rows,static fn($r)=>$r['series_id']===$values[0]));
            elseif (str_contains($sql,'ORDER BY FIELD(series_id')) usort($rows,fn($a,$b)=>(array_search($a['series_id'],$this->seriesOrder,true)<=>array_search($b['series_id'],$this->seriesOrder,true))?:($a['season_num']<=>$b['season_num'])?:($a['episode_num']<=>$b['episode_num']));
            $this->rows=$rows;
        } elseif (str_contains($sql,'FROM `streams` t1')) {
            if (!preg_match('/FIELD\(`t1`\.`id`,([0-9,]+)\)/',$sql,$match)&&!preg_match('/`t1`\.`id` IN \(([0-9,]+)\)/',$sql,$match)) throw new RuntimeException('UNEXPECTED_STREAM_FIXTURE_SQL');
            $this->rows=[];foreach(explode(',',$match[1]) as $id)$this->rows[]=$this->streams[(int)$id];
        } else throw new RuntimeException('UNEXPECTED_ORDER_FIXTURE_SQL');
        return true;
    }
    public function get_rows(bool $clean=false, ?string $key=null, bool $unique=true): array {
        if ($key===null) return $this->rows;
        $out=[];foreach($this->rows as $row){if($unique)$out[$row[$key]]=$row;else $out[$row[$key]][]=$row;}return $out;
    }
    public function get_row(): array { return $this->rows[0]??[]; }
    public function get_col(): mixed { return array_values($this->rows[0]??[])[0]??null; }
    public function num_rows(): int { return count($this->rows); }
}

$directory = sys_get_temp_dir().'/catalog-mirror-order-'.bin2hex(random_bytes(6));
mkdir($directory,0700);mkdir($directory.'/streams',0700);mkdir($directory.'/series',0700);mkdir($directory.'/playlists',0700);
define('STREAMS_TMP_PATH',$directory.'/streams/');define('SERIES_TMP_PATH',$directory.'/series/');define('PLAYLIST_PATH',$directory.'/playlists/');define('SERVER_ID',1);define('XC_VM_VERSION','test');
$seriesDefaults=['cover'=>'','category_id'=>'[1]','year'=>2020,'plot'=>'','cast'=>'','director'=>'','genre'=>'','release_date'=>'','rating'=>0,'seasons'=>'[]','backdrop_path'=>'[]','youtube_trailer'=>'','episode_run_time'=>0,'last_modified'=>123];
$series = [20=>['id'=>20,'title'=>'First bouquet series']+$seriesDefaults,10=>['id'=>10,'title'=>'Second bouquet series']+$seriesDefaults];
$streams=[];$episodes=[];
foreach ([[111,10,1,1],[121,10,2,1],[131,10,2,2],[201,20,1,1],[202,20,1,2]] as [$id,$seriesId,$season,$episode]) {
    $streams[$id]=['id'=>$id,'stream_id'=>$id,'series_id'=>$seriesId,'series_no'=>$seriesId,'season_num'=>$season,'episode_num'=>$episode,'stream_display_name'=>'Episode '.$id,'target_container'=>'mp4','movie_properties'=>'{}','custom_sid'=>'','added'=>123,'stream_icon'=>'','channel_id'=>'','year'=>0,'category_id'=>'[]','type_output'=>'series','type_key'=>'series','live'=>0,'tv_archive_duration'=>0,'tv_archive_server_id'=>0];
    $episodes[]=$streams[$id];
}
foreach(['movie'=>[301,302],'live'=>[401,402]] as $kind=>$ids)foreach($ids as $id)$streams[$id]=['id'=>$id,'stream_display_name'=>$kind.' '.$id,'target_container'=>$kind==='live'?'ts':'mp4','movie_properties'=>'{}','custom_sid'=>'','added'=>123,'stream_icon'=>'','channel_id'=>'','year'=>0,'category_id'=>'[1]','type_output'=>$kind,'type_key'=>$kind,'live'=>$kind==='live'?1:0,'tv_archive_duration'=>0,'tv_archive_server_id'=>0,'vframes_server_id'=>0];
$db = new OrderFixtureDB($pdo,$episodes,$series,$streams);
$rSettings=['api_redirect'=>0,'enable_cache'=>0,'encrypt_playlist_restreamer'=>0,'encrypt_playlist'=>0,'cache_playlists'=>0,'live_streaming_pass'=>'fixture','channel_number_type'=>'manual','playlist_from_mysql'=>0,'cloudflare'=>0,'server_name'=>'Order Fixture','secure_stream_tokens'=>false,'vod_sort_newest'=>1,'show_category_duplicates'=>0];
$user=['id'=>1,'username'=>'viewer','password'=>'private-test','access_token'=>'','bouquet'=>'[1]','is_restreamer'=>0,'is_stalker'=>0,'force_server_id'=>0,'custom_data'=>null,'bouquet_order_custom'=>0,'series_ids'=>[20,10],'channel_ids'=>[],'live_ids'=>[],'vod_ids'=>[],'radio_ids'=>[]];
$rRequest=['series_id'=>10];
$cleanup=static function()use($directory):void{if(!is_dir($directory))return;if(dirname($directory)!==sys_get_temp_dir()||!str_starts_with(basename($directory),'catalog-mirror-order-'))throw new RuntimeException('UNEXPECTED_ORDER_FIXTURE_DIRECTORY');foreach(['streams','series','playlists'] as $folder){foreach(glob($directory.'/'.$folder.'/*')?:[] as $file)unlink($file);rmdir($directory.'/'.$folder);}rmdir($directory);};
register_shutdown_function($cleanup);
try {
    foreach($series as $id=>$info)file_put_contents(SERIES_TMP_PATH.'series_'.$id,igbinary_serialize($info));
    foreach($streams as $id=>$info)file_put_contents(STREAMS_TMP_PATH.'stream_'.$id,igbinary_serialize(['info'=>$info]));
    file_put_contents(SERIES_TMP_PATH.'episodes_10',igbinary_serialize($seasons));
    file_put_contents(SERIES_TMP_PATH.'episodes_20',igbinary_serialize([1=>[$row(201)+['episode_num'=>1],$row(202)+['episode_num'=>2]]]));
    // Cached relation entries have the same minimal fields the real cache writer uses.
    file_put_contents(SERIES_TMP_PATH.'episodes_10',igbinary_serialize([1=>[$row(111)+['episode_num'=>1]],2=>[$row(121)+['episode_num'=>1],$row(131)+['episode_num'=>2]]]));
    foreach([false,true] as $cached){
        $rCached=$cached;$controller=new PlayerApiController();$property=new ReflectionProperty($controller,'userInfo');$property->setValue($controller,$user);
        $method=new ReflectionMethod($controller,'getSeriesInfo');$output=$method->invoke($controller);
        check(array_keys($output['episodes'])===[2,1]&&array_column($output['episodes'][2],'id')===[131,121]&&array_column($output['episodes'][1],'id')===[111], 'Actual '.($cached?'cached':'uncached').' player API preserves source season and episode order');
    }
    foreach([false,true] as $cached){
        $rCached=$cached;$rRequest=[];$rSettings['channel_number_type']='bouquet_new';
        foreach(['getSeries','getLiveStreams','getVodStreams'] as $methodName){
            $controller=new PlayerApiController();$info=$user;$info['live_ids']=[402,401];$info['vod_ids']=[302,301];
            (new ReflectionProperty($controller,'userInfo'))->setValue($controller,$info);
            $output=(new ReflectionMethod($controller,$methodName))->invoke($controller);
            $key=$methodName==='getSeries'?'series_id':'stream_id';$expected=match($methodName){'getSeries'=>[20,10],'getLiveStreams'=>[402,401],default=>[302,301]};
            check(array_column($output,$key)===$expected&&array_column($output,'num')===[1,2], 'Actual '.($cached?'cached':'uncached').' '.$methodName.' keeps source order with global newest/default sorting enabled');
            if($methodName!=='getSeries'){
                $controller=new PlayerApiController();(new ReflectionProperty($controller,'userInfo'))->setValue($controller,$info);(new ReflectionProperty($controller,'limit'))->setValue($controller,1);
                $page=(new ReflectionMethod($controller,$methodName))->invoke($controller);check(array_column($page,$key)===[$expected[0]], 'Source ordering precedes pagination in '.($cached?'cached':'uncached').' '.$methodName);
            }
        }
    }
    $rSettings['channel_number_type']='manual';
    if(in_array($argv[1]??'',['playlist-cached','playlist-uncached'],true)){
        $rSettings['enable_cache']=$argv[1]==='playlist-cached';PlaylistGenerator::generate($user,'m3u','ts',['series'],true);throw new RuntimeException('PLAYLIST_FIXTURE_RETURNED_UNEXPECTEDLY');
    }
    foreach([false,true] as $cached){
        $process=proc_open([PHP_BINARY,__FILE__,$cached?'playlist-cached':'playlist-uncached'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('PLAYLIST_FIXTURE_START_FAILED');fclose($pipes[0]);$playlist=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);check($exit===0&&$error==='','Actual playlist consumer exits cleanly in its isolated fixture');
        preg_match_all('~https://play\.example/series/viewer/private-test/([0-9]+)\.mp4~',$playlist,$matches);
        check(array_map('intval',$matches[1])===[202,201,131,121,111], 'Actual '.($cached?'cached':'uncached').' M3U retains user series order and source episode order after generic sorting');
    }
} finally {
    check(dirname($directory)===sys_get_temp_dir()&&str_starts_with(basename($directory),'catalog-mirror-order-'),'The consumer fixture stays inside its disposable temporary directory');
    $cleanup();
}
foreach($checks as $label)echo 'PASS '.$label.PHP_EOL;
echo 'Catalog mirror order: '.count($checks).' checks'.PHP_EOL;
}
