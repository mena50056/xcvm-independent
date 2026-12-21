<?php
declare(strict_types=1);
namespace XcVm\Domain\External;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\External\Mirror\{Store,Engine,Client,NameRules,Selection,ImportOptions,TmdbArtwork};

/** Only these account-scoped commands are exported to the separate GUI. */
final class CatalogMirror {
    private static ?TmdbArtwork $artworkResolver = null;
    private static string $artworkSignature = '';
    private static function artwork(): TmdbArtwork {
        $settings=SettingsManager::getAll();$signature=hash('sha256',serialize([$settings['tmdb_api_key']??'',$settings['tmdb_language']??'']));
        $retry=self::$artworkResolver?->deferredUntil();
        if(self::$artworkResolver===null||self::$artworkSignature!==$signature||($retry!==null&&$retry<=time())){self::$artworkResolver=new TmdbArtwork(null,$settings);self::$artworkSignature=$signature;}
        return self::$artworkResolver;
    }
    private static function gate(): void {if(!Authorization::isFullAdmin())throw new \RuntimeException('MIRROR_FORBIDDEN');}
    private static function store(): Store {if(defined('HORUS_FULL_UI')||!defined('MAIN_HOME')||!extension_loaded('pdo_sqlite')||!extension_loaded('sodium'))throw new \RuntimeException('MIRROR_MAIN_REQUIRED');$state=(string)getenv('XCVM_LAB_STATE');if($state==='')$state=dirname(rtrim(MAIN_HOME,'/\\'),2).'/.runtime-state/main';return new Store(rtrim($state,'/\\').'/catalog-mirror');}
    private static function pdo(): \PDO {global $db;if(!isset($db->dbh)||!$db->dbh instanceof \PDO)throw new \RuntimeException('MIRROR_MYSQL_REQUIRED');return $db->dbh;}
    private static function forcedProxy(): bool {return (bool)self::pdo()->query('SELECT 1 FROM servers WHERE server_type=0 AND enabled=1 AND enable_proxy=1 LIMIT 1')->fetchColumn();}
    private static function importing(?int $sourceId=null): void {if(self::forcedProxy()&&($sourceId===null||!self::store()->addition()->sourceConfigured($sourceId)))throw new \RuntimeException('MIRROR_PROXY_REQUIRED');if(file_exists('/var/lib/xcvm-independent-updates/catalog-mirror.pause'))throw new \RuntimeException('MIRROR_MAINTENANCE_BUSY');}
    public static function overview(): array {self::gate();return ['sources'=>self::store()->overview(),'tmdb_ready'=>trim((string)SettingsManager::get('tmdb_api_key'))!=='','redirect_policy'=>['mode'=>'direct','source_visible'=>true,'forced_proxy'=>self::forcedProxy()]];}
    public static function save(array $input): array {self::gate();return self::store()->save($input);}
    public static function schedule(int $id,int $minutes): array {self::gate();return self::store()->schedule($id,$minutes);}
    public static function preview(int $id): array {self::gate();return self::store()->queue($id,'preview');}
    public static function start(int $id,string $planToken=''): array {self::gate();self::importing($id);return self::store()->queue($id,'import',$planToken);}
    public static function sync(int $id): array {self::gate();self::importing($id);return self::store()->queue($id,'sync');}
    public static function job(string $id): array {self::gate();$store=self::store();return $store->publicJob($store->rawJob($id));}
    public static function categoryReview(string $jobId,int $offset=0,int $limit=10): array {self::gate();return self::store()->categoryReview($jobId,$offset,$limit);}
    public static function approveCategories(string $jobId,array $decisions=[],bool $all=false,string $token=''): array {self::gate();$store=self::store();self::importing((int)$store->rawJob($jobId)['source_id']);return $store->approveCategories($jobId,$decisions,$all,$token,self::pdo());}
    public static function previewNames(array $input): array {self::gate();return NameRules::preview($input);}
    public static function additionChoices(): array {
        self::gate();$pdo=self::pdo();$servers=$pdo->query('SELECT id,server_name AS name,is_main,enabled,server_type,timeshift_only FROM servers ORDER BY is_main DESC,id')->fetchAll(\PDO::FETCH_ASSOC);
        foreach($servers as &$server)foreach(['id','is_main','enabled','server_type','timeshift_only'] as $key)$server[$key]=(int)$server[$key];unset($server);
        $choices=static function(string $sql)use($pdo):array{$rows=$pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);foreach($rows as &$row)$row['id']=(int)$row['id'];return $rows;};
        $categories=['live'=>[],'movie'=>[],'series'=>[]];foreach($pdo->query('SELECT id,category_type,category_name AS name FROM streams_categories ORDER BY cat_order,id')->fetchAll(\PDO::FETCH_ASSOC) as $row)if(isset($categories[$row['category_type']]))$categories[$row['category_type']][]=['id'=>(int)$row['id'],'name'=>$row['name']];
        return ['schema'=>ImportOptions::describe(),'servers'=>$servers,'transcode_profiles'=>$choices('SELECT profile_id AS id,profile_name AS name FROM profiles ORDER BY profile_id'),'categories'=>$categories,'bouquets'=>$choices('SELECT id,bouquet_name AS name FROM bouquets ORDER BY bouquet_order,id'),'epg'=>$choices('SELECT id,epg_name AS name FROM epg ORDER BY id'),'streams'=>$choices('SELECT id,stream_display_name AS name FROM streams WHERE type=1 ORDER BY id LIMIT 5000')];
    }
    public static function additionDraft(int $sourceId,string $jobId,string $token): array {self::gate();return self::store()->addition()->draft($sourceId,$jobId,$token);}
    public static function additionItems(array $input): array {self::gate();return self::store()->addition()->items($input,self::pdo());}
    public static function additionSave(array $input): array {self::gate();return self::store()->addition()->save($input,self::pdo());}
    public static function additionApply(string $draft,int $version): array {
        self::gate();if(file_exists('/var/lib/xcvm-independent-updates/catalog-mirror.pause'))throw new \RuntimeException('MIRROR_MAINTENANCE_BUSY');
        $store=self::store();$context=$store->addition()->validateDraft($draft,$version,self::pdo(),self::forcedProxy());
        return $store->queue((int)$context['source']['id'],'import',$context['preview']['token'],['draft'=>$draft,'version'=>$version]);
    }
    public static function categoryOptions(array $input): array {
        self::gate();$id=$input['id']??0;if(!is_int($id)||$id<0)throw new \RuntimeException('MIRROR_SOURCE_NOT_FOUND');
        $previous=[];$options=[];if($id>0){$store=self::store();$source=$store->source($id);$previous=$store->secret($source);$options=Store::options($source);}
        $url=$input['url']??($previous['url']??null);if(!is_string($url))throw new \RuntimeException('MIRROR_SOURCE_URL');$url=Client::url($url);
        $credentials=['url'=>$url];foreach(['username','password'] as $field){$value=$input[$field]??'';if(!is_string($value))throw new \RuntimeException('MIRROR_SOURCE_CREDENTIALS');if($value===''&&$id>0)$value=$previous[$field];if($value===''||strlen($value)>512||preg_match('/[\x00-\x1f\x7f]/',$value))throw new \RuntimeException('MIRROR_SOURCE_CREDENTIALS');$credentials[$field]=$value;}
        $types=Selection::normalizeTypes(array_key_exists('content_types',$input)?$input['content_types']:($options['content_types']??Selection::TYPES));
        return Selection::options(new Client($credentials),$types);
    }
    public static function work(int $limit=1): array {
        if(!defined('CATALOG_MIRROR_WORKER')||CATALOG_MIRROR_WORKER!==true||PHP_SAPI!=='cli'||getenv('HORUS_UI_GRANT'))throw new \RuntimeException('MIRROR_WORKER_ONLY');
        $store=self::store();$file=$store->directory.'/worker.lock';if(is_link($file))throw new \RuntimeException('MIRROR_STATE');$lock=fopen($file,'c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))return ['busy'=>true,'processed'=>0];chmod($file,0600);
        try{
            if(file_exists('/var/lib/xcvm-independent-updates/catalog-mirror.pause'))return ['maintenance'=>true,'processed'=>0];
            $notify=static function(array $ids,?int $bouquet,array $seriesIds=[]): void {
                global $db;
                if($ids){\XcVm\Domain\Stream\StreamProcess::updateStreams($ids);\XcVm\Core\Events\EventDispatcher::dispatch(new \XcVm\Core\Events\Stream\StreamsChangedEvent($ids));}
                \XcVm\Domain\External\Mirror\CacheInvalidator::refresh(self::pdo(),$db,$ids,$bouquet,$seriesIds);
            };
            $engine=new Engine($store,self::pdo(),null,static fn()=>self::artwork(),$notify,static fn()=>self::forcedProxy());$results=[];$deferred=null;
            for($i=0;$i<max(1,min(2,$limit));$i++){$job=$engine->work();if($job===null)break;$results[]=$job;if(($job['deferred_until']??0)>time()){$deferred=(int)$job['deferred_until'];break;}}
            // A finite drainer can stop instead of polling a delayed item in a
            // tight loop. The ordinary timer will resume it when it is due.
            return ['busy'=>false,'processed'=>$deferred===null?count($results):0,'jobs'=>$results]+($deferred===null?[]:['deferred_until'=>$deferred]);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}
