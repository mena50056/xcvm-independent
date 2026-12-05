<?php
declare(strict_types=1);
namespace XcVm\Core\Auth {class AuthRepository {public static function getPermissions($id){return ['is_admin'=>1,'advanced'=>[]];}}}
namespace XcVm\Core\Database {class QueryHelper {
 public static function verifyPostTable($table,$row){return $row;}
 public static function prepareArray($row){return ['columns'=>implode(',',array_keys($row)),'placeholder'=>implode(',',array_fill(0,count($row),'?')),'data'=>array_values($row)];}
}}
namespace XcVm\Core\Proxy {
 class ProxyProfiles {
  public static array $docs=[];
  public static array $saves=[];
  public static array $enrollmentCalls=[];
  public static array $enrollmentRequests=[];
  public static int $documentCalls=0;
  public static array $bindings=[];
  public static int $appCalls=0;
  public function __construct($pdo,$directory){\check($pdo===$GLOBALS['pdo'],'Proxy repository did not receive the worker PDO');\check($directory===CONFIG_PATH.'horus_proxy','Proxy repository used a different profile directory');if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql')\check(count($pdo->sessionStatements)>0,'Proxy repository opened before its PDO session timeout was extended');self::$bindings[]=['pdo'=>$pdo,'directory'=>$directory];}
  public static function app(){self::$appCalls++;return new self($GLOBALS['pdo'],CONFIG_PATH.'horus_proxy');}
  public function parents(){return [['id'=>7,'enabled'=>1,'https_broadcast_port'=>443,'is_main'=>1,'server_ip'=>'8.8.8.8'],['id'=>8,'enabled'=>1,'https_broadcast_port'=>443,'is_main'=>0,'server_ip'=>'8.8.4.4']];}
  public function defaults(){return ['hosts'=>[]];}
  public function row($id){$q=$GLOBALS['pdo']->prepare('SELECT * FROM servers WHERE id=? AND server_type=1');$q->execute([$id]);return $q->fetch(\PDO::FETCH_ASSOC)?:[];}
  public function save($id,$profile,$revision,$actor,$action,$enableParents=[],$expectedGeneration=null){if($expectedGeneration!==null&&(!$id||(int)($this->row($id)['proxy_key_gen']??0)!==$expectedGeneration))throw new \RuntimeException('PROFILE_CONFLICT');if(!$id){$GLOBALS['pdo']->prepare('INSERT INTO servers(server_ip,is_main,server_type,proxy_key_gen) VALUES(?,0,1,1)')->execute([$profile['server_ip']]);$id=(int)$GLOBALS['pdo']->lastInsertId();}elseif((self::$docs[$id]['revision']??'')!==$revision)throw new \RuntimeException('PROFILE_CONFLICT');self::$saves[]=['id'=>$id,'action'=>$action,'profile'=>$profile,'expected_generation'=>$expectedGeneration];$doc=['id'=>$id,'revision'=>bin2hex(random_bytes(32)),'profile'=>$profile];self::$docs[$id]=$doc;return $doc;}
  public function document($id){$doc=self::$docs[$id]??[];self::$documentCalls++;if(is_callable($GLOBALS['on_document']??null))($GLOBALS['on_document'])($id,self::$documentCalls);return $doc;}
  public function enrollment($id,$url,$ca,$expectedRevision=null,$expectedGeneration=null){self::$enrollmentRequests[]=['id'=>$id,'revision'=>$expectedRevision,'generation'=>$expectedGeneration];if(is_callable($GLOBALS['on_enrollment']??null))($GLOBALS['on_enrollment'])($id);$generation=(int)$this->row($id)['proxy_key_gen'];if(($expectedRevision!==null&&!hash_equals((string)(self::$docs[$id]['revision']??''),$expectedRevision))||($expectedGeneration!==null&&($expectedGeneration<1||$generation!==$expectedGeneration)))throw new \RuntimeException('PROFILE_CONFLICT');$enrollment=['schema'=>1,'server_id'=>$id,'generation'=>$generation,'key'=>hash('sha256','enrollment-'.$id.'-'.$generation),'main_url'=>$url];self::$enrollmentCalls[]=$enrollment;return $enrollment;}
  public function status($id){return ['state'=>'applied'];}
  public function wire($id){return self::$docs[$id];}
 }
 class ProxyDiagnostics {
  public static array $calls=[];
  public static array $trust=[];
  public static function run($wire,$timeout,$ca=''){self::$calls[]=$wire;self::$trust[]=['timeout'=>$timeout,'ca'=>$ca];$results=[];foreach(['http','https'] as $scheme)foreach($wire['profile'][$scheme.'_ports'] as $port)$results[]=['id'=>$scheme.':'.$port,'state'=>$scheme==='https'&&!$GLOBALS['tls_healthy']?'failed':'healthy'];if($GLOBALS['drop_diagnostic']??false)array_pop($results);if(is_callable($GLOBALS['on_probe']??null))$results=($GLOBALS['on_probe'])($results,count(self::$calls));return $results;}
 }
}
namespace XcVm\Cli\Commands {
 class SshSession {public static function open($ip,$port,&$error){$GLOBALS['ssh_calls']++;$job=$GLOBALS['store']->read($GLOBALS['active_job']);\check(!isset($job['secret']),'Credentials retained when remote work started');if(is_callable($GLOBALS['on_ssh_open']??null))($GLOBALS['on_ssh_open'])();$conn=(object)['id'=>$GLOBALS['ssh_calls']];$GLOBALS['ssh_targets'][]=['id'=>$conn->id,'ip'=>$ip,'port'=>$port];return $conn;}}
 class IndependentLbInstall {public static int $calls=0;public static function execute($args){self::$calls++;[$pos,$opts]=\XcVm\Domain\Server\InstallCredentials::splitOptions($args);$cred=\XcVm\Domain\Server\InstallCredentials::consume($opts['cred-file']);\check($cred['password']==='WORKER_SECRET','Credentials did not reach fixed installer');\check(!str_contains(json_encode($args),'WORKER_SECRET'),'Secret in argv');$GLOBALS['pdo']->prepare('UPDATE servers SET status=1,enabled=1,last_check_ago=? WHERE id=?')->execute([time(),(int)$pos[1]]);return 0;}}
}
namespace {
 require __DIR__.'/../panel/src/Core/Auth/Authorization.php';
 require __DIR__.'/../panel/src/Domain/Server/InstallCredentials.php';
 foreach(['InstallationStore','InstallationWizard','InstallationRunner'] as $file)require __DIR__.'/../panel/src/Domain/Assistant/'.$file.'.php';
 use XcVm\Domain\Assistant\{InstallationStore,InstallationRunner};
 define('XCVM_INDEPENDENT_LAB',true);define('SSH2_FINGERPRINT_SHA1',1);define('SSH2_FINGERPRINT_HEX',2);define('SSH2_STREAM_STDERR',1);
 function check($ok,$why){if(!$ok)throw new \RuntimeException($why);}
 class WorkerPdo extends PDO {
  public string $driver='sqlite';public array $sessionStatements=[];
  public function getAttribute(int $attribute):mixed{return $attribute===PDO::ATTR_DRIVER_NAME?$this->driver:parent::getAttribute($attribute);}
  public function exec(string $statement):int|false{if(preg_match('/^SET\b/i',$statement)){check($this->driver==='mysql','SQLite received a MySQL session command');check($statement==='SET SESSION wait_timeout=3000, interactive_timeout=3000','Worker changed global policy or used an unbounded session timeout');$this->sessionStatements[]=$statement;return 0;}return parent::exec($statement);}
 }
 function ssh2_fingerprint($conn,...$args){return str_repeat(($GLOBALS['bad_fingerprint_connection']??0)===$conn->id?'b':'a',40);}
 function ssh2_auth_password($conn,$user,$password){check($user==='root'&&$password==='WORKER_SECRET','Wrong SSH credentials');$GLOBALS['auth_sessions'][]=$conn->id;return !($GLOBALS['reject_authentication']??false);}
 function ssh2_disconnect($conn){$GLOBALS['closed_sessions'][]=$conn->id;}
 function ssh2_sftp($conn){$GLOBALS['sftp_sessions'][]=$conn->id;return 1;}
 function ssh2_sftp_chmod($sftp,$remote,$mode){check($mode===0600,'Remote secret permissions');$GLOBALS['chmod_calls'][]=['path'=>$remote,'mode'=>$mode];return true;}
 class TestSftpStream {
  public $context;private string $path;private string $bytes='';
  public function stream_open($path,$mode,$options,&$opened){$this->path=parse_url($path,PHP_URL_PATH);return true;}
  public function stream_write($bytes){$this->bytes.=$bytes;return strlen($bytes);}
  public function stream_close(){$GLOBALS['uploads'][$this->path]=hash('sha256',$this->bytes);$GLOBALS['upload_bytes'][$this->path]=$this->bytes;if(is_callable($GLOBALS['on_upload']??null))($GLOBALS['on_upload'])($this->path);}
  public function stream_stat(){return [];}
  public function stream_flush(){return true;}
 }
 stream_wrapper_register('ssh2.sftp',TestSftpStream::class);
 function ssh2_exec($conn,$command){
  check(!str_contains($command,'WORKER_SECRET'),'SSH password appeared in remote command');$GLOBALS['remote_commands'][]=$command;
  preg_match('/__AI_INSTALL_[a-f0-9]+__/',$command,$m);$output='';
  if(str_contains($command,'mktemp -d'))$output="/root/horus-ai-install.abcdefgh\n";
  if(str_contains($command,'sha256sum'))foreach($GLOBALS['uploads'] as $path=>$hash)if(str_contains($command,$path))$output=$hash."\n";
  $fails=$GLOBALS['preflight_fails']||(($GLOBALS['occupied_port']??0)>0&&str_contains($command,'ss -H -lnt')&&str_contains($command,'sport = :'.$GLOBALS['occupied_port']));
  $f=fopen('php://temp','w+');fwrite($f,$output."\n".$m[0].($fails?'1':'0')."\n");rewind($f);return $f;
 }
 function ssh2_fetch_stream(...$args){return fopen('php://temp','w+');}
 $root=sys_get_temp_dir().'/install-worker-'.bin2hex(random_bytes(6));mkdir($root,0700);define('BIN_PATH',$root.'/');define('MAIN_HOME',$root.'/panel/src/');define('CONFIG_PATH',$root.'/config/');mkdir($root.'/deployment');mkdir($root.'/tls');file_put_contents($root.'/tls/server.crt','TEST_CERT');foreach(['proxy_agent.py','proxy_config.py','install_proxy.py','proxy_ip_tls.py','proxy_nginx.py','proxy_nginx_upgrade.py'] as $file)file_put_contents($root.'/deployment/'.$file,'TEST_PACKAGE');$uploads=[];$tls_healthy=true;
 $store=new InstallationStore($root.'/jobs');$pdo=new WorkerPdo('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$db=(object)['dbh'=>$pdo];
 $pdo->exec('CREATE TABLE users(id INTEGER,status INTEGER,member_group_id INTEGER);INSERT INTO users VALUES(1,1,1)');
 $pdo->exec('CREATE TABLE servers(id INTEGER PRIMARY KEY AUTOINCREMENT,server_name TEXT,server_ip TEXT,private_ip TEXT,server_type INTEGER,is_main INTEGER,enabled INTEGER,status INTEGER,serve_only INTEGER,total_clients INTEGER,network_interface TEXT,ssh_hostkey_sha1 TEXT,last_check_ago INTEGER,proxy_key_gen INTEGER NOT NULL DEFAULT 0)');
 $runner=new InstallationRunner($store,$pdo);$ssh_calls=0;$preflight_fails=false;
 function queueJob():array {global $store,$active_job;$active_job=bin2hex(random_bytes(16));$job=['id'=>$active_job,'actor'=>1,'state'=>'queued','phase'=>'queued','expires'=>time()+60,'secret'=>$store->seal('WORKER_SECRET'),'data'=>['kind'=>'lb','name'=>'test','ip'=>'9.9.9.9','ssh_port'=>22,'fingerprint'=>str_repeat('a',40),'capacity'=>100]];$store->write($job);return $job;}
 function savedProxyJob(array $overrides=[],string $tls='later'):array {
  global $pdo,$store;
  $pdo->exec('DELETE FROM servers');
  \XcVm\Core\Proxy\ProxyProfiles::$docs=[];\XcVm\Core\Proxy\ProxyProfiles::$saves=[];\XcVm\Core\Proxy\ProxyProfiles::$enrollmentCalls=[];\XcVm\Core\Proxy\ProxyProfiles::$enrollmentRequests=[];\XcVm\Core\Proxy\ProxyProfiles::$documentCalls=0;\XcVm\Core\Proxy\ProxyProfiles::$bindings=[];\XcVm\Core\Proxy\ProxyProfiles::$appCalls=0;\XcVm\Core\Proxy\ProxyDiagnostics::$calls=[];\XcVm\Core\Proxy\ProxyDiagnostics::$trust=[];
  foreach(['uploads','upload_bytes','remote_commands','auth_sessions','sftp_sessions','closed_sessions','chmod_calls','ssh_targets'] as $name)$GLOBALS[$name]=[];
  foreach(['preflight_fails','reject_authentication','drop_diagnostic'] as $name)$GLOBALS[$name]=false;
  $GLOBALS['tls_healthy']=true;$GLOBALS['bad_fingerprint_connection']=0;$GLOBALS['occupied_port']=0;$GLOBALS['on_upload']=null;$GLOBALS['on_document']=null;$GLOBALS['on_enrollment']=null;$GLOBALS['on_probe']=null;
  $profile=array_replace(['name'=>'Saved multiport edge','server_ip'=>'9.9.9.8','enabled'=>true,'parent_ids'=>[7,8],'default_parent_id'=>8,
   'http_ports'=>[80,8081],'https_ports'=>[443,8443],'connection_limit'=>1200,'prefer_https'=>true,'monitor_enabled'=>true,'monitor_ca'=>'CONFIGURED_PROXY_CA',
   'hosts'=>[['host'=>'first.example.test','parent_id'=>7,'certificate'=>'auto'],['host'=>'second.example.test','parent_id'=>8,'certificate'=>'auto']]],$overrides);
  $pdo->prepare('INSERT INTO servers(id,server_name,server_ip,private_ip,server_type,is_main,enabled,status,proxy_key_gen) VALUES(100,?,?,\'\',1,0,0,3,7)')->execute([$profile['name'],$profile['server_ip']]);
  $doc=['id'=>100,'revision'=>bin2hex(random_bytes(32)),'profile'=>$profile];\XcVm\Core\Proxy\ProxyProfiles::$docs[100]=$doc;
  $job=queueJob();$job['data']=array_replace($job['data'],['kind'=>'proxy','name'=>$profile['name'],'ip'=>$profile['server_ip'],'ssh_port'=>2222,
   'profile_id'=>100,'profile_revision'=>$doc['revision'],'profile_generation'=>7,'tls_mode'=>$tls,'capacity'=>$profile['connection_limit'],
   'http_ports'=>$profile['http_ports'],'https_ports'=>$profile['https_ports'],'hosts'=>$profile['hosts']]);
  $store->write($job);return [$job,$doc];
 }
 try {
  $job=queueJob();$runner->tick();$done=$store->read($job['id']);check($done['state']==='succeeded'&&$done['result']==='node_heartbeat_verified','Worker did not verify heartbeat');check(!isset($done['secret']),'Secret retained');check(!glob($root.'/install/*.cred'),'Credential handoff not consumed');
  $runner->tick();check(\XcVm\Cli\Commands\IndependentLbInstall::$calls===1&&$ssh_calls===1,'Worker replayed completed installation');
  $job=queueJob();$runner->tick();check($store->read($job['id'])['result']==='existing_server'&&$ssh_calls===1,'Existing server reached SSH');
  $pdo->exec('DELETE FROM servers');$preflight_fails=true;$job=queueJob();$runner->tick();check($store->read($job['id'])['result']==='fresh_server_required','Failed preflight ignored');check((int)$pdo->query('SELECT COUNT(*) FROM servers')->fetchColumn()===0,'Created row after refused preflight');
  $pdo->exec('UPDATE users SET status=0');$job=queueJob();$before=$ssh_calls;$runner->tick();check($store->read($job['id'])['result']==='permission_revoked'&&$ssh_calls===$before,'Revoked actor executed');
  $pdo->exec('UPDATE users SET status=1');$preflight_fails=false;
  $job=queueJob();$job['data']['kind']='proxy';$job['data']['parent_id']=7;$job['data']['tls_mode']='public_ip';$store->write($job);$runner->tick();
  $done=$store->read($job['id']);check($done['state']==='succeeded'&&$done['result']==='proxy_ports_verified','Proxy verification failed');
  foreach(['proxy_nginx.py','proxy_nginx_upgrade.py'] as $file)check(isset($uploads['/root/horus-ai-install.abcdefgh/'.$file]),'Managed nginx dependency did not reach the proxy');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[$done['server_id']]['profile']['hosts'][0]['certificate']==='public-ip','Public TLS alias was not applied');
  check(!glob($root.'/jobs/.enrollment-*'),'Temporary enrollment retained');
  $pdo->exec('DELETE FROM servers');$tls_healthy=false;
  $job=queueJob();$job['data']['kind']='proxy';$job['data']['parent_id']=7;$job['data']['tls_mode']='later';$store->write($job);$runner->tick();check($store->read($job['id'])['state']==='attention','Failed TLS probe was treated as healthy');
  check(!str_contains(json_encode($store->all()),'WORKER_SECRET'),'Worker secret leakage');

  // An existing saved profile is an installation target, not a request to create
  // or replace its routes. Every configured listener must be accounted for.
  [$job,$doc]=savedProxyJob();$connectionsBefore=$ssh_calls;$runner->tick();$done=$store->read($job['id']);
  check($done['state']==='succeeded'&&$done['result']==='proxy_ports_verified'&&$done['server_id']===100,'Saved proxy did not verify all listeners');
  check((int)$pdo->query('SELECT COUNT(*) FROM servers')->fetchColumn()===1,'Saved installation created a duplicate server');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Saved profile was rewritten during installation');
  check(count(\XcVm\Core\Proxy\ProxyDiagnostics::$calls)===1,'Saved listener verification was skipped');
  check(\XcVm\Core\Proxy\ProxyDiagnostics::$calls[0]['profile']['http_ports']===[80,8081]&&\XcVm\Core\Proxy\ProxyDiagnostics::$calls[0]['profile']['https_ports']===[443,8443],'Multiport verification lost ports');
  check(\XcVm\Core\Proxy\ProxyDiagnostics::$trust===[['timeout'=>5,'ca'=>'CONFIGURED_PROXY_CA']],'Listener diagnostics ignored the configured strict TLS CA');
  check(\XcVm\Core\Proxy\ProxyProfiles::$enrollmentCalls[0]['generation']===7,'Saved installation enrolled an unreviewed key generation');
  check(\XcVm\Core\Proxy\ProxyProfiles::$enrollmentRequests===[['id'=>100,'revision'=>$doc['revision'],'generation'=>7]],'Enrollment issuance was not bound to the reviewed revision and generation');
  foreach([80,8081,443,8443] as $port)check(str_contains($remote_commands[0],'sport = :'.$port),'Fresh preflight omitted a configured port');
  check($auth_sessions===[$connectionsBefore+1,$connectionsBefore+2]&&$sftp_sessions===[$connectionsBefore+2],'SFTP did not use its separately authenticated, pinned SSH connection');
  check(count($chmod_calls)===7,'Expected six fixed scripts and one private enrollment');
  foreach($chmod_calls as $mode)check($mode['mode']===0600,'SFTP file was not private');
  foreach($upload_bytes as $bytes)check(!str_contains($bytes,'WORKER_SECRET'),'SSH password entered an uploaded file');
  check(!glob($root.'/jobs/.enrollment-*'),'Successful saved install retained private staging');
  $beforeCalls=$ssh_calls;$runner->tick();check($ssh_calls===$beforeCalls,'Completed saved installation was replayed');

  // Issuing an IP certificate changes only the matching IP alias, retaining
  // named hosts, upstream choices and every saved listener.
  foreach([false,true] as $alreadyHasIpHost){
   $hosts=[['host'=>'first.example.test','parent_id'=>7,'certificate'=>'auto'],['host'=>'second.example.test','parent_id'=>8,'certificate'=>'auto']];
   if($alreadyHasIpHost)array_splice($hosts,1,0,[['host'=>'9.9.9.8','parent_id'=>8,'certificate'=>'auto']]);
   [$job,$doc]=savedProxyJob(['hosts'=>$hosts],'public_ip');$runner->tick();$done=$store->read($job['id']);$actual=\XcVm\Core\Proxy\ProxyProfiles::$docs[100]['profile'];
   check($done['state']==='succeeded'&&$done['result']==='proxy_ports_verified','Public IP TLS installation failed');
   $withoutHosts=$actual;unset($withoutHosts['hosts']);$original=$doc['profile'];unset($original['hosts']);check($withoutHosts===$original,'Public TLS replaced saved listener or upstream settings');
   $named=array_values(array_filter($actual['hosts'],static fn($host)=>$host['host']!=='9.9.9.8'));check($named===array_values(array_filter($hosts,static fn($host)=>$host['host']!=='9.9.9.8')),'Public TLS replaced named-host routes');
   $ipHosts=array_values(array_filter($actual['hosts'],static fn($host)=>$host['host']==='9.9.9.8'));check(count($ipHosts)===1&&$ipHosts[0]['certificate']==='public-ip','IP certificate alias missing or duplicated');
   check($ipHosts[0]['parent_id']===($alreadyHasIpHost?8:0),'Existing IP host upstream changed');
   check(array_column(\XcVm\Core\Proxy\ProxyProfiles::$saves,'action')===['assistant_tls'],'Public TLS unexpectedly recreated the proxy');
   check(\XcVm\Core\Proxy\ProxyProfiles::$saves[0]['expected_generation']===7,'Public TLS save was not bound to the reviewed enrollment generation');
  }

  // A deliberately disabled profile stays disabled. A service installation is
  // reported separately from successful public routing or viewer readiness.
  [$job,$doc]=savedProxyJob(['enabled'=>false]);$runner->tick();$done=$store->read($job['id']);
  check($done['state']==='succeeded'&&$done['result']==='proxy_installed_disabled','Disabled installation was presented as verified public routing');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Installer enabled or rewrote a disabled profile');
  check(\XcVm\Core\Proxy\ProxyDiagnostics::$calls===[],'Disabled profile was treated as an enabled route');
  check(count(array_filter($remote_commands,static fn($command)=>str_contains($command,'systemctl is-active --quiet horus-proxy-agent.service')&&str_contains($command,'horus-proxy-nginx.service')))===1,'Disabled install did not verify its services');

  // Changing the reviewed configuration before execution cannot reach SSH.
  [$job,$doc]=savedProxyJob();\XcVm\Core\Proxy\ProxyProfiles::$docs[100]['revision']=str_repeat('e',64);$edited=\XcVm\Core\Proxy\ProxyProfiles::$docs[100];$beforeCalls=$ssh_calls;$runner->tick();
  check($store->read($job['id'])['result']==='profile_changed'&&$ssh_calls===$beforeCalls,'Stale saved revision reached SSH');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$edited,'Stale installation overwrote the administrator edit');

