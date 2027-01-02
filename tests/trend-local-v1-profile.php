<?php
declare(strict_types=1);
/** Compare MAIN's opt-in projection to frozen outputs captured from actual LOCAL code. */
require dirname(__DIR__).'/panel/src/Domain/Line/TrendV1Catalog.php';
use XcVm\Domain\Line\TrendV1Catalog;

$reference=json_decode(file_get_contents(__DIR__.'/fixtures/trend-local-v1-profile.json'),true,64,JSON_THROW_ON_ERROR);
if(($reference['synthetic_only']??null)!==true||($reference['production_contacted']??null)!==false)throw new RuntimeException('SYNTHETIC_GOLDEN_REQUIRED');
$gold=$reference['golden'];$base=$reference['playback_base'];$line=$reference['line'];$checks=0;$calls=[];
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('TREND_LOCAL_PROFILE: '.$label);$checks++;echo 'PASS '.$label."\n";};
$same=static function(mixed $actual,mixed $expected,string $label)use($check):void{$check($actual===$expected,$label);};
$summary=static fn(array $rows):array=>['count'=>count($rows),'first'=>$rows[0]??null,'second'=>$rows[1]??null,'last'=>$rows?$rows[count($rows)-1]:null];
$rows=['get_live_streams'=>[],'get_vod_streams'=>[],'get_series'=>[]];
for($i=0;$i<5005;$i++){
 $rows['get_live_streams'][]=['stream_id'=>10000+$i,'name'=>'Golden Live '.$i,'category_id'=>'11','stream_icon'=>'','direct_source'=>'https://provider.example.invalid/NEVER_FORWARD'];
 $rows['get_vod_streams'][]=['stream_id'=>20000+$i,'name'=>'Golden Movie '.$i,'category_id'=>22,'stream_icon'=>'synthetic-poster.png','rating'=>'7.5','genre'=>'MUST_BE_IGNORED','releaseDate'=>'MUST_BE_IGNORED','direct_source'=>'https://provider.example.invalid/NEVER_FORWARD'];
 $rows['get_series'][]=['series_id'=>30000+$i,'name'=>'Golden Series '.$i,'category_id'=>'33','cover'=>'synthetic-cover.png','genre'=>'Golden Genre','releaseDate'=>'2020-01-01','rating'=>8.2,'cast'=>'Synthetic Cast','youtube_trailer'=>'','plot'=>'Synthetic plot','direct_source'=>'https://provider.example.invalid/NEVER_FORWARD'];
}
$nullable=[
 'get_live_streams'=>[['stream_id'=>710001,'name'=>null,'category_id'=>null,'stream_icon'=>null]],
 'get_vod_streams'=>[['stream_id'=>720001,'name'=>null,'category_id'=>null,'stream_icon'=>null,'rating'=>null]],
 'get_series'=>[['series_id'=>730001,'name'=>null,'category_id'=>null,'cover'=>null,'genre'=>null,'releaseDate'=>null,'rating'=>null,'cast'=>null,'youtube_trailer'=>null,'plot'=>null]],
];
$detail=[
 '700001'=>['movie_data'=>['stream_id'=>700001,'name'=>'Golden Movie Detail','category_id'=>22,'container_extension'=>'mkv','direct_source'=>'https://provider.example.invalid/NEVER_FORWARD'],'info'=>['movie_image'=>'synthetic-detail.png','genre'=>'Golden Genre','releasedate'=>'2020-02-02','actors'=>'Synthetic Actors','rating'=>'7.8','youtube_trailer'=>'','description'=>'Synthetic description']],
 '700002'=>['movie_data'=>['stream_id'=>700002],'info'=>[]],
];
$episodes=[
 '800001'=>['info'=>['name'=>'Golden Series'],'episodes'=>['1'=>[['id'=>9001,'season'=>1,'episode_num'=>1,'container_extension'=>'mp4'],['id'=>'9002','season'=>1,'episode_num'=>2,'container_extension'=>'mkv']],'2'=>[['id'=>9003,'season'=>2,'episode_num'=>1,'container_extension'=>'mp4']]]],
 '800002'=>['info'=>['name'=>'Golden Missing']],
 '800003'=>['info'=>['name'=>'Golden Empty'],'episodes'=>[]],
];
$catalog=static function(array $actor,string $action,array $params,?string $trustedProfile=null)use(&$calls,$rows,$nullable,$detail,$episodes,$line):array{
 if($actor!==$line)throw new RuntimeException('ADMITTED_LINE_REQUIRED');$calls[]=['action'=>$action,'params'=>$params,'profile'=>$trustedProfile];
 if($action==='get_live_categories')return [['category_id'=>'11','category_name'=>'Golden Live','parent_id'=>0],['category_id'=>12,'category_name'=>'Golden Extra']];
 if(isset($rows[$action])){$all=(string)($params['category_id']??'')==='99'?$nullable[$action]:$rows[$action];return array_slice($all,(int)($params['params']['offset']??0),(int)($params['params']['items_per_page']??100));}
 if($action==='get_vod_info')return $detail[(string)$params['vod_id']];
 if($action==='get_series_info')return $episodes[(string)$params['series_id']];
 throw new RuntimeException('UNEXPECTED_SYNTHETIC_ACTION');
};
$local=new TrendV1Catalog($catalog,$base,'trend_local_v1');
$same($local->content(['mode'=>'category','cat_type'=>'live'],$line),$gold['categories'],'Categories retain exact LOCAL key types, parent fallback and order');
foreach(['live'=>['channel',11],'movies'=>['movie',22],'series'=>['series',33]] as $name=>[$mode,$category]){
 $request=['mode'=>$mode,'cat_id'=>$category,'from'=>2,'lenght'=>1];$actual=$local->content($request,$line);
 $same($summary($actual),$gold[$name],$name.' uses captured 5000-row LOCAL result despite lenght=1');
 $last=$calls[count($calls)-1];$same($last['params']['params'],['offset'=>2,'items_per_page'=>5000],$name.' sends explicit trusted offset and 5000 item budget');
 $same($last['profile'],'trend_local_v1',$name.' callback receives only the server-selected trusted profile');
 $same($summary($local->content(array_replace($request,['from'=>5003,'lenght'=>999999]),$line)),$gold[$name.'_tail'],$name.' final short page matches actual LOCAL slicing');
 $same($local->content(array_replace($request,['cat_id'=>99,'from'=>0]),$line),$gold[$name.'_nullable'],$name.' retains nullable values and exact LOCAL row fields');
}
$both=$local->content(['mode'=>'movie','cat_id'=>22,'id'=>'700001','from'=>2,'lenght'=>1],$line);
$same($summary($both),$gold['movies'],'Movie cat_id takes precedence over id exactly as LOCAL dispatch');
$same($calls[count($calls)-1]['action'],'get_vod_streams','Movie combined selectors cannot accidentally fetch details');
$bothSeries=$local->content(['mode'=>'series','cat_id'=>33,'id'=>'800001','from'=>2,'lenght'=>1],$line);
$same($summary($bothSeries),$gold['series'],'Series list is not turned into MAIN episode extension by an extra id');
foreach(['700001'=>'movie_full','700002'=>'movie_defaults'] as $id=>$name){
 $expected=$gold[$name];if($name==='movie_full')$expected['url']=$base.'/movie/EXAMPLE_USER/EXAMPLE_PASSWORD/700001.mkv';
 $actual=$local->content(['mode'=>'movie','id'=>(string)$id],$line);$same($actual,$expected,$name.' fields/defaults match LOCAL while playback stays on authorized MAIN');
 $check(!str_contains(json_encode($actual,JSON_THROW_ON_ERROR),'provider.example.invalid'),'Provider direct_source is never exposed by '.$name);
}
$integerDetail=$gold['movie_full'];$integerDetail['id']=700001;$integerDetail['url']=$base.'/movie/EXAMPLE_USER/EXAMPLE_PASSWORD/700001.mkv';
$same($local->content(['mode'=>'movie','id'=>700001],$line),$integerDetail,'LOCAL movie detail preserves the numeric selector type without rewriting ID bytes');
foreach(['800001'=>'episodes','800002'=>'episodes_missing','800003'=>'episodes_empty'] as $id=>$name){
 $actual=$local->content(['mode'=>'episode','series_id'=>(string)$id,'from'=>2,'lenght'=>1],$line);
 $same($actual,$gold[$name],$name.' matches actual flattened LOCAL output and ignores pagination');
}
$same($gold['episodes'][0]['order'],null,'Captured original first episode order is null, not an invented one');
$same(array_column($gold['episodes'],'order'),[null,1,2],'Captured subsequent episode order follows the actual legacy sequence');
$same($local->content(['mode'=>'episode','series_id'=>'800001','id'=>'800002'],$line),$gold['episodes'],'LOCAL episode selects series_id and does not reinterpret extra id');

