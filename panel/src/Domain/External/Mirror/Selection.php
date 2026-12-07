<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** Source filters never turn an empty or stale selection into an all import. */
final class Selection {
    public const TYPES=['live','movie','series'];
    public static function normalizeTypes(mixed $types): array {
        if(!is_array($types)||!array_is_list($types)||!$types||count($types)>3||count(array_unique($types,SORT_REGULAR))!==count($types))throw new \RuntimeException('MIRROR_CONTENT_TYPES');
        foreach($types as $type)if(!is_string($type)||!in_array($type,self::TYPES,true))throw new \RuntimeException('MIRROR_CONTENT_TYPES');
        return array_values(array_intersect(self::TYPES,$types));
    }
    public static function normalizeFilter(mixed $filter): array {
        if(!is_array($filter)||array_diff(array_keys($filter),self::TYPES))throw new \RuntimeException('MIRROR_CATEGORY_FILTER');$out=[];
        foreach(self::TYPES as $kind){$ids=$filter[$kind]??null;
            if($ids!==null){if(!is_array($ids)||!array_is_list($ids)||count($ids)>500)throw new \RuntimeException('MIRROR_CATEGORY_FILTER');$seen=[];
                foreach($ids as $id){if(!is_string($id)||!preg_match('/^(?:0|[1-9][0-9]{0,17})$/D',$id)||isset($seen[$id]))throw new \RuntimeException('MIRROR_CATEGORY_FILTER');$seen[$id]=true;}
            }$out[$kind]=$ids;
        }return $out;
    }
    public static function matches(string $kind,array $item,array $filter): bool {
        $ids=$filter[$kind]??null;if($ids===null)return true;
        return (bool)array_intersect($item['categories']?:['0'],$ids);
    }
    /** Classify membership before parsing unrelated names/artwork/metadata. */
    public static function rawMatches(string $kind,array $row,array $filter,bool $category=false): bool {
        $selected=$filter[$kind]??null;if($selected===null)return true;
        if($category){$raw=$row['category_id']??null;if(!is_scalar($raw)||!preg_match('/^[0-9]{1,18}$/D',(string)$raw))return false;$id=ltrim((string)$raw,'0');return in_array($id===''?'0':$id,$selected,true);}
        $ids=[];foreach((array)($row['category_ids']??[$row['category_id']??null]) as $id)if(is_scalar($id)&&preg_match('/^[1-9][0-9]{0,17}$/D',(string)$id))$ids[]=(string)$id;
        return (bool)array_intersect($ids?:['0'],$selected);
    }
    public static function category(string $kind,array $row,int $position): array {
        if(($row['category_id']??null)===0||($row['category_id']??null)==='0')return ['kind'=>'category_'.$kind,'id'=>'0','name'=>Normalizer::text($row['category_name']??'Uncategorized'),'position'=>$position,'parent'=>null];
        return Normalizer::category($kind,$row,$position);
    }
    public static function options(Client $client,array $types): array {
        $types=self::normalizeTypes($types);$client->authenticate(false);$categories=array_fill_keys(self::TYPES,[]);$total=0;$bytes=0;
        foreach(self::TYPES as $kind){if(!in_array($kind,$types,true))continue;
            $rows=$client->request(match($kind){'live'=>'get_live_categories','movie'=>'get_vod_categories','series'=>'get_series_categories'});
            if(!array_is_list($rows)||count($rows)>200000)throw new \RuntimeException('MIRROR_SOURCE_SIZE');$seen=[];
            foreach($rows as $position=>$row){if(!is_array($row))throw new \RuntimeException('MIRROR_SOURCE_FORMAT');$item=self::category($kind,$row,$position+1);
                if(isset($seen[$item['id']]))throw new \RuntimeException('MIRROR_SOURCE_DUPLICATE_ID');$seen[$item['id']]=true;
                $safe=['id'=>$item['id'],'name'=>$item['name'],'position'=>$item['position']];$bytes+=strlen(json_encode($safe,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                if(++$total>20000||$bytes>4*1024*1024)throw new \RuntimeException('MIRROR_SOURCE_SIZE');$categories[$kind][]=$safe;
            }
            if(!isset($seen['0'])){$safe=['id'=>'0','name'=>'Uncategorized','position'=>count($rows)+1];$bytes+=strlen(json_encode($safe));if(++$total>20000||$bytes>4*1024*1024)throw new \RuntimeException('MIRROR_SOURCE_SIZE');$categories[$kind][]=$safe;}
        }return ['categories'=>$categories];
    }
}
