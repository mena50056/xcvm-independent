<?php
declare(strict_types=1);

namespace {
    $scenario = $argv[1] ?? 'all';
    if ($scenario !== 'all' && !str_starts_with($scenario, 'native-')) define('HORUS_FULL_UI', true);
}
namespace XcVm\Core\Cache {
    final class FileCache {
        public static array $calls = [];
        public static array $values = ['servers'=>[11=>['id'=>11,'decorated'=>true]], 'categories'=>[31=>['id'=>31,'category_type'=>'live']], 'replica_owned'=>false];
        public static function getCache(string $key, ?int $age = null): mixed { self::$calls[] = [$key,$age]; return self::$values[$key] ?? false; }
        public static function setCache(string $key, mixed $value): bool { self::$values[$key]=$value; return true; }
    }
}
namespace XcVm\Core\Cluster {
    final class ReplicaBoot {
        public static bool $enabled=false;
        public const WHEN_READY='ready';
        public static function active(): bool {return self::$enabled;}
        public static function wanted(): bool {return false;}
        public static function hybrid(): bool {return false;}
        public static function cached(string $name): array {return $name==='categories'?[31=>['id'=>31,'category_type'=>'live']]:[];}
    }
    final class ReplicaApply {
        public static function owns(string $section): bool {return false;}
        public static function catalogCache(string $section): ?array {\XcVm\Core\Cache\FileCache::getCache('replica_owned');return ReplicaBoot::active()?ReplicaBoot::cached($section):null;}
    }
    final class ReplicaEtagCache {public static function subscribe():void{}}
}
namespace XcVm\Core\Config {
    final class ConfigReader {public static function get(string $key):mixed{return 1;}public static function getAll():array{return ['server_id'=>1];}}
    final class SettingsRepository {public static function loaded():array{return SettingsManager::getAll();}public static function getAll():array{return ['on_demand_wait_time'=>15,'ffmpeg_cpu'=>'40','ffmpeg_gpu'=>'','default_timezone'=>'UTC'];}}
    final class SettingsManager {
        private static array $values=[];
        public static function set(array $value):void{self::$values=$value;}
        public static function get(string $key):mixed{return self::$values[$key]??null;}
        public static function getBool(string $key):bool{return (bool)(self::$values[$key]??false);}
        public static function getAll():array{return self::$values;}
        public static function update(string $key,mixed $value):void{throw new \RuntimeException('UNEXPECTED_SETTINGS_WRITE');}
    }
}
namespace XcVm\Streaming\Codec {
    final class FfmpegPaths {public static function resolve(mixed ...$args):void{}public static function probe():string{return '/fixture/probe';}public static function cpu():string{return '/fixture/ffmpeg';}public static function gpu():string{return '';}}
}
namespace XcVm\Core\Localization {final class Translator {public static function available():array{return ['en'];}}}
namespace XcVm\Infrastructure\Redis {final class RedisManager {public static function isConnected():bool{return false;}}}
namespace XcVm\Core\Events {final class EventDispatcher {public static function setInstance(self $instance):void{}public static function subscribe(string $class):void{}}}
namespace XcVm\Domain\Bouquet {final class BouquetService {public static int $calls=0;public static function getAll():array{self::$calls++;return [8=>['id'=>8,'streams'=>[1,3]]];}}}
namespace XcVm\Domain\User {
    final class UserRepository {
        public static int $calls=0;
        public static bool $revoked=false;
        public static function getRegisteredUserById(mixed $id):array{self::$calls++;if(self::$revoked)throw new \RuntimeException('FIXTURE_REVOKED');return ['id'=>(int)$id,'member_group_id'=>2,'version'=>self::$calls];}
    }
}
namespace XcVm\Core\Auth {
    final class AuthRepository {
        public static int $calls=0;
        public static function getPermissions(mixed $id):array{self::$calls++;return ['is_reseller'=>1];}
        public static function getGroupPermissions(mixed $id):array{self::$calls++;return ['all_reports'=>[]];}
    }
}
namespace XcVm\Domain\Server {function time():int{return $GLOBALS['fixtureNow']??\time();}}
namespace XcVm\Core\Init {
    function file_exists(string $path):bool{
        if(isset($GLOBALS['fixtureCronReconnect'])&&str_ends_with($path,'/crontab')){
            $GLOBALS['db']->dbh=$GLOBALS['fixtureCronReconnect'];unset($GLOBALS['fixtureCronReconnect']);
            \XcVm\Core\Cache\FileCache::$values['servers']=[22=>['id'=>22,'decorated'=>'reconnected']];
        }
        return \file_exists($path);
    }
}
namespace XcVm\Infrastructure\Bootstrap {
    final class DomainDatabaseWiring {
        public static function wire(object $db):void{
            \XcVm\Domain\Server\ServerRepository::setDb($db);
            \XcVm\Domain\Stream\CategoryService::setDb($db);
            \XcVm\Domain\User\ResellerAPI::setDb($db);
        }
    }
}
namespace XcVm\Infrastructure\Database {final class DatabaseFactory {public static function set(object $db):void{}}}
namespace XcVm\Core\Bootstrap {
    // Keep the actual kernel/pipeline and owned stages. Remove unrelated I/O stages.
    final class StageProfiles {public static function for(\XcVm\Core\Enum\BootContext $context,array $options):array{return $GLOBALS['fixtureStages'];}}
}
namespace {
    require dirname(__DIR__).'/panel/src/vendor/autoload.php';
    use XcVm\Core\Bootstrap\{BootKernel,BootStageInterface,BootState,UiBootstrapMetadata};
    use XcVm\Core\Bootstrap\Stage\{LegacyCoreStage,AdminApiStage,AdminGlobalsStage,ContainerPopulateStage};
    use XcVm\Core\Container\ServiceContainer;
    use XcVm\Core\Enum\BootContext;
    use XcVm\Core\Cache\FileCache;
    use XcVm\Core\Init\LegacyInitializer;
    use XcVm\Domain\Server\ServerRepository;
    use XcVm\Domain\Stream\CategoryService;
    use XcVm\Domain\User\{UserRepository,ResellerAPI};
    use XcVm\Infrastructure\Bootstrap\DomainDatabaseWiring;

