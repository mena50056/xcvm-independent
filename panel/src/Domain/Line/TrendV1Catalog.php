<?php
declare(strict_types=1);
namespace XcVm\Domain\Line;

/** Shared V1 response projection; rights are resolved by a freshly admitted catalog callback. */
final class TrendV1Catalog {
    public const RESPONSE_PROFILES = ['main_v1', 'trend_local_v1'];
    public static function validResponseProfile(mixed $profile): bool {
        return is_string($profile) && in_array($profile, self::RESPONSE_PROFILES, true);
    }
    public function __construct(private readonly \Closure $catalog, private readonly string $playbackBase,
        private readonly string $responseProfile = 'main_v1') {
        $url=parse_url($playbackBase);
        if(!self::validResponseProfile($responseProfile)||!is_array($url)||!in_array($url['scheme']??'', ['https','http'],true)||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment']))throw new \RuntimeException('MASTER_ENDPOINT_CONFIG');
    }
    private function player(array $line,string $action,array $params): array {
        // The extra argument is server-owned. No request field enables the
        // legacy 5000-item allowance in the admitted catalog callback.
        $answer=$this->responseProfile==='trend_local_v1'
            ?($this->catalog)($line,$action,$params,$this->responseProfile)
            :($this->catalog)($line,$action,$params);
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
        if($this->responseProfile==='trend_local_v1')return $this->localContent($r,$line);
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
    private static function localError(int $status,string $message): array {
        return ['status'=>$status,'message'=>$message];
    }
    /** Original Trend response projection over the same freshly admitted rights. */
    private function localContent(array $r,array $line): array {
        $mode=$r['mode'];
        if($mode==='category'){
            $action=match($r['cat_type']??''){ 'live'=>'get_live_categories','movie'=>'get_vod_categories','series'=>'get_series_categories',default=>null};
            if($action===null)return self::localError(102,'Invalid Category Type');
            $out=[];foreach($this->player($line,$action,[]) as $row){if(!is_array($row))continue;$out[]=['id'=>$row['category_id']??null,'name'=>$row['category_name']??null,'order'=>count($out)+1,'parent'=>$row['parent_id']??null];}return $out;
        }
        $list=in_array($mode,['channel','series'],true)||$mode==='movie'&&isset($r['cat_id']);
        if($list){
            try{$category=$this->id($r['cat_id']??null);}catch(\Throwable){return self::localError(102,'Invalid Category Id');}
            $action=match($mode){'channel'=>'get_live_streams','movie'=>'get_vod_streams','series'=>'get_series'};
            // This deliberately ignores lenght, as the existing LOCAL receiver
            // does. Filtering and the 5000-item limit remain inside admission.
            $params=['category_id'=>$category,'params'=>['offset'=>max(0,(int)($r['from']??0)),'items_per_page'=>5000]];
            $out=[];foreach($this->player($line,$action,$params) as $row){
                if(!is_array($row))continue;$id=$mode==='series'?($row['series_id']??null):($row['stream_id']??null);$this->id($id);
                $item=['id'=>$id,'name'=>$row['name']??null,'category_id'=>$row['category_id']??null,'logo'=>$mode==='series'?($row['cover']??null):($row['stream_icon']??null)];
                if($mode==='channel')$item+=['order'=>count($out)+1,'url'=>$this->url($line,'live',$id,'ts')];
                elseif($mode==='movie')$item+=['genre'=>null,'date'=>0,'rate'=>$row['rating']??null];
                else $item+=['genre'=>$row['genre']??null,'date'=>$row['releaseDate']??null,'rate'=>$row['rating']??null,'actors'=>$row['cast']??null,'trailerLink'=>$row['youtube_trailer']??null,'description'=>$row['plot']??null];
                $out[]=$item;
            }return $out;
        }
        if($mode==='movie'){
            try{$id=$this->id($r['id']??null);}catch(\Throwable){return self::localError(102,'Invalid Movie Id');}
            $data=$this->player($line,'get_vod_info',['vod_id'=>$id]);$movie=$data['movie_data']??null;
            // An absent admitted item does not become a new viewing grant.
            if(!is_array($movie)||empty($movie['stream_id']))return [];$info=$data['info']??[];
            return ['id'=>$r['id'],'name'=>$movie['name']??'Unknown','category_id'=>$movie['category_id']??'Unknown','logo'=>$info['movie_image']??'','genre'=>$info['genre']??'Unknown','date'=>$info['releasedate']??'Unknown','actors'=>$info['actors']??'N/A','rate'=>$info['rating']??'N/A','url'=>$this->url($line,'movie',$id,$movie['container_extension']??'mp4'),'trailerLink'=>$info['youtube_trailer']??'','description'=>$info['description']??'No description available'];
        }
        if($mode==='episode'){
            try{$id=$this->id($r['series_id']??null);}catch(\Throwable){return self::localError(102,'Invalid Series Id');}
            $data=$this->player($line,'get_series_info',['series_id'=>$id]);
            if(!isset($data['episodes']))return ['id'=>0,'name'=>'','order'=>0,'season'=>0,'url'=>''];
            if(!is_array($data['episodes']))throw new \RuntimeException('MASTER_CATALOG_UNAVAILABLE');$out=[];
            foreach($data['episodes'] as $season)foreach(is_array($season)?$season:[] as $episode){
                if(!is_array($episode))continue;$id=$episode['id']??null;$this->id($id);$index=count($out);
                $out[]=['id'=>$id,'name'=>($data['info']['name']??'').'.SE'.($episode['season']??'').'.EP'.($episode['episode_num']??''),'order'=>$index===0?null:$index,'season'=>$episode['season']??null,'url'=>$this->url($line,'series',$id,$episode['container_extension']??'mp4')];
            }return $out;
        }
        throw new \RuntimeException('MASTER_MODE');
    }
}
