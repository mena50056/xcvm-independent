<?php
declare(strict_types=1);
namespace XcVm\Infrastructure\Database {
    final class DatabaseFactory {public static function get(): object {return new class($GLOBALS['healthPdo']) {public function __construct(public \PDO $dbh){}public function query(string $sql):mixed{return $this->dbh->query($sql);}};}}
}
namespace {
use XcVm\Domain\Activation\{ActivationProfiles,ActivationMain};
use XcVm\Domain\Server\ProxyKey;
foreach(['Core/Util/AtomicFile','Domain/Server/ProxyKey','Domain/Activation/ActivationProfiles','Domain/Activation/ActivationMain'] as $file)require dirname(__DIR__).'/panel/src/'.$file.'.php';
if(!function_exists('pcntl_fork'))throw new RuntimeException('REAL_PROCESS_HEALTH_FIXTURE_REQUIRED');
$directory=sys_get_temp_dir().'/activation-health-'.bin2hex(random_bytes(6));mkdir($directory,0700);define('CONFIG_PATH',$directory.'/');
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$GLOBALS['healthPdo']=$pdo;
$pdo->exec("CREATE TABLE servers(id INTEGER PRIMARY KEY,server_ip TEXT,is_main INTEGER,server_type INTEGER);INSERT INTO servers VALUES(1,'127.0.0.1',1,0)");
$profiles=ActivationProfiles::app();$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;};
$listen=static function(){ $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);if(!$socket)throw new RuntimeException('OWNED_HEALTH_LISTENER_FAILED');return $socket;};
$server=$listen();$port=(int)substr(strrchr(stream_socket_get_name($server,false),':'),1);
$route=['name'=>'Owned HTTP health','host'=>'127.0.0.1','port'=>$port,'path'=>'/activation-health','protocol'=>'http','backend'=>'native_rest','scope'=>'all','enabled'=>false];
$node=$profiles->save(0,['name'=>'Owned MAIN health','server_id'=>1,'server_ip'=>'127.0.0.1','enabled'=>false,'routes'=>[$route]],'');$enrollment=$profiles->enrollment($node['id'],['main_url'=>'https://127.0.0.1']);$key=hex2bin($enrollment['key']);
$run=static function(string $mode)use($server,$directory,$node,$key):int{
    $pid=pcntl_fork();if($pid<0)throw new RuntimeException('OWNED_HEALTH_FORK_FAILED');if($pid!==0)return $pid;
    $seen=[];$requests=0;$valid=true;$limit=$mode==='redirect_then_ready'?2:1;
    for($i=0;$i<$limit;$i++){
        $client=@stream_socket_accept($server,5);if(!$client){$valid=false;break;}stream_set_timeout($client,2);$raw='';
        while(!str_contains($raw,"\r\n\r\n")&&strlen($raw)<16384){$chunk=fread($client,1024);if($chunk===false||$chunk==='')break;$raw.=$chunk;}
        $requests++;
        if($mode==='tls_no_downgrade'){$valid=$valid&&str_starts_with($raw,"\x16")&&!str_contains($raw,'POST ');fwrite($client,"HTTP/1.0 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");fclose($client);continue;}
        preg_match('/\r\nX-Horus-Activation-Probe: ([^\r\n]+)/',$raw,$signature);$message='activation-probe-v2|http|'.$node['routes'][0]['id'].'|'.$node['revision'].'|127.0.0.1|'.$node['routes'][0]['port'].'|/activation-health';$verified=ProxyKey::verifyRequest($key,$node['id'],$signature[1]??'',$message,(int)round(microtime(true)*1000));
        $valid=$valid&&$verified!==null&&str_starts_with($raw,'POST /activation-health HTTP/1.0')&&str_contains($raw,"Content-Length: 0\r\n")&&!isset($seen[$verified['nonce']??'']);$seen[$verified['nonce']??'']=true;
        if($mode==='redirect_then_ready'&&$i===0){fwrite($client,"HTTP/1.0 301 Moved Permanently\r\nLocation: https://127.0.0.1/activation-health\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");fclose($client);continue;}
        $reply=['purpose'=>'activation-probe-v2','protocol'=>$mode==='wrong_protocol'?'https':'http','route_id'=>$node['routes'][0]['id'],'revision'=>$node['revision']];$body=ProxyKey::answer($key,$node['id'],$verified['nonce']??str_repeat('0',32),$reply);
        fwrite($client,"HTTP/1.0 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);fclose($client);
    }
    $extra=@stream_socket_accept($server,0.4);if($extra){$requests++;fclose($extra);}$report=['requests'=>$requests,'valid_signed_no_code'=>$valid,'fresh_nonces'=>count($seen)];file_put_contents($directory.'/'.$mode.'.json',json_encode($report,JSON_THROW_ON_ERROR));fclose($server);exit(0);
};
try{
    $pid=$run('redirect_then_ready');$start=microtime(true);$result=ActivationMain::applyLocal($node['id']);$elapsed=microtime(true)-$start;pcntl_waitpid($pid,$status);$report=json_decode(file_get_contents($directory.'/redirect_then_ready.json'),true,8,JSON_THROW_ON_ERROR);
    $check($result['ready']&&!$result['enabled']&&$report['requests']===2&&$report['valid_signed_no_code']&&$report['fresh_nonces']===2,'A delayed HTTP map retries only signed zero-body readiness probes with fresh nonces');
    $check($elapsed<15&&$result['desired_revision']===$result['applied_revision'],'The no-code retry remains bounded and acknowledges only its current configuration');
    $pid=$run('wrong_protocol');$result=ActivationMain::applyLocal($node['id']);pcntl_waitpid($pid,$status);$report=json_decode(file_get_contents($directory.'/wrong_protocol.json'),true,8,JSON_THROW_ON_ERROR);
    $check(!$result['ready']&&$result['last_error']==='LOCAL_PROBE_REVISION_INVALID'&&$report['requests']===1&&$report['valid_signed_no_code'],'A signed reply for the wrong client protocol fails immediately without retry');
    $node=$profiles->get($node['id']);$routes=$node['routes'];$routes[0]['protocol']='https';$node=$profiles->save($node['id'],['routes'=>$routes],$node['revision']);
    $pid=$run('tls_no_downgrade');$result=ActivationMain::applyLocal($node['id']);pcntl_waitpid($pid,$status);$report=json_decode(file_get_contents($directory.'/tls_no_downgrade.json'),true,8,JSON_THROW_ON_ERROR);
    $check(!$result['ready']&&$result['last_error']==='LOCAL_TLS_UNAVAILABLE'&&$report['requests']===1&&$report['valid_signed_no_code'],'A failed HTTPS listener receives no cleartext fallback and no readiness retry');
}finally{
    fclose($server);foreach(['redirect_then_ready','wrong_protocol','tls_no_downgrade'] as $name)if(is_file($directory.'/'.$name.'.json'))unlink($directory.'/'.$name.'.json');foreach(['registry.json','registry.lock','secret'] as $name)if(is_file($directory.'/horus_activation/'.$name))unlink($directory.'/horus_activation/'.$name);if(is_dir($directory.'/horus_activation'))rmdir($directory.'/horus_activation');rmdir($directory);
}
echo 'Activation MAIN health: '.$checks.' checks; isolated sockets and SQLite only'.PHP_EOL;
}