  // Rotating credentials invalidates a reviewed plan even when no profile
  // fields or document revision changed. Unversioned plans are invalid too.
  foreach(['rotated','missing','zero','string'] as $invalidGeneration){
   [$job,$doc]=savedProxyJob();
   if($invalidGeneration==='rotated')$pdo->exec('UPDATE servers SET proxy_key_gen=8 WHERE id=100');
   elseif($invalidGeneration==='missing')unset($job['data']['profile_generation']);
   else $job['data']['profile_generation']=$invalidGeneration==='zero'?0:'7';
   $store->write($job);$beforeCalls=$ssh_calls;$runner->tick();
   check($store->read($job['id'])['result']==='profile_changed'&&$ssh_calls===$beforeCalls,'Unreviewed enrollment generation reached SSH');
   check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Invalid generation changed the saved profile');
  }

  // Rotate after the final savedProxy row snapshot was read, so that its
  // revision remains valid. The worker must retain the plan's generation,
  // rather than adopt this new generation as its own before enrollment.
  [$job,$doc]=savedProxyJob();$rotated=false;
  $on_document=static function($id,$call)use(&$rotated){if($id===100&&$call===3){$GLOBALS['pdo']->exec('UPDATE servers SET proxy_key_gen=8 WHERE id=100');$rotated=true;}};
  $runner->tick();$on_document=null;$done=$store->read($job['id']);
  check($rotated&&$done['state']==='failed'&&$done['result']==='profile_changed','Worker adopted an enrollment generation rotated after the saved snapshot');
  check($uploads===[]&&\XcVm\Core\Proxy\ProxyProfiles::$enrollmentCalls===[],'Changed enrollment reached remote transfer');
  check($pdo->query('SELECT ssh_hostkey_sha1 FROM servers WHERE id=100')->fetchColumn()===null,'Changed enrollment allowed server metadata mutation');
  check((int)$pdo->query('SELECT proxy_key_gen FROM servers WHERE id=100')->fetchColumn()===8&&\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Generation race overwrote the new enrollment or profile');

  // A rotation or edit after the last pre-enrollment check must be rejected
  // while issuing the credential, before any new secret or file is sent.
  foreach(['generation','revision'] as $changedAtEnrollment){
   [$job,$doc]=savedProxyJob();$edited=$doc;$changed=false;
   $on_enrollment=static function($id)use($changedAtEnrollment,&$edited,&$changed){if($changedAtEnrollment==='generation')$GLOBALS['pdo']->exec('UPDATE servers SET proxy_key_gen=8 WHERE id=100');else{$edited['revision']=str_repeat('d',64);$edited['profile']['name']='Administrator edit before enrollment';\XcVm\Core\Proxy\ProxyProfiles::$docs[$id]=$edited;}$changed=true;};
   $runner->tick();$on_enrollment=null;$done=$store->read($job['id']);
   check($changed&&$done['state']==='failed'&&$done['result']==='profile_changed','Enrollment issued credentials after its reviewed state changed');
   check(\XcVm\Core\Proxy\ProxyProfiles::$enrollmentRequests===[['id'=>100,'revision'=>$doc['revision'],'generation'=>7]],'Enrollment boundary lost the reviewed plan state');
   check(\XcVm\Core\Proxy\ProxyProfiles::$enrollmentCalls===[]&&$uploads===[],'Changed enrollment disclosed new-generation credentials or transferred files');
   check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$edited&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Enrollment rejection replaced or disabled the current profile');
   check((int)$pdo->query('SELECT proxy_key_gen FROM servers WHERE id=100')->fetchColumn()===($changedAtEnrollment==='generation'?8:7),'Enrollment rejection changed the current generation');
   check(!array_filter($remote_commands,static fn($command)=>str_contains($command,'mktemp -d'))&&!glob($root.'/jobs/.enrollment-*'),'Rejected enrollment created private remote or local staging');
  }

  // An administrator edit made while files are transferring also survives the
  // failed job; cleanup must not disable or roll back that later revision.
  [$job,$doc]=savedProxyJob();$edited=null;
  $on_upload=static function($path)use(&$edited){if($edited!==null)return;$current=\XcVm\Core\Proxy\ProxyProfiles::$docs[100];$current['revision']=str_repeat('f',64);$current['profile']['name']='Administrator edit during transfer';$current['profile']['connection_limit']=2700;\XcVm\Core\Proxy\ProxyProfiles::$docs[100]=$edited=$current;};
  $runner->tick();$on_upload=null;$done=$store->read($job['id']);
  check($done['state']==='failed'&&$done['result']==='profile_changed','Concurrent saved revision was accepted');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$edited&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Failure cleanup replaced or disabled a later administrator revision');
  check(!glob($root.'/jobs/.enrollment-*'),'Failed saved install retained temporary enrollment');

  // A credential rotation during SFTP has the same document revision. The
  // obsolete worker must stop without disabling the administrator's profile
  // or changing the freshly rotated enrollment generation.
  [$job,$doc]=savedProxyJob([],'public_ip');$rotated=false;
  $on_upload=static function($path)use(&$rotated){if(!$rotated){$GLOBALS['pdo']->exec('UPDATE servers SET proxy_key_gen=8 WHERE id=100');$rotated=true;}};
  $runner->tick();$on_upload=null;$done=$store->read($job['id']);
  check($rotated&&$done['state']==='failed'&&$done['result']==='profile_changed','Credential rotation during SFTP did not stop the obsolete worker');
  check((int)$pdo->query('SELECT proxy_key_gen FROM servers WHERE id=100')->fetchColumn()===8&&\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Failure cleanup changed the rotated enrollment or disabled the current profile');
  $oldEnrollment=json_decode($upload_bytes['/root/horus-ai-install.abcdefgh/enrollment.json'],true,512,JSON_THROW_ON_ERROR);
  $newEnrollment=\XcVm\Core\Proxy\ProxyProfiles::app()->enrollment(100,'https://8.8.8.8/horus-proxy/v1/sync','TEST_CERT');
  check($oldEnrollment['generation']===7&&$newEnrollment['generation']===8&&$oldEnrollment['key']!==$newEnrollment['key'],'Enrollment credentials did not remain generation-specific');
  check(\XcVm\Core\Proxy\ProxyDiagnostics::$calls===[]&&!array_filter($remote_commands,static fn($command)=>str_contains($command,'proxy_ip_tls.py setup')),'Obsolete enrollment proceeded to TLS or routing verification');
  check(!glob($root.'/jobs/.enrollment-*'),'Rotated install retained temporary enrollment');

  // The selected additional port is occupied. If it were omitted from the
  // fresh-server check, this fixture would otherwise install successfully.
  [$job,$doc]=savedProxyJob();$occupied_port=8443;$runner->tick();$done=$store->read($job['id']);
  check($done['result']==='fresh_server_required'&&$uploads===[],'Occupied configured TLS port reached package transfer');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc,'Failed fresh check changed saved settings');

  // Both the command channel and the independent SFTP channel must pin the
  // reviewed host before disclosing the root password on that connection.
  foreach([1,2] as $whichConnection){
   [$job,$doc]=savedProxyJob();$bad_fingerprint_connection=$ssh_calls+$whichConnection;$runner->tick();$done=$store->read($job['id']);
   check($done['result']==='ssh_fingerprint','Changed SSH host key was accepted');
   check(count($auth_sessions)===$whichConnection-1&&$sftp_sessions===[]&&$uploads===[],'Password or files reached an unpinned SSH connection');
   check(count($closed_sessions)===$whichConnection,'Rejected SSH connection was not closed');
   check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc,'Changed SSH host key altered profile');
  }