    if($scenario==='all'){
        $cases=['hosted-boot','native-boot','hosted-empty-core','hosted-core-owner','hosted-core-reconnect','hosted-stage-alone','hosted-contexts','hosted-simple-parity','hosted-failure-retry','hosted-empty-simple','hosted-handle-change','hosted-reconnect','hosted-shape-fallback','hosted-time-mask','hosted-finally','hosted-nested','hosted-replica','hosted-fresh-identity'];
        $checks=0;
        foreach($cases as $case){
            $p=proc_open([PHP_BINARY,__FILE__,$case],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($p))throw new RuntimeException('CHILD_START');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            if(proc_close($p)!==0)throw new RuntimeException($case.': '.$out.' '.$err);
            $j=json_decode($out,true,32,JSON_THROW_ON_ERROR);if(empty($j['accepted']))throw new RuntimeException('CHILD_RESULT');$checks+=$j['checks'];
        }
        echo json_encode(['accepted'=>true,'scenarios'=>count($cases),'checks'=>$checks,'production_or_network_contacted'=>false],JSON_THROW_ON_ERROR)."\n";exit;
    }
    $checks=0;
    function check(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
    final class FixtureDb extends \XcVm\Core\Database\DatabaseHandler {
        public array $queries=[];
        private array $rows=[];
        public bool $failBulk=false;
        public bool $badShape=false;
        public ?PDO $reconnect=null;
        public function __construct(?PDO $pdo=null){$this->dbh=$pdo??self::database();}
        public static function database():PDO{
            $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE TABLE servers(id INTEGER PRIMARY KEY,server_type INTEGER,status INTEGER,last_check_ago INTEGER,is_main INTEGER,`order` INTEGER,server_name TEXT,enabled INTEGER,php_pids TEXT,geoip_countries TEXT)');
            $pdo->exec('CREATE TABLE streams_categories(id INTEGER PRIMARY KEY,category_type TEXT,cat_order INTEGER)');
            return $pdo;
        }
        public function seed():void{
            $now=$GLOBALS['fixtureNow'];$s=$this->dbh->prepare('INSERT INTO servers VALUES(?,?,?,?,?,?,?,?,?,?)');
            foreach([
                [1,0,1,$now,0,null,'  <Stream&One>  ',0,'[42]','["EG"]'],
                [2,0,3,$now,0,3,'Starting',1,'[]','[]'],
                [3,0,2,$now-1000,0,2,'Offline',1,'[]','[]'],
                [4,1,1,$now,0,null,'<Proxy>',1,'[5]','[]'],
                [5,1,2,$now-1000,0,0,'Offline proxy',1,'[]','[]'],
                [6,0,0,null,1,1,'MAIN',0,'[]','[]'],
                [7,null,1,$now,0,8,'NULL type',1,'[]','[]'],
                [8,9,null,null,null,0,'Other type',1,'[]','[]'],
                [9,0,1,$now-89,0,0,'Boundary',1,'[]','[]'],
            ]as$row)$s->execute($row);
        }
        public function query(string $query,mixed $buffered=false){
            $this->queries[]=$query;$bulk=$query==='SELECT * FROM `servers` ORDER BY `id` ASC;';
            if($bulk&&$this->failBulk){$this->failBulk=false;$this->rows=[];return false;}
            if($bulk&&$this->reconnect){$this->dbh=$this->reconnect;$this->reconnect=null;}
            $statement=$this->dbh->prepare($query);$statement->execute(array_slice(func_get_args(),1));$this->rows=$statement->fetchAll(PDO::FETCH_ASSOC);
            if($bulk&&$this->badShape)foreach($this->rows as &$row)unset($row['server_type']);
            return true;
        }
        public function num_rows(){return count($this->rows);}
        public function get_rows(bool $use_id=false,string $column_as_id='',bool $unique_row=true,string $sub_row_id=''){
            $out=[];foreach($this->rows as$row){$row=$this->clean_row($row);if($use_id)$out[$row[$column_as_id]]=$row;else$out[]=$row;}$this->rows=[];return $out;
        }
    }
    final class CallbackStage implements BootStageInterface {
        public function __construct(private Closure $callback){}
        public function run(BootState $state):void{($this->callback)($state);}
    }
    $GLOBALS['fixtureNow']=time();$db=new FixtureDb();$db->seed();DomainDatabaseWiring::wire($db);
    $_SESSION=['hash'=>77];$_GET=$_POST=$_COOKIE=[];$rPermissions=['is_reseller'=>1];
    $dir=sys_get_temp_dir().'/horus-metadata-'.bin2hex(random_bytes(8));mkdir($dir,0700);file_put_contents($dir.'/crontab','fixture');define('TMP_PATH',$dir.'/');
    function stages():array{return [new LegacyCoreStage(),new AdminApiStage(),new AdminGlobalsStage(),new ContainerPopulateStage()];}
    function owner(bool $complete=true):array{$state=new BootState(BootContext::Admin,[],ServiceContainer::getInstance());$token=UiBootstrapMetadata::enter($state);if($complete){UiBootstrapMetadata::completeCore($state);UiBootstrapMetadata::startSimple($state);}return [$state,$token];}
    function outputs():array{return [ServerRepository::getAllSimple(),ServerRepository::getStreamingSimple(null),ServerRepository::getStreamingSimple(['is_reseller'=>1],'all'),ServerRepository::getProxySimple(null),ServerRepository::getProxySimple(['is_reseller'=>1],true)];}
    function cacheCalls(string $key):int{return count(array_filter(FileCache::$calls,static fn(array $call):bool=>$call[0]===$key));}
    try{
        if(in_array($scenario,['hosted-boot','native-boot','hosted-empty-core','hosted-fresh-identity'],true)){
            if($scenario==='hosted-empty-core')FileCache::$values['categories']=[];
            if($scenario==='hosted-fresh-identity')$_SESSION=['reseller'=>77];
            $GLOBALS['fixtureStages']=stages();$state=(new BootKernel())->boot(BootContext::Admin);
            $native=$scenario==='native-boot';
            check(cacheCalls('servers')===($native?4:1),'FULL_SERVER_READ_COUNT');
            check(cacheCalls('categories')===($native||$scenario==='hosted-empty-core'?2:1),'CATEGORY_READ_COUNT');
            check(cacheCalls('replica_owned')===($native||$scenario==='hosted-empty-core'?2:1),'CATEGORY_OWNERSHIP_READ_COUNT');
            check(count(array_filter($db->queries,static fn(string $sql):bool=>str_contains($sql,'`servers`')))===($native?5:1),'SIMPLE_SQL_COUNT');
            if($scenario!=='hosted-empty-core')check(cacheCalls('servers')+cacheCalls('categories')+cacheCalls('replica_owned')+count($db->queries)===($native?13:4),'SUCCESS_PATH_REMOVES_NINE_METADATA_CALLS');
            check($state->container->get('servers')===[11=>['id'=>11,'decorated'=>true]],'DECORATED_VALUE_PRESERVED');
            check(count($allServers)===9&&isset($allServers[7],$allServers[8]),'RAW_TYPES_RETAINED');
            check(!isset($rServers[7])&&!isset($rProxyServers[7]),'NULL_TYPE_NOT_STREAMING_OR_PROXY');
            check($allServers[1]['server_name']==='&lt;Stream&One&gt;'&&$rServers[1]['server_name']==='Server #1','CLEANED_ROWS_AND_PER_CONSUMER_MASK');
            check($allServers[1]['order']===null&&$rServers[1]['order']===0&&$rProxyServers[4]['order']===null,'DEFAULT_ORDER_ONLY_STREAMING');
            check($rServers[1]['enabled']===0&&$rServers[1]['server_online']===true,'SIMPLE_DISABLED_SERVER_RULE_PRESERVED');
            check(!isset($allServers[1]['php_pids'])&&$allServers[1]['geoip_countries']==='["EG"]','RAW_SHAPE_WITHOUT_PID_LIST');
            check(!UiBootstrapMetadata::active(),'WINDOW_CLOSED_BEFORE_CONTROLLERS');
            $before=count($db->queries);ServerRepository::getAllSimple();check(count($db->queries)===$before+1,'CONTROLLER_READ_FRESH');
            check(UserRepository::$calls===1,'IDENTITY_READ_NOT_REMOVED');
            if($scenario==='hosted-fresh-identity')check(\XcVm\Core\Auth\AuthRepository::$calls===2,'RESELLER_PERMISSION_READS_NOT_REMOVED');
            FileCache::$values['servers']=[22=>['id'=>22,'decorated'=>'next']];FileCache::$values['categories']=[32=>['id'=>32,'category_type'=>'movie']];
            $next=(new BootKernel())->boot(BootContext::Admin);check($next->container->get('servers')===[22=>['id'=>22,'decorated'=>'next']],'NEXT_BOOT_FRESH_VALUES');check($next->container->get('categories')===[32=>['id'=>32,'category_type'=>'movie']],'NEXT_BOOT_FRESH_CATEGORIES');
        }elseif($scenario==='hosted-core-reconnect'){
            $nextDb=new FixtureDb();$nextDb->seed();$GLOBALS['fixtureCronReconnect']=$nextDb->dbh;$GLOBALS['fixtureStages']=stages();$state=(new BootKernel())->boot(BootContext::Admin);check($state->container->get('servers')===[22=>['id'=>22,'decorated'=>'reconnected']],'CRON_RECONNECT_DOES_NOT_RESTAMP_OLD_SERVER_SNAPSHOT');check(cacheCalls('servers')===3,'RECONNECTED_CORE_REPEATS_KNOWN_READS');
        }elseif($scenario==='hosted-stage-alone'){
            $container=ServiceContainer::getInstance();$container->set('core.servers',['stale'=>true]);$container->set('core.categories',['stale'=>true]);$state=new BootState(BootContext::Admin,[],$container);$state->coreReady=true;(new ContainerPopulateStage())->run($state);check($container->get('servers')===[11=>['id'=>11,'decorated'=>true]]&&$container->get('categories')===FileCache::$values['categories'],'STAGE_ALONE_IGNORES_OLD_CONTAINER_BINDINGS');check(cacheCalls('servers')===1&&cacheCalls('categories')===1,'STAGE_ALONE_ORIGINAL_LOOKUPS');(new AdminApiStage())->run($state);(new AdminGlobalsStage())->run($state);check(count($db->queries)===5,'STAGE_ALONE_NO_RAW_WINDOW');
        }elseif($scenario==='hosted-contexts'){
            foreach([BootContext::Minimal,BootContext::Stream,BootContext::Cli]as$context){FileCache::$calls=[];$db->queries=[];$GLOBALS['fixtureStages']=stages();(new BootKernel())->boot($context);check(cacheCalls('servers')===4&&cacheCalls('categories')===2&&count($db->queries)===5,'NONADMIN_CONTEXT_UNOPTIMIZED_'.$context->value);check(!UiBootstrapMetadata::active(),'NONADMIN_CONTEXT_CLOSED');}
        }elseif($scenario==='hosted-simple-parity'){
            $expected=outputs();$db->queries=[];[$state,$token]=owner();$actual=outputs();check($actual===$expected,'REAL_SQL_POLICY_OUTPUT_PARITY');check(count($db->queries)===1,'FIVE_SIMPLE_CALLS_ONE_QUERY');UiBootstrapMetadata::leave($token);
        }elseif($scenario==='hosted-failure-retry'){
            $expected=ServerRepository::getStreamingSimple(null);$db->queries=[];$db->failBulk=true;[$state,$token]=owner();check(ServerRepository::getStreamingSimple(null)===$expected,'BULK_FAILURE_ORIGINAL_SQL_FALLBACK');check(count($db->queries)===2,'FAILED_BULK_NOT_EMPTY_SUCCESS');ServerRepository::getProxySimple();check(count($db->queries)===3,'FAILED_BULK_RETRIED');ServerRepository::getAllSimple();check(count($db->queries)===3,'SUCCESSFUL_RETRY_REUSED');UiBootstrapMetadata::leave($token);
        }elseif($scenario==='hosted-empty-simple'){
            $db->dbh->exec('DELETE FROM servers');[$state,$token]=owner();check(outputs()===[[],[],[],[],[]],'SUCCESSFUL_EMPTY_VALUES');check(count($db->queries)===1,'SUCCESSFUL_EMPTY_REUSED');UiBootstrapMetadata::leave($token);
        }elseif(in_array($scenario,['hosted-handle-change','hosted-reconnect'],true)){
            [$state,$token]=owner();$second=new FixtureDb();$second->seed();$second->dbh->exec("UPDATE servers SET server_name='New handle'");
            if($scenario==='hosted-reconnect'){$db->reconnect=$second->dbh;check(ServerRepository::getAllSimple()[1]['server_name']==='New handle','RECONNECTED_ROWS');ServerRepository::getProxySimple();check(count($db->queries)===1,'POST_QUERY_PDO_IDENTITY_CAPTURED');}
            else{ServerRepository::getAllSimple();$db->dbh=$second->dbh;check(ServerRepository::getAllSimple()[1]['server_name']==='New handle','PDO_REPLACEMENT_FRESH');$third=new FixtureDb();$third->seed();$third->dbh->exec("UPDATE servers SET server_name='Different object'");DomainDatabaseWiring::wire($third);check(ServerRepository::getAllSimple()[1]['server_name']==='Different object','DB_OBJECT_REPLACEMENT_FRESH');}
            UiBootstrapMetadata::leave($token);
        }elseif($scenario==='hosted-shape-fallback'){
            $expected=ServerRepository::getStreamingSimple(null);$db->queries=[];$db->badShape=true;[$state,$token]=owner();check(ServerRepository::getStreamingSimple(null)===$expected,'UNSUPPORTED_ROW_SHAPE_ORIGINAL_SQL');check(count($db->queries)===2,'UNSUPPORTED_SHAPE_NOT_CACHED');$db->badShape=false;ServerRepository::getProxySimple();check(count($db->queries)===3,'VALID_SHAPE_RETRY');UiBootstrapMetadata::leave($token);
        }elseif($scenario==='hosted-time-mask'){
            [$state,$token]=owner();$first=ServerRepository::getStreamingSimple(['is_reseller'=>1]);check(isset($first[9]),'BEFORE_90_SECOND_BOUNDARY');$GLOBALS['fixtureNow']+=2;$second=ServerRepository::getStreamingSimple(null);check(!isset($second[9])&&$second[1]['server_name']==='&lt;Stream&One&gt;','TIME_REEVALUATED_AND_MASK_NOT_MUTATED');check(count($db->queries)===1,'TIME_AND_MASK_WITHOUT_ANOTHER_QUERY');UiBootstrapMetadata::leave($token);
        }elseif($scenario==='hosted-core-owner'){
            [$state,$token]=owner(false);UiBootstrapMetadata::captureServers([1=>['id'=>1]],$db);check(UiBootstrapMetadata::serverValue($db)===[1=>['id'=>1]],'SERVER_CAPTURE');$db->dbh=FixtureDb::database();check(UiBootstrapMetadata::serverValue($db)===null,'SERVER_CAPTURE_INVALIDATED_AFTER_RECONNECT');UiBootstrapMetadata::recordCoreValue('servers',[2=>['id'=>2]],$db);UiBootstrapMetadata::recordCoreValue('categories',[3=>['id'=>3]],$db);check(UiBootstrapMetadata::coreValue($state,'servers',$db)===null,'INCOMPLETE_CORE_NOT_REUSED');UiBootstrapMetadata::completeCore($state);$state->container->set('core.servers',['wrong'=>'container overwrite']);check(UiBootstrapMetadata::coreValue($state,'servers',$db)===[2=>['id'=>2]],'CAPTURED_VALUE_NOT_CONTAINER_ALIAS');$other=new BootState(BootContext::Admin,[],$state->container);check(UiBootstrapMetadata::coreValue($other,'servers',$db)===null,'WRONG_STATE_REJECTED');$db->dbh=FixtureDb::database();check(UiBootstrapMetadata::coreValue($state,'servers',$db)===null,'CORE_PDO_INVALIDATION');UiBootstrapMetadata::leave($token);
        }elseif($scenario==='hosted-nested'){
            [$state,$token]=owner();ServerRepository::getAllSimple();$before=count($db->queries);$GLOBALS['fixtureStages']=[new CallbackStage(static function():void{check(!UiBootstrapMetadata::active(),'NESTED_NONADMIN_SUSPENDS_OUTER');ServerRepository::getAllSimple();})];(new BootKernel())->boot(BootContext::Minimal);check(count($db->queries)===$before+1&&UiBootstrapMetadata::active(),'NESTED_CLEANUP_RESTORES_OUTER');ServerRepository::getAllSimple();check(count($db->queries)===$before+1,'OUTER_SNAPSHOT_RESTORED');UiBootstrapMetadata::leave($token);check(!UiBootstrapMetadata::active(),'OUTER_FINISHED');
        }elseif($scenario==='hosted-replica'){
            [$state,$token]=owner();\XcVm\Core\Cluster\ReplicaBoot::$enabled=true;check(!UiBootstrapMetadata::active(),'REPLICA_ACTIVE_BEFORE_STATE_FLAG');ServerRepository::getAllSimple();ServerRepository::getAllSimple();check(count($db->queries)===2,'REPLICA_SIMPLE_READS_UNCHANGED');UiBootstrapMetadata::leave($token);
        }elseif($scenario==='hosted-finally'){
            foreach(['early','after-simple','late-identity']as$point){
                UserRepository::$revoked=false;$GLOBALS['fixtureStages']=stages();$fail=new CallbackStage(static function()use($point):void{if($point==='late-identity'){UserRepository::$revoked=true;UserRepository::getRegisteredUserById(77);}throw new RuntimeException('FIXTURE_STAGE_FAILURE');});array_splice($GLOBALS['fixtureStages'],$point==='early'?0:2,0,[$fail]);$failed=false;try{(new BootKernel())->boot(BootContext::Admin);}catch(RuntimeException $e){$failed=in_array($e->getMessage(),['FIXTURE_STAGE_FAILURE','FIXTURE_REVOKED'],true);}check($failed&&!UiBootstrapMetadata::active(),'FAILED_BOOT_DISCARDS_METADATA_'.$point);
            }
            UserRepository::$revoked=false;$GLOBALS['fixtureStages']=stages();$fresh=(new BootKernel())->boot(BootContext::Admin);check($fresh->booted&&!UiBootstrapMetadata::active(),'RECOVERY_BOOT_COMPLETES_CLEAN');
        }else throw new RuntimeException('UNKNOWN_SCENARIO');
        echo json_encode(['accepted'=>true,'case'=>$scenario,'checks'=>$checks],JSON_THROW_ON_ERROR)."\n";
    }finally{unlink($dir.'/crontab');rmdir($dir);}
}
