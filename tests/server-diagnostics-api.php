<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/vendor/autoload.php';
use XcVm\Domain\Server\ServerRepository;
use XcVm\Domain\Server\ServerService;

// Exercise the actual repository and permission gate. Only the existing SQL
// connection is replaced; the MAIN-only library reader uses a real private DB.
$fixture=sys_get_temp_dir().'/server-diagnostics-api-'.bin2hex(random_bytes(8));mkdir($fixture,0700);
define('MAIN_HOME',dirname(__DIR__).'/panel/src/');
$oldState=getenv('XCVM_LAB_STATE');putenv('XCVM_LAB_STATE='.$fixture);
mkdir($fixture.'/catalog-mirror',0700);$file=$fixture.'/catalog-mirror/state.sqlite';
$sqlite=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$sqlite->exec('CREATE TABLE sources(id INTEGER PRIMARY KEY,active_job TEXT,refresh_minutes INTEGER,url TEXT,username TEXT,password TEXT); CREATE TABLE jobs(id TEXT PRIMARY KEY,state TEXT,phase TEXT,done INTEGER,total INTEGER,updated INTEGER,created INTEGER,operation TEXT,counts TEXT,cursor TEXT)');
$sqlite->prepare('INSERT INTO sources VALUES(?,?,?,?,?,?)')->execute([1,'private-job',15,'https://SECRET_SENTINEL.invalid','SECRET_SENTINEL','SECRET_SENTINEL']);
$sqlite->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(['private-job','running','preflight',50,58000,time(),time()-3600,'sync',json_encode(['live'=>7206,'movie'=>49373,'series'=>58,'episode'=>1001,'private'=>'SECRET_SENTINEL']),json_encode(['kind'=>0,'offset'=>50,'private'=>'SECRET_SENTINEL'])]);
$sqlite=null;$before=hash_file('sha256',$file);$checks=0;
function diagnosticsApiCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function diagnosticsApiReject(callable $call,string $code,string $label):void{try{$call();}catch(Throwable $e){diagnosticsApiCheck($e->getMessage()===$code,$label);return;}throw new RuntimeException($label);}
$diagnostics=['schema'=>1,'sampled_at'=>time(),'system'=>['os_name'=>'Fixture OS','logical_cpus'=>24,'password'=>'SECRET_SENTINEL'],'cpu'=>['work_percent'=>8,'total_percent'=>9,'steal_percent'=>1,'load'=>[1,2,3],'cores'=>array_fill(0,600,['id'=>0,'percent'=>150,'private'=>'SECRET_SENTINEL'])],'memory'=>['total_bytes'=>1024],'processes'=>array_fill(0,20,['pid'=>123,'name'=>'worker','cpu_host_percent'=>150,'cpu_core_percent'=>240,'rss_bytes'=>4096,'cmdline'=>'SECRET_SENTINEL']),'services'=>[['id'=>'database','state'=>'active','substate'=>'running','password'=>'SECRET_SENTINEL'],['id'=>'untrusted-unit','state'=>'active','substate'=>'SECRET_SENTINEL']],'network'=>[['name'=>'eth0','rx_bps'=>-1,'tx_bps'=>0,'token'=>'SECRET_SENTINEL']],'private'=>'SECRET_SENTINEL'];
$db=new class($diagnostics){
    public int $calls=0;public array $queries=[];public array $row;
    public function __construct(array $diagnostics){$this->row=['id'=>1,'is_main'=>1,'server_type'=>0,'enabled'=>1,'status'=>1,'last_check_ago'=>time(),'watchdog_data'=>json_encode(['cpu'=>9,'cpu_cores'=>24,'diagnostics'=>$diagnostics])];}
    public function query(string $sql,mixed ...$args):bool{
        if(!preg_match('/^SELECT id,is_main,server_type,enabled,status,last_check_ago,watchdog_data FROM servers WHERE id=\? LIMIT 1$/D',$sql)||count($args)!==1||!is_int($args[0])||$args[0]<1)throw new RuntimeException('DIAGNOSTICS_SQL_SCOPE_CHANGED');
        $this->calls++;$this->queries[]=[$sql,$args];return true;
    }
    public function get_row():array{return $this->row;}
};
$property=(new ReflectionClass(ServerRepository::class))->getProperty('db');$property->setValue(null,$db);
$rUserInfo=['id'=>1,'member_group_id'=>1];$rPermissions=['is_admin'=>0,'advanced'=>['edit_server']];
try{
    diagnosticsApiReject(fn()=>ServerRepository::diagnosticsSnapshot(1),'SERVER_DIAGNOSTICS_FORBIDDEN','A reseller cannot fetch server diagnostics despite a forged advanced flag');
    diagnosticsApiCheck($db->calls===0,'Rejected diagnostics never query servers or open MAIN library state');
    $rPermissions=['is_admin'=>1,'advanced'=>['streams']];$rUserInfo['member_group_id']=2;
    diagnosticsApiReject(fn()=>ServerRepository::diagnosticsSnapshot(1),'SERVER_DIAGNOSTICS_FORBIDDEN','An administrator without server permissions cannot fetch diagnostics');
    $rPermissions=['is_admin'=>1,'advanced'=>['edit_server']];
    diagnosticsApiReject(fn()=>ServerRepository::diagnosticsSnapshot(0),'SERVER_DIAGNOSTICS_SERVER','An invalid server identity cannot fall back to another node');
    diagnosticsApiCheck($db->calls===0,'Invalid identities are rejected before the single fresh server query');
    $snapshot=ServerService::diagnosticsSnapshot(1);$public=$snapshot['watchdog']['diagnostics'];
    diagnosticsApiCheck($db->calls===1&&$db->queries[0][1]===[1]&&$snapshot['diagnostics_meta']['server_id']===1&&$snapshot['diagnostics_meta']['online']===true,'A server-authorized administrator gets one fresh query for the requested node');
    diagnosticsApiCheck($snapshot['diagnostics_meta']['server_epoch']>=time()-2&&$snapshot['diagnostics_meta']['last_check_ago']>=time()-2,'Sample and server timestamps let the GUI detect stale metrics without its own SSH probes');
    diagnosticsApiCheck(count($public['cpu']['cores'])===512&&count($public['processes'])===10,'Large per-core and process arrays are bounded before crossing the GUI bridge');
    diagnosticsApiCheck($public['cpu']['cores'][0]['percent']===100&&$public['processes'][0]['cpu_host_percent']===100&&$public['processes'][0]['cpu_core_percent']===240,'Host CPU is bounded while multi-core process utilization retains its separate meaning');
    diagnosticsApiCheck($public['network'][0]['rx_bps']===null&&$public['network'][0]['tx_bps']===0,'An invalid rate stays unknown and a measured zero remains zero');
    diagnosticsApiCheck(count($public['services'])===1&&$public['services'][0]['id']==='database','Only known service identities are published');
    diagnosticsApiCheck(!str_contains(json_encode($snapshot,JSON_THROW_ON_ERROR),'SECRET_SENTINEL'),'Unknown diagnostic fields, process command lines and source credentials are removed');
    diagnosticsApiCheck($snapshot['library']['phase']==='preflight'&&$snapshot['library']['preflight']===['done'=>50,'total'=>58000]&&array_keys($snapshot['library']['counts'])===['live','movie','series','episode'],'MAIN exposes only bounded library progress and content counts');
    diagnosticsApiCheck(!isset($snapshot['library']['id'],$snapshot['library']['cursor'],$snapshot['library']['source'])&&hash_file('sha256',$file)===$before,'A library summary neither exposes source identities nor rewrites private SQLite state');
    $db->row['last_check_ago']=time()-100;$stale=ServerRepository::diagnosticsSnapshot(1);
    diagnosticsApiCheck($stale['diagnostics_meta']['online']===false,'A stale MAIN heartbeat is not forced to appear online');
    $db->row['id']=2;$db->row['is_main']=0;$db->row['last_check_ago']=time();$db->row['watchdog_data']=json_encode(['cpu'=>5,'cpu_cores'=>4]);
    $oldNode=ServerRepository::diagnosticsSnapshot(2);
    diagnosticsApiCheck($oldNode['watchdog']['cpu']===5&&$oldNode['watchdog']['diagnostics']===null&&$oldNode['library']===null,'An older load balancer retains legacy metrics without receiving a MAIN job or fabricated diagnostics');
    $db->row['watchdog_data']='broken-json';$broken=ServerRepository::diagnosticsSnapshot(2);
    diagnosticsApiCheck($broken['watchdog']['diagnostics']===null,'Malformed node telemetry cannot break the whole server page');
    $db->row=[];diagnosticsApiReject(fn()=>ServerRepository::diagnosticsSnapshot(99),'SERVER_DIAGNOSTICS_SERVER','An unknown requested server does not disclose another server snapshot');
    echo json_encode(['accepted'=>true,'server_diagnostics_api_checks'=>$checks,'actual_repository'=>true,'read_only'=>true,'network_used'=>false,'production_touched'=>false]).PHP_EOL;
}finally{
    $property->setValue(null,null);if($oldState===false)putenv('XCVM_LAB_STATE');else putenv('XCVM_LAB_STATE='.$oldState);
    foreach(glob($fixture.'/catalog-mirror/*')?:[] as $path)if(is_file($path)&&!is_link($path))unlink($path);
    rmdir($fixture.'/catalog-mirror');rmdir($fixture);
}