  // Even healthy partial diagnostics cannot represent all saved ports as ready.
  [$job,$doc]=savedProxyJob();$drop_diagnostic=true;$runner->tick();$done=$store->read($job['id']);
  check($done['state']==='attention'&&$done['result']==='proxy_installed_check_tls_firewall','Incomplete listener diagnostics were announced as success');
  check(count(\XcVm\Core\Proxy\ProxyDiagnostics::$calls)===1,'Incomplete diagnostics were retried as a policy propagation delay');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]['profile']['enabled']===false,'Unverified new routing remained enabled');
  check(!str_contains(json_encode($store->all()),'WORKER_SECRET'),'Saved worker secret leaked to retained job state');
  foreach($remote_commands as $command)check(!str_contains($command,'WORKER_SECRET'),'Secret appeared in command arguments');

  // A newly enabled origin can need one policy poll. Retry diagnostics only;
  // keep the same installed package, connections and reviewed configuration.
  [$job,$doc]=savedProxyJob();$connectionsBefore=$ssh_calls;
  $on_probe=static function($rows,$call){return $call===1?array_map(static fn($row)=>array_replace($row,['state'=>'unsupported','code'=>'PROBE_UNAVAILABLE','http_status'=>404]),$rows):$rows;};
  $runner->tick();$on_probe=null;$done=$store->read($job['id']);
  check($done['state']==='succeeded'&&$done['result']==='proxy_ports_verified'&&count(\XcVm\Core\Proxy\ProxyDiagnostics::$calls)===2,'Policy propagation was not rechecked before reporting success');
  check(\XcVm\Core\Proxy\ProxyDiagnostics::$calls===[$doc,$doc],'Retry used a different configuration or revision');
  check(\XcVm\Core\Proxy\ProxyDiagnostics::$trust===[['timeout'=>5,'ca'=>'CONFIGURED_PROXY_CA'],['timeout'=>5,'ca'=>'CONFIGURED_PROXY_CA']],'Retry discarded the configured strict CA');
  check($ssh_calls===$connectionsBefore+2&&count(array_filter($remote_commands,static fn($command)=>str_contains($command,'python3 ')&&str_contains($command,'/install_proxy.py')))===1,'Diagnostic retry reconnected or reran the installer');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$doc&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Diagnostic retry rewrote the saved profile');
  check(!str_contains(json_encode($store->all()),'WORKER_SECRET')&&!glob($root.'/jobs/.enrollment-*'),'Retry leaked a password or retained private staging');

  // Failed TLS or connections remain actionable failures, even if other
  // ports still return the transient policy-unavailable result.
  foreach(['TLS_FAILED','CONNECT_FAILED'] as $failure){
   [$job,$doc]=savedProxyJob();
   $on_probe=static function($rows,$call)use($failure){$rows=array_map(static fn($row)=>array_replace($row,['state'=>'unsupported','code'=>'PROBE_UNAVAILABLE','http_status'=>404]),$rows);$rows[0]=array_replace($rows[0],['state'=>'failed','code'=>$failure,'http_status'=>0]);return $rows;};
   $runner->tick();$on_probe=null;$done=$store->read($job['id']);
   check($done['state']==='attention'&&count(\XcVm\Core\Proxy\ProxyDiagnostics::$calls)===1,'TLS or connection failure was retried as a policy propagation delay');
   check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]['profile']['enabled']===false,'Failed listener remained enabled');
  }

  // A generation rotation or administrator edit while the first 404 result
  // is being produced must win immediately, without another probe or save.
  foreach(['generation','revision'] as $changedDuringProbe){
   [$job,$doc]=savedProxyJob();$edited=$doc;
   $on_probe=static function($rows,$call)use($changedDuringProbe,&$edited){if($changedDuringProbe==='generation')$GLOBALS['pdo']->exec('UPDATE servers SET proxy_key_gen=8 WHERE id=100');else{$edited['revision']=str_repeat('c',64);$edited['profile']['name']='Administrator edit during policy verification';$edited['profile']['connection_limit']=1900;\XcVm\Core\Proxy\ProxyProfiles::$docs[100]=$edited;}return array_map(static fn($row)=>array_replace($row,['state'=>'unsupported','code'=>'PROBE_UNAVAILABLE','http_status'=>404]),$rows);};
   $runner->tick();$on_probe=null;$done=$store->read($job['id']);
   check($done['state']==='failed'&&$done['result']==='profile_changed'&&count(\XcVm\Core\Proxy\ProxyDiagnostics::$calls)===1,'Changed profile continued retrying stale diagnostics');
   check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]===$edited&&\XcVm\Core\Proxy\ProxyProfiles::$saves===[],'Retry failure cleanup overwrote or disabled an administrator change');
   check((int)$pdo->query('SELECT proxy_key_gen FROM servers WHERE id=100')->fetchColumn()===($changedDuringProbe==='generation'?8:7),'Retry cleanup changed the current enrollment generation');
   check(!glob($root.'/jobs/.enrollment-*'),'Interrupted verification retained private staging');
  }

  // A healthy result cannot finish a job whose administrator was revoked
  // while the probe was in progress. The owned unchanged profile is disabled.
  [$job,$doc]=savedProxyJob();
  $on_probe=static function($rows,$call){$GLOBALS['pdo']->exec('UPDATE users SET status=0');return $rows;};
  $runner->tick();$on_probe=null;$pdo->exec('UPDATE users SET status=1');$done=$store->read($job['id']);
  check($done['state']==='failed'&&$done['result']==='permission_revoked'&&count(\XcVm\Core\Proxy\ProxyDiagnostics::$calls)===1,'Revoked administrator completed a healthy probe result');
  check(\XcVm\Core\Proxy\ProxyProfiles::$docs[100]['profile']['enabled']===false&&array_column(\XcVm\Core\Proxy\ProxyProfiles::$saves,'action')===['assistant_install_attention'],'Revoked job did not disable its owned unverified profile');

  // Only the long-running CLI worker's MySQL session needs the larger idle
  // cap, before either SSH connection or a bound proxy repository is used.
  check($pdo->sessionStatements===[],'SQLite worker received MySQL session settings');
  [$job,$doc]=savedProxyJob();$pdo->driver='mysql';$firstSshChecked=false;
  $on_ssh_open=static function()use($pdo,&$firstSshChecked){check($pdo->sessionStatements===['SET SESSION wait_timeout=3000, interactive_timeout=3000'],'Worker reached SSH before extending only its own PDO session');$firstSshChecked=true;};
  $runner->tick();$on_ssh_open=null;$done=$store->read($job['id']);
  check($firstSshChecked&&$done['state']==='succeeded'&&$done['result']==='proxy_ports_verified','Long-running MySQL worker did not finish with its extended PDO session');
  check(count(\XcVm\Core\Proxy\ProxyProfiles::$bindings)===3&&\XcVm\Core\Proxy\ProxyProfiles::$appCalls===0,'Proxy operations used the default factory instead of the extended worker PDO');
  foreach(\XcVm\Core\Proxy\ProxyProfiles::$bindings as $binding)check($binding['pdo']===$pdo,'Proxy queries escaped onto another database session');
  check($pdo->sessionStatements===['SET SESSION wait_timeout=3000, interactive_timeout=3000'],'Worker altered another session or global idle policy');
  $pdo->exec('UPDATE users SET status=0');$job=queueJob();$beforeCalls=$ssh_calls;$runner->tick();$pdo->exec('UPDATE users SET status=1');
  check($store->read($job['id'])['result']==='permission_revoked'&&$ssh_calls===$beforeCalls&&count($pdo->sessionStatements)===1,'Unauthorized actor extended the MySQL session or reached SSH');
  echo "PASS: durable worker, LB boundary, saved multiport/multihost preservation, disabled installs, revision and enrollment races, pinned private SFTP, occupied ports, policy propagation retries, strict complete diagnostics and isolated MySQL session lifetime\n";
 } finally {foreach(['jobs','install','deployment','tls'] as $dir){foreach(glob($root.'/'.$dir.'/{*,.*}',GLOB_BRACE)?:[] as $file)if(is_file($file))unlink($file);if(is_dir($root.'/'.$dir))rmdir($root.'/'.$dir);}rmdir($root);}
}
