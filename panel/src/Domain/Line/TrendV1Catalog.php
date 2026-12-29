<?php
declare(strict_types=1);
namespace XcVm\Domain\Line;

/** Shared V1 response projection; rights are resolved by a freshly admitted catalog callback. */
final class TrendV1Catalog {
    public function __construct(private readonly \Closure $catalog, private readonly string $playbackBase) {
        $url=parse_url($playbackBase);
        if(!is_array($url)||!in_array($url['scheme']??'', ['https','http'],true)||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment']))throw new \RuntimeException('MASTER_ENDPOINT_CONFIG');
    }
    private function player(array $line,string $action,array $params): array {
        $answer=($this->catalog)($line,$action,$params);
        if(!is_array($answer))throw new \RuntimeException('MASTER_CATALOG_UNAVAILABLE');
        return $answer;
    }
    private function id(mixed $value): string {
        if(!is_int($value)&&!is_string($value)||!preg_match('/^[1-9][0-9]{0,9}$/D',(string)$value)||(float)$value>2147483647)throw new \RuntimeException('MASTER_CONTENT_ID');
        return (string)$value;
    }
    private function url(array $line,string $kind,mixed $id,mixed $extension): string {
        $id=$this->id($id);$extension=is_string($extension)&&preg_match('/^[A-Za-z0-9]{1,8}$/D',$extension)?strtolower($extension):($kind==='live'?'ts':'mp4');
        return rtrim($this->playbackBase,'/').'/'.$kind.'/'.rawurlencode($line['username']).'/'.rawurlencode($line['password']).'/'.$id.'.'.$extension;
    }
    public function content(array $r,array $line): array {
        $from=min(1000000,(int)($r['from']??0));$limit=max(1,min(500,(int)($r['lenght']??100)));$category=$r['cat_id']??null;
        $params=$category===null?[]:['category_id'=>$this->id($category)];
        if($r['mode']==='category'){
            $action=match($r['cat_type']??''){ 'live'=>'get_live_categories','movie'=>'get_vod_categories','series'=>'get_series_categories',default=>throw new \RuntimeException('MASTER_CATEGORY_TYPE')};
            $out=[];foreach($this->player($line,$action,[]) as $row){if(!is_array($row))continue;$out[]=['id'=>$row['category_id']??null,'name'=>$row['category_name']??'','order'=>count($out)+1,'parent'=>$row['parent_id']??null];}return $out;
        }
        if($r['mode']==='movie'&&isset($r['id'])){
            $id=$this->id($r['id']);$data=$this->player($line,'get_vod_info',['vod_id'=>$id]);$movie=$data['movie_data']??null;if(!is_array($movie)||empty($movie['stream_id']))return [];$info=$data['info']??[];
            return ['id'=>$id,'name'=>$movie['name']??'','category_id'=>$movie['category_id']??null,'logo'=>$info['movie_image']??'','genre'=>$info['genre']??'','date'=>$info['releasedate']??'','actors'=>$info['actors']??'','rate'=>$info['rating']??0,'url'=>$this->url($line,'movie',$id,$movie['container_extension']??'mp4'),'trailerLink'=>$info['youtube_trailer']??'','description'=>$info['description']??''];
        }
        if($r['mode']==='episode'||$r['mode']==='series'&&isset($r['id'])){
            $id=$this->id($r['series_id']??$r['id']??null);$data=$this->player($line,'get_series_info',['series_id'=>$id]);$out=[];
            foreach($data['episodes']??[] as $season)foreach(is_array($season)?$season:[] as $episode){if(!is_array($episode))continue;$out[]=['id'=>$episode['id'],'name'=>($data['info']['name']??'').'.SE'.($episode['season']??'').'.EP'.($episode['episode_num']??''),'order'=>count($out)+1,'season'=>$episode['season']??null,'url'=>$this->url($line,'series',$episode['id'],$episode['container_extension']??'mp4')];}
            return array_slice($out,$from,$limit);
        }
        $action=match($r['mode']){'channel'=>'get_live_streams','movie'=>'get_vod_streams','series'=>'get_series',default=>throw new \RuntimeException('MASTER_MODE')};
        $params['params']=['offset'=>$from,'items_per_page'=>$limit];
        $out=[];foreach($this->player($line,$action,$params) as $row){
            if(!is_array($row))continue;$id=$r['mode']==='series'?($row['series_id']??null):($row['stream_id']??null);$this->id($id);
            $item=['id'=>$id,'name'=>$row['name']??'','category_id'=>$row['category_id']??null,'logo'=>$row['stream_icon']??$row['cover']??'','order'=>count($out)+1];
            if($r['mode']==='channel')$item['url']=$this->url($line,'live',$id,'ts');
            else $item+=['genre'=>$row['genre']??null,'date'=>$row['releaseDate']??0,'rate'=>$row['rating']??0];
            if($r['mode']==='series')$item+=['actors'=>$row['cast']??'','trailerLink'=>$row['youtube_trailer']??'','description'=>$row['plot']??''];
            $out[]=$item;
        }return $out;
    }
}
