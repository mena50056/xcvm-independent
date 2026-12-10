<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** Resumable chunks; only normalized allowlisted metadata enters private snapshots. */
final class Engine {
    private const CONTENT=['category_live','category_movie','category_series','series','live','movie','episode'];
    public function __construct(private Store $store,private \PDO $pdo,private mixed $clients=null,private mixed $artworks=null,private mixed $notify=null,private mixed $policy=null) {}
    private function client(array $source): Client {return $this->clients?($this->clients)($this->store->secret($source)):new Client($this->store->secret($source));}
    public function work(float $seconds=40.0,int $maxItems=200): ?array {
        $job=$this->store->next();if(!$job)return null;$deadline=microtime(true)+max(1,min(45,$seconds));
        try{
            $source=$this->store->source((int)$job['source_id']);if((int)$job['revision']!==(int)$source['revision'])throw new \RuntimeException('MIRROR_PLAN_STALE');
            $forced=$job['operation']!=='preview'&&$this->policy&&($this->policy)();
            if($forced&&!$this->store->additionConfigured($job))throw new \RuntimeException('MIRROR_PROXY_REQUIRED');
            $this->store->change($job['id'],['state'=>'running','error'=>null]);$client=$this->client($source);
            if($job['phase']==='discover')$this->discover($job,$client,$deadline);
            $job=$this->store->rawJob($job['id']);
            // Every resumed legacy job passes this gate before constructing a
            // writer or touching content, bouquets, artwork or their caches.
            if($job['operation']!=='preview'&&in_array($job['phase'],['review_categories','preflight','content','catalog_cache','artwork','final_cache'],true)){
                // Frozen selections do not need a full-catalogue scan every
                // 200-item tick. Persist their nonsecret summary once per job.
                $counts=json_decode($job['counts'],true)?:$this->counts($job['snapshot']);
                if(!array_key_exists('included',$counts)){
                    $selection=$this->store->additionSelection($job);$counts['included']=$selection['included'];$counts['excluded']=$selection['excluded'];$counts['copied']??=0;
                    foreach(ImportOptions::KINDS as $kind)$counts['included_'.$kind]=$selection['kinds'][$kind]['included'];
                    $this->store->change($job['id'],['counts'=>$counts]);$job=$this->store->rawJob($job['id']);
                }
                if((int)$counts['included']===0){$counts['copied']=0;$this->store->change($job['id'],['done'=>(int)$job['total']]);$this->store->finish($job,$counts);return $this->store->publicJob($this->store->rawJob($job['id']));}
                if(!$this->store->prepareCategoryReview($job['id'],$this->pdo))return $this->store->publicJob($this->store->rawJob($job['id']));
                $job=$this->store->rawJob($job['id']);
                if($job['phase']!=='preflight'&&empty($counts['_preflight_complete'])){
                    $contentTotal=0;foreach(ImportOptions::KINDS as $kind)$contentTotal+=(int)($counts[$kind]??0);
                    $resume=['phase'=>$job['phase']==='review_categories'?'content':$job['phase'],'cursor'=>json_decode($job['cursor'],true)?:[],'done'=>(int)$job['done'],'total'=>(int)$job['total']];
                    $this->store->change($job['id'],['phase'=>'preflight','cursor'=>['stage'=>'addition','kind'=>0,'offset'=>0,'proxy_safe'=>true,'resume'=>$resume],'done'=>0,'total'=>2*$contentTotal+(int)($counts['categories']??0)]);
                    $job=$this->store->rawJob($job['id']);
                }
                if($job['phase']==='preflight'&&microtime(true)<$deadline)$this->preflight($job,$source,$deadline,$maxItems,$forced);
                $job=$this->store->rawJob($job['id']);$counts=json_decode($job['counts'],true)?:[];
                // Every included delivery profile was checked by the bounded
                // addition stage. A later policy change still blocks Direct
                // immediately, without rescanning 50,000 immutable profiles.
                if($forced&&$job['phase']!=='preflight'&&empty($counts['_preflight_proxy_safe']))throw new \RuntimeException('MIRROR_PROXY_REQUIRED');
            }
            if($job['phase']==='content'&&microtime(true)<$deadline)$this->content($job,$source,$client,$deadline,$maxItems);
            $job=$this->store->rawJob($job['id']);
            if($job['phase']==='catalog_cache'&&microtime(true)<$deadline)$this->cache($job,$source,$deadline,$maxItems);
            $job=$this->store->rawJob($job['id']);
            if($job['phase']==='artwork'&&microtime(true)<$deadline)$this->artwork($job,$source,$deadline,min(20,$maxItems));
            $job=$this->store->rawJob($job['id']);
            if($job['phase']==='final_cache'&&microtime(true)<$deadline)$this->cache($job,$source,$deadline,$maxItems);
        }catch(\Throwable $error){$message=$error->getMessage();$code=preg_match('/^MIRROR_[A-Z0-9_]{1,65}$/D',$message)?$message:($error instanceof \PDOException?'MIRROR_TARGET_WRITE':'MIRROR_JOB_FAILED');$this->store->fail($job,$code);}
        return $this->store->publicJob($this->store->rawJob($job['id']));
    }
    private function discover(array $job,Client $client,float $deadline): void {
        $cursor=json_decode($job['cursor'],true)?:[];$step=(int)($cursor['step']??0);$options=Store::options($job);$types=$options['content_types'];$filter=$options['category_filter'];
        if(!isset($cursor['source_meta'])){$cursor['source_meta']=$client->authenticate(in_array('live',$types,true)&&$filter['live']!==[]);$this->store->change($job['id'],['source_meta'=>$cursor['source_meta']]);}
        $operations=[['get_live_categories','category_live'],['get_vod_categories','category_movie'],['get_series_categories','category_series'],['get_live_streams','live'],['get_vod_streams','movie'],['get_series','series']];
        while($step<6&&microtime(true)<$deadline){
            [$operation,$kind]=$operations[$step];$category=str_starts_with($kind,'category_');$type=$category?substr($kind,9):$kind;
            if(!in_array($type,$types,true)||$filter[$type]===[]){$cursor['step']=++$step;$this->store->change($job['id'],['cursor'=>$cursor,'done'=>$step,'total'=>7]);continue;}
            $rows=$client->request($operation);if(!array_is_list($rows)||count($rows)>200000)throw new \RuntimeException('MIRROR_SOURCE_SIZE');
            $this->store->db->beginTransaction();try{foreach($rows as $i=>$row){if(!is_array($row))throw new \RuntimeException('MIRROR_SOURCE_FORMAT');if(!Selection::rawMatches($type,$row,$filter,$category))continue;$item=$category?Selection::category($type,$row,$i+1):Normalizer::item($kind,$row,$i+1);
                if($category){if($filter[$type]!==null&&!in_array($item['id'],$filter[$type],true))continue;if($item['parent']!==null&&$filter[$type]!==null&&!in_array($item['parent'],$filter[$type],true))$item['parent']=null;}
                elseif(!Selection::matches($type,$item,$filter))continue;
                if($kind==='live')$item['extension']=$cursor['source_meta']['output_format'];$this->store->record($job['snapshot'],$item);
            }$step++;$cursor['step']=$step;$this->store->change($job['id'],['cursor'=>$cursor,'done'=>$step,'total'=>7]);$this->store->db->commit();}catch(\Throwable $error){if($this->store->db->inTransaction())$this->store->db->rollBack();throw $error;}
        }
        if($step<6)return;
        $index=(int)($cursor['series_index']??0);$totalSeries=$this->store->count($job['snapshot'],'series');
        while($index<$totalSeries&&microtime(true)<$deadline){
            $series=$this->store->records($job['snapshot'],'series',$index,1)[0];$info=$client->request('get_series_info',['series_id'=>$series['id']]);if(!is_array($info['episodes']??null))throw new \RuntimeException('MIRROR_SOURCE_SERIES');
            $position=$this->store->count($job['snapshot'],'episode');$episodes=[];
            foreach($info['episodes'] as $season=>$rows){if(!is_array($rows)||!preg_match('/^[0-9]{1,5}$/D',(string)$season))throw new \RuntimeException('MIRROR_SOURCE_SERIES');foreach(array_values($rows) as $i=>$row){if(!is_array($row))throw new \RuntimeException('MIRROR_SOURCE_SERIES');if(!isset($row['episode_num']))$row['episode_num']=$row['episode_number']??$i+1;$episodes[]=Normalizer::episode($row,$series,(int)$season,++$position);if($position>500000)throw new \RuntimeException('MIRROR_SOURCE_SIZE');}}
            $this->store->db->beginTransaction();try{foreach($episodes as $episode)$this->store->record($job['snapshot'],$episode);$index++;$cursor['series_index']=$index;$this->store->change($job['id'],['cursor'=>$cursor,'done'=>6+$index,'total'=>7+$totalSeries]);$this->store->db->commit();}catch(\Throwable $error){if($this->store->db->inTransaction())$this->store->db->rollBack();throw $error;}
        }
        if($index<$totalSeries)return;
        $this->completeCategories($job['snapshot'],$types,$filter);$counts=$this->counts($job['snapshot']);$this->store->planReady($job,$counts);
        if($job['operation']!=='preview')$this->store->change($job['id'],['phase'=>'review_categories','cursor'=>[],'done'=>0,'total'=>array_sum($counts)]);
    }
    private function completeCategories(string $snapshot,array $types,array $filter): void {
        foreach(['live','movie','series'] as $kind){
            if(!in_array($kind,$types,true))continue;
            $known=[];$parents=[];$position=0;foreach($this->store->records($snapshot,'category_'.$kind,0,200000) as $category){$known[$category['id']]=true;$parents[$category['id']]=$category['parent'];$position=max($position,$category['position']);}
            foreach($this->store->records($snapshot,'category_'.$kind,0,200000) as $category)if($category['parent']!==null&&!isset($known[$category['parent']])){$category['parent']=null;$parents[$category['id']]=null;$q=$this->store->db->prepare('UPDATE records SET data=? WHERE job_id=? AND kind=? AND external_id=?');$q->execute([Store::json($category),$snapshot,'category_'.$kind,$category['id']]);}
            foreach($parents as $id=>$parent){$seen=[];while($parent!==null&&isset($parents[$parent])){if(isset($seen[$parent])||$parent===$id)throw new \RuntimeException('MIRROR_SOURCE_CATEGORY');$seen[$parent]=true;$parent=$parents[$parent];}}
            $offset=0;do{$rows=$this->store->records($snapshot,$kind,$offset,1000);foreach($rows as $item)foreach($item['categories']?:['0'] as $category)if(($filter[$kind]===null||in_array($category,$filter[$kind],true))&&!isset($known[$category])){$this->store->record($snapshot,['kind'=>'category_'.$kind,'id'=>$category,'name'=>$category==='0'?'Uncategorized':'Category #'.$category,'position'=>++$position,'parent'=>null]);$known[$category]=true;}$offset+=count($rows);}while(count($rows)===1000);
            if($filter[$kind]!==null&&in_array('0',$filter[$kind],true)&&!isset($known['0']))$this->store->record($snapshot,['kind'=>'category_'.$kind,'id'=>'0','name'=>'Uncategorized','position'=>++$position,'parent'=>null]);
        }
    }
    private function counts(string $snapshot): array {$counts=[];foreach(['live','movie','series','episode'] as $kind)$counts[$kind]=$this->store->count($snapshot,$kind);$counts['categories']=0;foreach(['live','movie','series'] as $kind)$counts['categories']+=$this->store->count($snapshot,'category_'.$kind);return $counts;}
    private static function included(array $addition): bool {return ($addition['profile']['include']??true)!==false;}
    private function selectionCounts(array $job,array $cursor): array {
        $selection=$this->store->additionSelection($job);$out=['included'=>$selection['included'],'excluded'=>$selection['excluded'],'copied'=>0];$currentKind=(int)($cursor['kind']??0);$currentOffset=(int)($cursor['offset']??0);
        foreach(ImportOptions::KINDS as $kind){$out['included_'.$kind]=$selection['kinds'][$kind]['included'];$offset=0;$kindPosition=array_search($kind,self::CONTENT,true);if($kindPosition>$currentKind||($kindPosition===$currentKind&&$currentOffset===0))continue;do{$rows=$this->store->records($job['snapshot'],$kind,$offset,1000);foreach($rows as $i=>$item){if($kindPosition===$currentKind&&$offset+$i>=$currentOffset)break;if(self::included($this->store->additionOptions($job,$kind,$item['id'])))$out['copied']++;}$offset+=count($rows);}while(count($rows)===1000&&($kindPosition<$currentKind||$offset<$currentOffset));}
        return $out;
    }
    private function preflight(array $job,array $source,float $deadline,int $maxItems,bool $forced): void {
        $cursor=json_decode($job['cursor'],true)?:[];$resume=$cursor['resume']??null;$stage=$cursor['stage']??null;
        if(!is_array($resume)||!in_array($resume['phase']??null,['content','catalog_cache','artwork','final_cache'],true)||!is_array($resume['cursor']??null)||!in_array($stage,['addition','identity'],true))throw new \RuntimeException('MIRROR_ADDITION_STATE');
        // Read-only validation can scan more than a write batch. At 200 rows
        // every five seconds, two passes over 58,000 items otherwise add an
        // artificial 48-minute wait before any import can begin.
        $counts=json_decode($job['counts'],true)?:[];$done=(int)$job['done'];$processed=0;$limit=min(2000,max(1,$maxItems)*10);$writer=null;
        $contentTotal=0;foreach(ImportOptions::KINDS as $kind)$contentTotal+=(int)($counts[$kind]??0);
        if($forced&&empty($cursor['proxy_safe']))throw new \RuntimeException('MIRROR_PROXY_REQUIRED');
        while($processed<$limit&&microtime(true)<$deadline){
            if($stage==='addition'){
                $chunk=$this->store->addition()->preflightChunk($job,$this->pdo,$cursor,$deadline,$limit-$processed,$forced);
                $cursor['proxy_safe']=$chunk['proxy_safe'];
            }else{
                $writer??=new Importer($this->pdo,$source['uuid']);
                $chunk=$writer->preflightChunk($this->store,$job['snapshot'],$source['name'],$job['id'],Store::options($job)['name_rules'],$cursor,$deadline,$limit-$processed);
            }
            $cursor['kind']=$chunk['kind'];$cursor['offset']=$chunk['offset'];$processed+=$chunk['processed'];$done+=$chunk['processed'];
            if($chunk['complete']){
                if($stage==='addition'){$stage=$cursor['stage']='identity';$cursor['kind']=$cursor['offset']=0;$done=$contentTotal;}
                else{
                    $counts['_preflight_complete']=true;$counts['_preflight_proxy_safe']=$cursor['proxy_safe'];
                    $this->store->change($job['id'],['phase'=>$resume['phase'],'cursor'=>$resume['cursor'],'done'=>$resume['done'],'total'=>$resume['total'],'counts'=>$counts]);
                    return;
                }
            }
            // A persisted page boundary survives process exit or systemd's
            // timeout; no target category, content or bouquet has been written.
            $this->store->change($job['id'],['cursor'=>$cursor,'done'=>$done]);
            if(!$chunk['complete']&&$chunk['processed']===0)return;
        }
    }
    private function content(array $job,array $source,Client $client,float $deadline,int $maxItems): void {
        $cursor=json_decode($job['cursor'],true)?:[];$kindIndex=(int)($cursor['kind']??0);$offset=(int)($cursor['offset']??0);
        $writer=new Importer($this->pdo,$source['uuid']);$processed=0;$ids=[];$options=Store::options($job);$rules=$options['name_rules'];$filter=$options['category_filter'];
        $counts=json_decode($job['counts'],true)?:$this->counts($job['snapshot']);if(($kindIndex===0&&$offset===0)||!isset($counts['included'])){if(!isset($counts['included']))$counts=array_replace($counts,$this->selectionCounts($job,$cursor));$total=0;foreach(['live','movie','series','episode','categories'] as $countKind)$total+=(int)($counts[$countKind]??0);$this->store->change($job['id'],['counts'=>$counts,'total'=>$total]);}
        while($kindIndex<count(self::CONTENT)&&$processed<$maxItems&&microtime(true)<$deadline){
            $kind=self::CONTENT[$kindIndex];$rows=$this->store->records($job['snapshot'],$kind,$offset,min(100,$maxItems-$processed));
            if(!$rows){$kindIndex++;$offset=0;continue;}
            foreach($rows as $item){if($processed>0&&microtime(true)>=$deadline)break;$content=in_array($kind,ImportOptions::KINDS,true);$addition=$content?$this->store->additionOptions($job,$kind,$item['id']):[];
                $copy=$content?self::included($addition):$this->store->additionCategoryRequired($job,$item,$this->pdo);
                if($copy){$item=$this->store->approvedItem($job['id'],$item);$id=$writer->upsert($item,$client,$rules,$filter,$addition);if($content)$counts['copied']++;if(in_array($kind,['live','movie','episode'],true))$ids[]=$id;}
                $offset++;$processed++;$this->store->change($job['id'],['cursor'=>['kind'=>$kindIndex,'offset'=>$offset],'done'=>(int)$job['done']+$processed,'counts'=>$counts]);}
        }
        if($ids&&$this->notify)($this->notify)($ids,null);
        if($kindIndex<count(self::CONTENT)){$this->store->change($job['id'],['cursor'=>['kind'=>$kindIndex,'offset'=>$offset]]);return;}
        foreach(['live','movie','series'] as $kind)foreach($this->store->records($job['snapshot'],'category_'.$kind,0,200000) as $category)if($this->store->additionCategoryRequired($job,$category,$this->pdo))$writer->parent($category);
        $lists=[];$preserve=[];foreach(['live','movie','series'] as $kind){$lists[$kind]=[];$preserve[$kind]=[];$offset=0;do{$rows=$this->store->records($job['snapshot'],$kind,$offset,1000);foreach($rows as $item){$included=self::included($this->store->additionOptions($job,$kind,$item['id']));$mapping=$writer->mapping($kind,$item['id']);if(!$included){if($mapping)$preserve[$kind][]=(int)$mapping['target_id'];continue;}if(!$mapping)throw new \RuntimeException('MIRROR_MAPPING_MISSING');if($writer->usesSourceBouquet($item))$lists[$kind][]=(int)$mapping['target_id'];}$offset+=count($rows);}while(count($rows)===1000);}
        $bouquet=$writer->bouquet($source['name'],$lists,$options['content_types'],$filter,$preserve);
        $counts['bouquet_id']=$bouquet;$this->store->change($job['id'],['phase'=>'catalog_cache','cursor'=>[],'done'=>0,'total'=>$counts['live']+$counts['movie']+$counts['series']+$counts['episode'],'counts'=>$counts]);
    }
    private function artwork(array $job,array $source,float $deadline,int $maxItems): void {
        $writer=new Importer($this->pdo,$source['uuid']);$cursor=json_decode($job['cursor'],true)?:[];$kindIndex=(int)($cursor['kind']??0);$offset=(int)($cursor['offset']??0);$processed=0;$kinds=['series','movie','episode'];$artwork=$this->artworks?($this->artworks)():new TmdbArtwork();$counts=json_decode($job['counts'],true)?:[];$rules=Store::options($job)['name_rules'];
        $changed=[];$changedSeries=[];$missingKey=false;$attempts=0;$attemptBudget=false;$scanBudget=min(200,max(1,$maxItems)*10);
        while($kindIndex<3&&$processed<$scanBudget&&microtime(true)<$deadline){
            $kind=$kinds[$kindIndex];$rows=$this->store->records($job['snapshot'],$kind,$offset,min(50,$scanBudget-$processed));if(!$rows){$kindIndex++;$offset=0;continue;}
            foreach($rows as $item){if($processed>0&&microtime(true)>=$deadline)break;
                $addition=$this->store->additionOptions($job,$kind,$item['id']);
                if(self::included($addition)&&$writer->needsArtwork($item)){if($attempts>=$maxItems){$attemptBudget=true;break;}$attempts++;$matching=$writer->matchingItem($item,$addition);$context=[];if($kind==='episode'){$parent=$this->store->recordById($job['snapshot'],'series',$item['parent']);$parentAddition=$this->store->additionOptions($job,'series',$item['parent']);$parent=$writer->matchingItem($parent,$parentAddition);$context=['parent'=>$parent,'tmdb_id'=>array_key_exists('tmdb_id',$addition['profile']??[])?($matching['tmdb_id']??null):$writer->seriesTmdb($item['parent']),'season'=>$item['season'],'episode'=>$item['episode']];}$art=$artwork->resolve($kind,$matching,$context);if(($art['state']??null)==='missing_key'){$missingKey=true;break;} $writer->artwork($item,$art,$rules,$addition);$mapping=$writer->mapping($kind,$item['id']);if($kind==='series')$changedSeries[]=(int)$mapping['target_id'];else $changed[]=(int)$mapping['target_id'];$state=($art['state']??null)==='matched'?'matched':'pending';$counts['artwork_'.$state]=(int)($counts['artwork_'.$state]??0)+1;}
                $offset++;$processed++;$this->store->change($job['id'],['cursor'=>['kind'=>$kindIndex,'offset'=>$offset],'done'=>(int)$job['done']+$processed,'counts'=>$counts]);
            }
            if($missingKey||$attemptBudget)break;
        }
        if(($changed||$changedSeries)&&$this->notify)($this->notify)($changed,null,$changedSeries);
        if($missingKey){$eligible=isset($counts['included'])?(int)$counts['included_movie']+(int)$counts['included_series']+(int)$counts['included_episode']:(int)$job['total'];$counts['artwork_pending']=max((int)($counts['artwork_pending']??0),$eligible-(int)($counts['artwork_matched']??0));$kindIndex=3;}
        if($kindIndex<3){$this->store->change($job['id'],['cursor'=>['kind'=>$kindIndex,'offset'=>$offset]]);return;}
        $this->store->change($job['id'],['phase'=>'final_cache','cursor'=>[],'counts'=>$counts,'done'=>0,'total'=>$counts['live']+$counts['movie']+$counts['series']+$counts['episode']]);
    }
    private function cache(array $job,array $source,float $deadline,int $maxItems): void {
        $writer=new Importer($this->pdo,$source['uuid']);$cursor=json_decode($job['cursor'],true)?:[];$kindIndex=(int)($cursor['kind']??0);$offset=(int)($cursor['offset']??0);$counts=json_decode($job['counts'],true)?:[];$kinds=['live','movie','episode','series'];$processed=0;
        if(empty($cursor['maps'])){if($this->notify)($this->notify)([],(int)$counts['bouquet_id']);$cursor['maps']=true;$this->store->change($job['id'],['cursor'=>$cursor]);}
        while($kindIndex<4&&$processed<$maxItems&&microtime(true)<$deadline){$kind=$kinds[$kindIndex];$rows=$this->store->records($job['snapshot'],$kind,$offset,min(100,$maxItems-$processed));if(!$rows){$kindIndex++;$offset=0;continue;}$ids=[];foreach($rows as $item){if(!self::included($this->store->additionOptions($job,$kind,$item['id'])))continue;$mapping=$writer->mapping($kind,$item['id']);if(!$mapping)throw new \RuntimeException('MIRROR_MAPPING_MISSING');$ids[]=(int)$mapping['target_id'];}
            if($ids&&$this->notify)($this->notify)($kind==='series'?[]:$ids,null,$kind==='series'?$ids:[]);$offset+=count($rows);$processed+=count($rows);$this->store->change($job['id'],['cursor'=>['kind'=>$kindIndex,'offset'=>$offset,'maps'=>true],'done'=>(int)$job['done']+$processed]);}
        if($kindIndex<4){$this->store->change($job['id'],['cursor'=>['kind'=>$kindIndex,'offset'=>$offset,'maps'=>true]]);return;}
        if($job['phase']==='catalog_cache')$this->store->change($job['id'],['phase'=>'artwork','cursor'=>[],'done'=>0,'total'=>$counts['movie']+$counts['series']+$counts['episode']]);else $this->store->finish($job,$counts);
    }
}
