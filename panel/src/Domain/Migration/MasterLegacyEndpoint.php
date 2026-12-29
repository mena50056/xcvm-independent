<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Server-bound /api/active adapter. No client field can select a database or source. */
final class MasterLegacyEndpoint {
    private bool $authorized=false;
    public function __construct(private readonly MasterCodeActivation $activation,private readonly string $context,private readonly string $wireKey,private readonly \Closure $catalog,private readonly string $playbackBase,private readonly \Closure $selectCode) {
        $url=parse_url($playbackBase);
        if(!is_array($url)||!in_array($url['scheme']??'', ['https','http'],true)||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment']))throw new \RuntimeException('MASTER_ENDPOINT_CONFIG');
    }
    public function handle(string $encoded,int $now): string {
        $this->authorized=false;
        try {
            $r=LegacyMasterRequest::parseEncoded($encoded,$this->wireKey);
            // This normalization belongs to the documented V1 device wire format;
            // code bytes and the preserved source binding values are never changed.
            $device=['mac'=>strtolower(str_replace(':','',$r['mac'])),'serial'=>strtolower($r['sn'])];
            $first=in_array($r['mode'],['active','app_active'],true);
            $exactCode=($this->selectCode)($this->context,(string)$r['code'],$device);
            if(!is_string($exactCode))return $this->encode(['status'=>101,'message'=>'Activation unavailable.','error_code'=>'NOT_FOUND']);
            $auth=$this->activation->activate($this->context,$exactCode,$device,$now,$first);
            if(($auth['status']??'')!=='SUCCESS')return $this->encode(['status'=>in_array($auth['status']??'', ['EXPIRED','SOURCE_EXPIRED'],true)?104:101,'message'=>'Activation unavailable.','error_code'=>$auth['status']??'SOURCE_REVIEW_REQUIRED']);
            $line=$this->activation->admitContext($this->context,(string)$auth['source_record_id'],(string)$auth['username'],(string)$auth['password'],$now);
            if(!is_array($line))return $this->encode(['status'=>101,'message'=>'Activation unavailable.','error_code'=>'RUNTIME_GRANT_INVALID']);
            $this->authorized=true;
            if($first)return $this->encode(['status'=>'ACTIVE','message'=>'The Code is active','expire'=>'The code expiration date is :- '.(($line['exp_date']??null)===null?'Unlimited':date('d-m-Y H-i-sa',(int)$line['exp_date'])),'user_agent'=>'iptv.AGENT1.0','code_id'=>$auth['source_record_id'],'user'=>$line['username'],'password'=>$line['password']]);
            return $this->encode($this->content($r,$line));
        }catch(\Throwable){return $this->encode(['status'=>101,'message'=>'Invalid or unavailable activation request.']);}
    }
    public function wasAuthorized(): bool {return $this->authorized;}
    private function encode(array $response): string {return LegacyMasterRequest::encodeResponse($response,$this->wireKey);}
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
    private function content(array $r,array $line): array {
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
