<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** An explicit allowlist removes ALL source artwork before a snapshot is saved. */
final class Normalizer {
    public static function id(mixed $value): string {if(!is_scalar($value)||!preg_match('/\A[0-9]{1,18}\z/D',(string)$value))throw new \RuntimeException('MIRROR_SOURCE_ID');$id=ltrim((string)$value,'0');if($id==='')throw new \RuntimeException('MIRROR_SOURCE_ID');return $id;}
    public static function text(mixed $value,int $limit=255): string {if(!is_scalar($value)||!preg_match('//u',(string)$value)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',(string)$value))throw new \RuntimeException('MIRROR_SOURCE_TEXT');$value=(string)$value;if(mb_strlen($value,'UTF-8')>$limit)throw new \RuntimeException('MIRROR_SOURCE_TEXT');return $value;}
    public static function category(string $kind,array $row,int $position): array {return ['kind'=>'category_'.$kind,'id'=>self::id($row['category_id']??null),'name'=>self::text($row['category_name']??''),'position'=>$position,'parent'=>isset($row['parent_id'])&&preg_match('/^[1-9][0-9]{0,17}$/D',(string)$row['parent_id'])?self::id($row['parent_id']):null];}
    public static function item(string $kind,array $row,int $position): array {
        $id=self::id($row[$kind==='series'?'series_id':'stream_id']??$row['id']??null);$categories=[];
        foreach((array)($row['category_ids']??[$row['category_id']??null]) as $category)if(is_scalar($category)&&preg_match('/^[1-9][0-9]{0,17}$/D',(string)$category))$categories[]=self::id($category);
        $year=$row['year']??null;if(!preg_match('/^(?:19|20|21)[0-9]{2}$/D',(string)$year)){$date=(string)($row['release_date']??$row['releaseDate']??'');$year=preg_match('/^((?:19|20|21)[0-9]{2})/',$date,$m)?(int)$m[1]:null;}
        $tmdb=$row['tmdb_id']??$row['tmdb']??null;$tmdb=is_scalar($tmdb)&&preg_match('/^[1-9][0-9]{0,9}$/D',(string)$tmdb)?(int)$tmdb:null;
        $extension=strtolower((string)($row['container_extension']??'mp4'));if(!preg_match('/^[a-z0-9]{1,8}$/D',$extension))$extension='mp4';
        return ['kind'=>$kind,'id'=>$id,'name'=>self::text($row['name']??$row['title']??('#'.$id)),'position'=>$position,'categories'=>array_values(array_unique($categories)),'year'=>$year===null?null:(int)$year,'tmdb_id'=>$tmdb,'extension'=>$kind==='live'?'ts':$extension,'rating'=>is_numeric($row['rating']??null)?max(0,min(10,(float)$row['rating'])):0,'epg_id'=>$kind==='live'?self::text($row['epg_channel_id']??''):null];
    }
    public static function episode(array $row,array $series,int $season,int $position): array {
        $episode=self::item('episode',array_replace($row,['stream_id'=>$row['id']??$row['stream_id']??null]),$position);
        $episode['parent']=$series['id'];$episode['categories']=$series['categories'];$episode['season']=self::number($row['season']??$season);$episode['episode']=self::number($row['episode_num']??0);if($episode['episode']<1)throw new \RuntimeException('MIRROR_SOURCE_EPISODE');return $episode;
    }
    private static function number(mixed $value): int {if(!is_scalar($value)||!preg_match('/^[0-9]{1,5}$/D',(string)$value))throw new \RuntimeException('MIRROR_SOURCE_EPISODE');return (int)$value;}
    public static function hash(array $item): string {$out=array_intersect_key($item,array_flip(['kind','id','name','year','tmdb_id','parent','season','episode']));return hash('sha256',json_encode($out,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}
}
