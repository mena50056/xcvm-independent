<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

use XcVm\Core\Cache\FileCache;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\Stream\StreamCacheBuilder;

/** Read current membership, publish caches atomically; never rewrite customer rows. */
final class CacheInvalidator {
    public static function refresh(\PDO $pdo,object $db,array $ids,?int $bouquet,array $seriesIds=[]): void {
        if(!SettingsManager::get('enable_cache'))return;
        $cache=new FileCache(CACHE_TMP_PATH);
        if($bouquet!==null)self::catalog($pdo,$cache,$bouquet);
        if($ids){$ids=array_values(array_unique(array_map('intval',$ids)));$rows=StreamCacheBuilder::streamRows($db,$ids);if($rows===null)throw new \RuntimeException('MIRROR_CACHE_FAILED');$map=$cache->get('bouquet_map');$map=is_array($map)?$map:[];$servers=StreamCacheBuilder::serverMap($db,$ids);foreach($rows as $row)if(!StreamCacheBuilder::write((int)$row['id'],StreamCacheBuilder::entry($row,$map[(int)$row['id']]??[],$servers[(int)$row['id']]??[])))throw new \RuntimeException('MIRROR_CACHE_FAILED');}
        if($seriesIds)self::series($pdo,$seriesIds);
    }
    private static function catalog(\PDO $pdo,FileCache $cache,int $bouquet): void {
        // The maps are themselves large. Do not also materialize every SQL
        // row (or MySQL's buffered result) beside them in a 512M worker.
        $keyed=[];foreach(self::rows($pdo,'SELECT *,IF(bouquet_order>0,bouquet_order,999) AS `order` FROM bouquets ORDER BY `order`,id') as $row)$keyed[(int)$row['id']]=$row;
        $streamCats=[];foreach(self::rows($pdo,'SELECT id,category_id FROM streams') as $row)$streamCats[(int)$row['id']]=json_decode((string)$row['category_id'],true)?:[];
        $seriesCats=[];foreach(self::rows($pdo,'SELECT id,category_id FROM streams_series') as $row)$seriesCats[(int)$row['id']]=json_decode((string)$row['category_id'],true)?:[];
        $episodes=[];$seriesMap=[];foreach(self::rows($pdo,'SELECT series_id,stream_id FROM streams_episodes WHERE stream_id IS NOT NULL AND series_id IS NOT NULL ORDER BY id') as $row){$episodes[(int)$row['series_id']][]=(int)$row['stream_id'];$seriesMap[(int)$row['stream_id']]=(int)$row['series_id'];}
        $map=[];$categoryMap=[];$channelOrder=[];$seriesOrder=[];
        foreach($keyed as $id=>$row){$categories=[];foreach(['bouquet_channels','bouquet_movies','bouquet_radios'] as $field)foreach(json_decode((string)$row[$field],true)?:[] as $stream){$stream=(int)$stream;if($stream<1)continue;$map[$stream][]=$id;$channelOrder[]=$stream;foreach($streamCats[$stream]??[] as $category)$categories[(int)$category]=true;}foreach(json_decode((string)$row['bouquet_series'],true)?:[] as $show){$show=(int)$show;$seriesOrder[]=$show;foreach($seriesCats[$show]??[] as $category)$categories[(int)$category]=true;foreach($episodes[$show]??[] as $stream){$map[$stream][]=$id;$channelOrder[]=$stream;}}$categoryMap[$id]=array_keys($categories);}
        unset($streamCats,$episodes);
        // Existing unrelated IDs keep their relative order; new owned IDs follow
        // their bouquet lists. Runtime-specific source ordering is applied again
        // by CatalogMirrorOrder in each catalogue consumer.
        $ownedStreams=[];$ownedSeries=[];foreach(self::rows($pdo,'SELECT kind,target_id FROM catalog_mirror_items WHERE source_uuid=(SELECT source_uuid FROM catalog_mirror_items WHERE kind="bouquet" AND target_id=? LIMIT 1)',[$bouquet]) as $item){if(in_array($item['kind'],['live','movie','episode'],true))$ownedStreams[(int)$item['target_id']]=true;if($item['kind']==='series')$ownedSeries[(int)$item['target_id']]=true;}
        $previous=$cache->get('channel_order');if(is_array($previous))$channelOrder=self::ordered($previous,$channelOrder,$ownedStreams);
        $previous=$cache->get('series_order');if(is_array($previous))$seriesOrder=self::ordered($previous,$seriesOrder,$ownedSeries);
        unset($previous,$ownedStreams,$ownedSeries);
        foreach($map as &$ids)$ids=array_values(array_unique($ids));unset($ids);
        $categories=[];foreach(self::rows($pdo,'SELECT * FROM streams_categories ORDER BY cat_order,id') as $row)$categories[(int)$row['id']]=$row;
        self::publish($cache,'bouquets',BouquetService::fromRows($keyed));unset($keyed);
        self::publish($cache,'categories',$categories);unset($categories);
        self::publish($cache,'bouquet_map',$map);
        self::publish($cache,'category_map',$categoryMap);unset($categoryMap);
        self::publish($cache,'channel_order',array_values(array_unique($channelOrder)));unset($channelOrder);
        self::publish($cache,'series_order',array_values(array_unique($seriesOrder)));unset($seriesOrder);
        if(!BouquetService::writeMapShards($cache,$map)||!FileCache::writeAtomic(SERIES_TMP_PATH.'series_map',igbinary_serialize($seriesMap))||!FileCache::writeAtomic(SERIES_TMP_PATH.'series_categories',igbinary_serialize($seriesCats)))throw new \RuntimeException('MIRROR_CACHE_FAILED');
    }
    private static function publish(FileCache $cache,string $key,array $value): void {if(!$cache->set($key,$value))throw new \RuntimeException('MIRROR_CACHE_FAILED');}
    /** Restore the caller's connection setting even when a read/write fails. */
    private static function rows(\PDO $pdo,string $sql,array $parameters=[]): \Generator {
        $buffered=null;$statement=null;
        try{
            if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql'){$buffered=(bool)$pdo->getAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);if(!$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false))throw new \RuntimeException('MIRROR_CACHE_FAILED');}
            $statement=$pdo->prepare($sql);$statement->execute($parameters);
            while($row=$statement->fetch(\PDO::FETCH_ASSOC))yield $row;
        }finally{
            try{if($statement)$statement->closeCursor();}
            finally{if($buffered!==null)$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);}
        }
    }
    private static function ordered(array $previous,array $current,array $owned): array {$base=[];$at=null;foreach($previous as $id){$id=(int)$id;if(isset($owned[$id])){$at??=count($base);}else $base[]=$id;}$insert=[];foreach($current as $id)if(isset($owned[(int)$id]))$insert[]=(int)$id;array_splice($base,$at??count($base),0,array_values(array_unique($insert)));return $base;}
    private static function series(\PDO $pdo,array $ids): void {
        $ids=array_values(array_filter(array_unique(array_map('intval',$ids)),static fn($v)=>$v>0));if(!$ids)return;$marks=implode(',',array_fill(0,count($ids),'?'));$q=$pdo->prepare('SELECT * FROM streams_series WHERE id IN ('.$marks.')');$q->execute($ids);foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)if(!FileCache::writeAtomic(SERIES_TMP_PATH.'series_'.(int)$row['id'],igbinary_serialize($row)))throw new \RuntimeException('MIRROR_CACHE_FAILED');
        $q=$pdo->prepare('SELECT series_id,stream_id,season_num,episode_num FROM streams_episodes WHERE series_id IN ('.$marks.') ORDER BY series_id,season_num,episode_num,id');$q->execute($ids);$groups=[];foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $row)$groups[(int)$row['series_id']][(int)$row['season_num']][]=['episode_num'=>(int)$row['episode_num'],'stream_id'=>(int)$row['stream_id']];
        foreach($ids as $id){$seasons=$groups[$id]??[];if(class_exists(\XcVm\Domain\External\CatalogMirrorOrder::class))$seasons=\XcVm\Domain\External\CatalogMirrorOrder::grouped($seasons,$pdo);if(!FileCache::writeAtomic(SERIES_TMP_PATH.'episodes_'.$id,igbinary_serialize($seasons)))throw new \RuntimeException('MIRROR_CACHE_FAILED');}
    }
}
