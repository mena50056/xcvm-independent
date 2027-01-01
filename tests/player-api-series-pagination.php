<?php
declare(strict_types=1);

namespace XcVm\Core\Util {
    final class ImageUtils { public static function validateURL(mixed $value): string { return is_string($value) ? $value : ''; } }
}
namespace XcVm\Domain\Stream {
    final class StreamSorter {
        public static function formatTitle(mixed $title, mixed $year): string { return (string) $title; }
        public static function sortSeries(array $ids, mixed $user): array { return array_reverse($ids); }
    }
    final class CategoryTemplateService {
        public static function getCustomCategoryConfig(mixed $custom, string $type): array { return ['hide_ids'=>$custom['hide_ids'] ?? [], 'renamed'=>[]]; }
    }
}
namespace {
require dirname(__DIR__).'/panel/src/Domain/External/CatalogMirrorOrder.php';
require dirname(__DIR__).'/panel/src/Public/Controllers/Api/PlayerApiController.php';

use XcVm\Public\Controllers\Api\PlayerApiController;

if (!function_exists('igbinary_serialize')) { function igbinary_serialize(mixed $value): string { return serialize($value); } }
if (!function_exists('igbinary_unserialize')) { function igbinary_unserialize(string $value): mixed { return unserialize($value); } }
$checks=[];
function check(bool $ok,string $label): void { global $checks; if (!$ok) throw new RuntimeException($label); $checks[]=$label; }
final class SeriesPaginationFixtureDB {
    private array $rows=[];
    public function __construct(public PDO $dbh,private array $series) {}
    public function query(string $sql,mixed ...$values): bool {
        if (!str_contains($sql,'FROM `streams_series`')||!preg_match('/WHERE `id` IN \(([0-9,]+)\)/',$sql,$match)) throw new RuntimeException('UNEXPECTED_SERIES_FIXTURE_SQL');
        $this->rows=[];
        foreach (array_map('intval',explode(',',$match[1])) as $id) if (isset($this->series[$id])) $this->rows[]=$this->series[$id];
        if (str_contains($sql,'ORDER BY `last_modified_stream`')) $this->rows=array_reverse($this->rows);
        return true;
    }
    public function get_rows(bool $clean=false,?string $key=null): array {
        if ($key===null) return $this->rows;
        $out=[];foreach($this->rows as $row)$out[$row[$key]]=$row;return $out;
    }
}
function seriesPage(array $user,int $offset,int $limit,array $request=[]): array {
    global $rRequest;$rRequest=$request;$controller=new PlayerApiController();
    foreach (['userInfo'=>$user,'offset'=>$offset,'limit'=>$limit] as $property=>$value) (new ReflectionProperty($controller,$property))->setValue($controller,$value);
    return (new ReflectionMethod($controller,'getSeries'))->invoke($controller);
}
function ids(array $rows): array { return array_column($rows,'series_id'); }

$directory=sys_get_temp_dir().'/player-series-pagination-'.bin2hex(random_bytes(6));
mkdir($directory,0700);define('SERIES_TMP_PATH',$directory.'/');
$cleanup=static function()use($directory):void {
    if (!is_dir($directory)) return;
    if (dirname($directory)!==sys_get_temp_dir()||!str_starts_with(basename($directory),'player-series-pagination-')) throw new RuntimeException('UNEXPECTED_SERIES_FIXTURE_DIRECTORY');
    foreach (glob($directory.'/series_*')?:[] as $file) unlink($file);
    rmdir($directory);
};
register_shutdown_function($cleanup);
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE streams_series(id INTEGER PRIMARY KEY); CREATE TABLE catalog_mirror_items(source_uuid TEXT,kind TEXT,target_table TEXT,target_id INTEGER,position INTEGER)');
$defaults=['cover'=>'','year'=>2020,'plot'=>'','cast'=>'','director'=>'','genre'=>'','release_date'=>'','rating'=>0,'backdrop_path'=>'[]','youtube_trailer'=>'','episode_run_time'=>0,'last_modified'=>123];
$series=[];
foreach ([101=>[1],102=>[2],103=>[1,2],104=>[3],105=>[1],106=>[2],107=>[1],108=>[1]] as $id=>$categories) {
    $series[$id]=['id'=>$id,'title'=>'Synthetic series '.$id,'category_id'=>json_encode($categories,JSON_THROW_ON_ERROR)]+$defaults;
    $pdo->prepare('INSERT INTO streams_series VALUES(?)')->execute([$id]);
    $pdo->prepare('INSERT INTO catalog_mirror_items VALUES(?,\'series\',\'streams_series\',?,?)')->execute([str_repeat('a',32),$id,109-$id]);
    file_put_contents(SERIES_TMP_PATH.'series_'.$id,igbinary_serialize($series[$id]));
}
$db=new SeriesPaginationFixtureDB($pdo,$series);
$user=['series_ids'=>array_keys($series),'custom_data'=>['hide_ids'=>[3]]];
$rSettings=['vod_sort_newest'=>0,'show_category_duplicates'=>0];
try {
    foreach ([false,true] as $cached) foreach ([0,1] as $newest) {
        $rCached=$cached;$rSettings['vod_sort_newest']=$newest;$rSettings['show_category_duplicates']=0;
        $label=($cached?'cached':'uncached').'/'.($newest?'newest':'bouquet');
        $full=seriesPage($user,0,0);
        check(ids($full)===[108,107,106,105,103,102,101],$label.': actual mirror order and hidden-category filtering precede paging');
        $first=seriesPage($user,0,3);$second=seriesPage($user,3,3);
        check($first===array_slice($full,0,3)&&ids($first)===[108,107,106],$label.': offset0 limit3 returns exactly the first ordered page');
        check($second===array_slice($full,3,3)&&ids($second)===[105,103,102],$label.': offset3 preserves filtered order, fields and display numbers');
        check(seriesPage($user,7,3)===[],$label.': offset beyond visible results is empty');
        check(seriesPage($user,3,0)===$full,$label.': native limit0 retains the full result despite a supplied offset');
        $category=seriesPage($user,0,0,['category_id'=>2]);
        check(ids($category)===[106,103,102],$label.': category filtering retains all admitted matching rows');
        check(seriesPage($user,0,2,['category_id'=>2])===array_slice($category,0,2)&&ids(seriesPage($user,2,2,['category_id'=>2]))===[102],$label.': category filtering occurs before positive offset and limit');
        check(seriesPage($user,0,3,['category_id'=>3])===[],$label.': explicitly requested hidden category remains unavailable');
        $rSettings['show_category_duplicates']=1;$duplicates=seriesPage($user,0,0);
        check(ids($duplicates)===[108,107,106,105,103,103,102,101],$label.': category duplicate policy remains intact');
        check(seriesPage($user,3,3)===array_slice($duplicates,3,3)&&array_column(seriesPage($user,3,3),'category_id')===['1','1','2'],$label.': duplicate rows retain their original category slots across a page boundary');
    }
    $rCached=true;$rSettings['show_category_duplicates']=0;$rSettings['vod_sort_newest']=0;$missing=$user;$missing['series_ids']=array_merge([999],$user['series_ids']);
    check(seriesPage($missing,0,3)===seriesPage($user,0,3),'Missing cached series cannot consume a visible page slot');
} finally { $cleanup(); }
foreach($checks as $label)echo 'PASS '.$label.PHP_EOL;
echo 'Player API series pagination: '.count($checks).' checks'.PHP_EOL;
}
