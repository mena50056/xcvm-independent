<?php
declare(strict_types=1);

// Exercise the actual exported facade and authorization. The in-memory Store
// seam isolates its source-scoped gate from the separately tested persistence.
namespace XcVm\Domain\External\Mirror {
    final class Store {
        public static array $configuredCalls=[];
        public static array $approvals=[];
        public function __construct(string $directory) {}
        public function rawJob(string $id):array {
            if(!in_array($id,['protected-job','legacy-job'],true))throw new \RuntimeException('MIRROR_JOB_NOT_FOUND');
            return ['id'=>$id,'source_id'=>$id==='protected-job'?17:23];
        }
        public function addition():self{return $this;}
        public function sourceConfigured(int $id):bool{self::$configuredCalls[]=$id;return $id===17;}
        public function approveCategories(string $id,array $decisions,bool $all,string $token,?\PDO $pdo=null):array {
            if($token!=='fixture-review-token')throw new \RuntimeException('MIRROR_REVIEW_STALE');
            if(!$pdo instanceof \PDO)throw new \RuntimeException('MIRROR_MYSQL_REQUIRED');
            self::$approvals[]=[$id,$decisions,$all,$token];return $this->rawJob($id)+['state'=>'queued'];
        }
    }
}
namespace XcVm\Domain\External {
    // The host maintenance marker is a separate gate and must not make this
    // disposable facade regression depend on a developer/CI machine's state.
    function file_exists(string $path):bool{return $path==='/var/lib/xcvm-independent-updates/catalog-mirror.pause'?false:\file_exists($path);}
}
namespace {
    require dirname(__DIR__).'/panel/src/vendor/autoload.php';
    define('MAIN_HOME',dirname(__DIR__).'/panel/src/');
    use XcVm\Domain\External\CatalogMirror;
    use XcVm\Domain\External\Mirror\Store;
    $db=(object)['dbh'=>new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])];
    $db->dbh->exec('CREATE TABLE servers(server_type INTEGER,enabled INTEGER,enable_proxy INTEGER)');
    $db->dbh->exec('INSERT INTO servers VALUES(0,1,1)');
    $rPermissions=['is_admin'=>1,'advanced'=>[]];$rUserInfo=['member_group_id'=>1];$checks=0;
    function facadeCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
    function facadeReject(callable $run,string $code,string $label):void{try{$run();}catch(Throwable $e){facadeCheck($e->getMessage()===$code,$label);return;}throw new RuntimeException('Expected '.$label);}
    $approved=CatalogMirror::approveCategories('protected-job',[],true,'fixture-review-token');
    facadeCheck($approved['state']==='queued'&&Store::$configuredCalls===[17]&&count(Store::$approvals)===1,'Forced proxy category approval checks the requested job source and permits its published protected configuration');
    facadeReject(fn()=>CatalogMirror::approveCategories('legacy-job',[],true,'fixture-review-token'),'MIRROR_PROXY_REQUIRED','An unconfigured legacy source remains blocked by the actual facade while forced proxy is active');
    facadeCheck(Store::$configuredCalls===[17,23]&&count(Store::$approvals)===1,'A rejected source cannot forward any category approval mutation');
    facadeReject(fn()=>CatalogMirror::approveCategories('missing-job',[],true,'fixture-review-token'),'MIRROR_JOB_NOT_FOUND','An unknown job cannot be approved through an unrelated configured source');
    facadeReject(fn()=>CatalogMirror::approveCategories('protected-job',[],true,'wrong-token'),'MIRROR_REVIEW_STALE','The facade forwards the review token to its persistence boundary');
    $rPermissions=['is_admin'=>0,'advanced'=>[]];facadeReject(fn()=>CatalogMirror::approveCategories('protected-job',[],true,'fixture-review-token'),'MIRROR_FORBIDDEN','Source configuration never grants category approval to a non-admin');
    $rPermissions=['is_admin'=>1,'advanced'=>[]];$db->dbh->exec('UPDATE servers SET enable_proxy=0');$legacy=CatalogMirror::approveCategories('legacy-job',[],true,'fixture-review-token');
    facadeCheck($legacy['source_id']===23&&count(Store::$approvals)===2,'Legacy category approval remains available when forced proxy routing is disabled');
    $resolver=new ReflectionMethod(CatalogMirror::class,'artwork');
    \XcVm\Core\Config\SettingsManager::set(['tmdb_api_key'=>'PRIVATE_FACTORY_KEY','tmdb_language'=>'en-US']);
    $first=$resolver->invoke(null);facadeCheck($resolver->invoke(null)===$first,'Worker facade reuses its bounded TMDB resolver across calls in one process');
    \XcVm\Core\Config\SettingsManager::set(['tmdb_language'=>'ar-EG']);$language=$resolver->invoke(null);
    facadeCheck($language!==$first,'Changing the TMDB language replaces the process resolver');
    \XcVm\Core\Config\SettingsManager::set(['tmdb_api_key'=>'PRIVATE_ROTATED_KEY']);$rotated=$resolver->invoke(null);
    facadeCheck($rotated!==$language,'Rotating the TMDB credential replaces the process resolver');
    (new ReflectionProperty($rotated,'retryAt'))->setValue($rotated,time()-1);
    facadeCheck($resolver->invoke(null)!==$rotated,'An expired deferred resolver is reset before its next retry');
    echo json_encode(['accepted'=>true,'actual_facade'=>true,'source_gate_checks'=>$checks,'network_used'=>false,'production_touched'=>false]).PHP_EOL;
}