// The original default must remain distinct; MAIN callers were already paginated and include order.
$default=new TrendV1Catalog($catalog,$base);$regular=$default->content(['mode'=>'movie','cat_id'=>22,'from'=>2,'lenght'=>1],$line);
$check(count($regular)===1&&array_key_exists('order',$regular[0]),'Default main_v1 keeps its prior page limit and order field');
$same($calls[count($calls)-1]['profile'],null,'Default MAIN callback remains the original three-argument call');
$regularDetail=$default->content(['mode'=>'movie','cat_id'=>22,'id'=>'700001'],$line);
$check(isset($regularDetail['url'])&&!array_is_list($regularDetail),'Default MAIN keeps id-first movie semantics');
$regularEpisodes=$default->content(['mode'=>'episode','series_id'=>'800001','from'=>1,'lenght'=>1],$line);
$check(count($regularEpisodes)===1&&$regularEpisodes[0]['id']==='9002'&&$regularEpisodes[0]['order']===2,'Default MAIN keeps sliced episodes with one-based order');
$regularMissing=$default->content(['mode'=>'episode','series_id'=>'800002'],$line);$same($regularMissing,[],'Default MAIN retains empty-list fallback');
$denied=false;try{new TrendV1Catalog($catalog,$base,'client_selected');}catch(RuntimeException){$denied=true;}$check($denied,'An unknown response profile fails closed');
echo json_encode(['trend_local_v1_profile_passed'=>true,'checks'=>$checks,'golden_source'=>'actual LOCAL synthetic capture','production_contacted'=>false],JSON_THROW_ON_ERROR)."\n";
