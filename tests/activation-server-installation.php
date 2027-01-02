<?php
declare(strict_types=1);
class ActivationTestAuth {public static function getPermissions(int $id): array {return $GLOBALS['freshPermissions'];}}
class_alias(ActivationTestAuth::class,'XcVm\\Core\\Auth\\AuthRepository');
$base=__DIR__.'/../panel/src/';
foreach(['Core/Auth/Authorization.php','Core/Util/AtomicFile.php','Domain/Server/InstallCredentials.php','Domain/Assistant/InstallationStore.php','Domain/Assistant/InstallationWizard.php','Domain/Assistant/ActivationReconciliation.php','Domain/Assistant/ActivationInstallation.php','Domain/Activation/ActivationProfiles.php','Public/Controllers/ActivationServersUi.php'] as $file)require $base.$file;
use XcVm\Domain\Assistant\{InstallationStore,InstallationWizard,ActivationInstallation};
use XcVm\Domain\Activation\ActivationProfiles;
use XcVm\Public\Controllers\ActivationServersUi;
define('XCVM_INDEPENDENT_LAB',true);
$checks=0;function check(bool $value,string $label):void {global $checks;if(!$value)throw new RuntimeException($label);$checks++;}
function refusal(callable $call,string $expected):void {try{$call();}catch(Throwable $e){check($e->getMessage()===$expected,'Refusal '.$e->getMessage().' expected '.$expected);return;}throw new RuntimeException('Missing refusal '.$expected);}
$directory=sys_get_temp_dir().'/activation-install-'.bin2hex(random_bytes(8));mkdir($directory,0700);
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,status INTEGER,member_group_id INTEGER,username TEXT);CREATE TABLE servers(id INTEGER PRIMARY KEY,is_main INTEGER,server_type INTEGER,server_ip TEXT,server_name TEXT);CREATE TABLE activation_code_groups(id INTEGER PRIMARY KEY,name TEXT,owner_id INTEGER)');
$pdo->exec("INSERT INTO users VALUES(1,1,1,'admin');INSERT INTO servers VALUES(1,1,0,'8.8.8.8','MAIN'),(2,0,0,'9.9.9.9','LB');INSERT INTO activation_code_groups VALUES(10,'Test group',1)");
$db=(object)['dbh'=>$pdo];$rUserInfo=['id'=>1,'status'=>1,'member_group_id'=>1];$freshPermissions=$rPermissions=['is_admin'=>1,'advanced'=>[]];
$profiles=new ActivationProfiles($pdo,$directory.'/profiles');$store=new InstallationStore($directory.'/jobs');
$route=['name'=>'Client app','host'=>'activation.example.test','port'=>8444,'path'=>'/activation','backend'=>'native_rest','scope'=>'groups','group_ids'=>[10],'enabled'=>false];
$node=$profiles->save(0,['name'=>'LB activation','server_id'=>2,'server_ip'=>'9.9.9.9','routes'=>[$route]],'',['id'=>1]);
check($node['enabled']===false&&!$node['ready'],'Disabled creation default');
refusal(fn()=>$profiles->save($node['id'],['routes'=>[array_replace($route,['group_ids'=>[]])]],$node['revision']),'INVALID_ACTIVATION_SCOPE');
refusal(fn()=>$profiles->save($node['id'],['routes'=>[array_replace($route,['context_id'=>str_repeat('a',32)])]],$node['revision']),'INVALID_ACTIVATION_SCOPE');
refusal(fn()=>$profiles->save($node['id'],['name'=>'Wrong CAS'],str_repeat('0',64)),'ACTIVATION_PROFILE_CONFLICT');
check($profiles->get($node['id'])['revision']===$node['revision'],'Rejected changes preserve profile');
$profilesProxy=new class($profiles) {
 public function __construct(public ActivationProfiles $profiles){}
 public function get($id){return $this->profiles->get($id);}
 public function wire($id){return $this->profiles->wire($id);}
 public function enrollment($id){return ['schema'=>1,'node_id'=>$id,'generation'=>1,'key'=>str_repeat('c',64),'main_url'=>'https://main.example.test','main_ca'=>''];}
};
class FakeActivationRoot {
 public static array $statusOverrides=[];
 public string $fingerprint;public array $commands=[];public array $uploads=[];public bool $closed=false;public bool $failApply=false;public string $revision='';
 public function __construct(){ $this->fingerprint=str_repeat('b',40); }
 public function send($local,$remote){$data=file_get_contents($local);$this->uploads[$remote]=$data;if(str_ends_with($remote,'private.json')){$payload=json_decode($data,true);$this->revision=$payload['config']['revision'];check(!isset($payload['config']['tls']['test_secret']),'No local private TLS in wire');}}
 public function run($command,$timeout=45){$this->commands[]=$command;check(!str_contains($command,'FIXTURE_PASSWORD')&&!str_contains($command,str_repeat('c',64)),'Secret in command line');check(!preg_match('/(?:nginx|ffmpeg|mysql|redis|install_lb|independent_lb)/i',$command),'Playback command reached');if(str_contains($command,'UNSAFE_STATUS_FILE'))return json_encode(array_replace(['schema'=>1,'machine_id'=>str_repeat('e',32),'install_state'=>'owned','safe_to_close'=>true,'node_id'=>1,'main_origin'=>'https://main.example.test','service_state'=>'active','configured_revision'=>str_repeat('a',64),'config_version'=>1,'code_sha256'=>str_repeat('f',64),'enrollment'=>'MUST_NOT_ESCAPE'],self::$statusOverrides));if(!str_contains($command,'install_activation.py'))return '';
  if(str_contains($command,'--apply')){if($this->failApply)throw new RuntimeException('remote_timeout');check(str_contains($command,'--expected-machine-id')&&str_contains($command,'--expected-plan-sha256'),'Pinned confirmation missing');return json_encode(['ok'=>true,'health'=>true,'applied_revision'=>$this->revision,'state'=>'applied']);}
  return json_encode(['ok'=>true,'plan'=>['listeners'=>[8444],'main_origin'=>'https://main.example.test','existing_playback_services'=>'preserved','delivery'=>'dedicated_activation_service'],'plan_sha256'=>str_repeat('d',64),'machine_id'=>str_repeat('e',32),'conflicts'=>[],'impact'=>['activation-only']]);
 }
 public function close(){ $this->closed=true; }
}
$remotes=[];$pins=[];$factory=function($ip,$port,$password,$pin)use(&$remotes,&$pins){check($ip==='9.9.9.9'&&$port===22&&$password==='FIXTURE_PASSWORD','Wrong pinned target');$pins[]=$pin;$remote=new FakeActivationRoot();$remotes[]=$remote;return $remote;};
$builder=function()use($directory){$file=tempnam($directory,'package-');file_put_contents($file,str_repeat('PUBLIC_PACKAGE',20));return $file;};
$installer=new ActivationInstallation($store,$pdo,$factory,$builder,$profilesProxy);
$input=['operation'=>'activation_install_prepare','id'=>(string)$node['id'],'revision'=>$node['revision'],'ssh_port'=>'22','root_username'=>'root','root_password'=>'FIXTURE_PASSWORD','tls_cert_file'=>'/etc/ssl/server.crt','tls_key_file'=>'/etc/ssl/private/server.key'];
try{
 $_SESSION=[];$token=ActivationServersUi::csrf();$_SERVER=['REQUEST_METHOD'=>'POST','HTTP_X_REQUESTED_WITH'=>'XMLHttpRequest'];$_POST=['csrf'=>$token];check(ActivationServersUi::mutationAllowed(),'Valid CSRF refused');$_POST['csrf']='wrong';check(!ActivationServersUi::mutationAllowed(),'Invalid CSRF accepted');$_POST['csrf']=[];check(!ActivationServersUi::mutationAllowed(),'Array CSRF accepted');$_POST=['csrf'=>$token];$_SERVER['REQUEST_METHOD']='GET';check(!ActivationServersUi::mutationAllowed(),'GET mutation accepted');
 $rPermissions=['is_admin'=>0,'advanced'=>[]];refusal(fn()=>$installer->handle($input,1),'FORBIDDEN');$rPermissions=$freshPermissions;
 $job=$installer->handle($input,1)['installation'];check($job['state']==='review'&&$job['fingerprint']===str_repeat('b',40),'No reviewed SSH fingerprint');
 check(!str_contains(json_encode($job),'FIXTURE_PASSWORD')&&!str_contains(json_encode($job),str_repeat('c',64)),'Public secret leaked');
 $private=$store->read($job['id']);check(!str_contains(json_encode($private),'FIXTURE_PASSWORD'),'Unsealed root password persisted');check($store->open($private['secret'])==='FIXTURE_PASSWORD','Cannot consume one-use secret');
 check(isset($private['data']['package_sha256']),'Package SHA not pinned');check($remotes[0]->closed,'Inspect channel left open');
 check((int)$pdo->query('SELECT COUNT(*) FROM servers')->fetchColumn()===2,'Fake playback node registered');
 refusal(fn()=>$installer->handle(['operation'=>'activation_install_status','job_id'=>$job['id']],2),'FORBIDDEN');
 refusal(fn()=>$installer->handle(['operation'=>'activation_install_confirm','job_id'=>$job['id'],'token'=>'wrong'],1),'STALE_PROPOSAL');
 $confirm=['operation'=>'activation_install_confirm','job_id'=>$job['id'],'token'=>$job['token']];$queued=$installer->handle($confirm,1)['installation'];check($queued['state']==='queued','Confirm not queued');refusal(fn()=>$installer->handle($confirm,1),'STALE_PROPOSAL');
 $private=$store->read($job['id']);$password=$store->open($private['secret']);unset($private['secret']);$store->write($private);$installer->perform($private,$password);check($private['state']==='succeeded','Apply failed');check($pins[1]===str_repeat('b',40),'Worker did not pin inspected SSH host');check(!isset($store->read($job['id'])['secret']),'Worker retained one-use password');check(!$profiles->get($node['id'])['ready'],'Installer forged signed readiness ACK');
 $private['state']='succeeded';$store->write($private);
 $next=$installer->handle($input,1)['installation'];$changed=$profiles->save($node['id'],['name'=>'Edited after review'],$node['revision'],['id'=>1]);refusal(fn()=>$installer->handle(['operation'=>'activation_install_confirm','job_id'=>$next['id'],'token'=>$next['token']],1),'profile_changed');
 $cancelled=$installer->handle(['operation'=>'activation_install_cancel','job_id'=>$next['id'],'token'=>$next['token']],1)['installation'];check($cancelled['state']==='cancelled'&&!isset($store->read($next['id'])['secret']),'Cancel retained secret');
 $input['revision']=$changed['revision'];$next=$installer->handle($input,1)['installation'];$expired=$store->read($next['id']);$expired['expires']=time()-1;$store->write($expired);check($installer->handle(['operation'=>'activation_install_status','job_id'=>$next['id']],1)['installation']['state']==='expired','Expiry ignored');check(!isset($store->read($next['id'])['secret']),'Expired secret retained');
 $next=$installer->handle($input,1)['installation'];$pdo->exec('UPDATE users SET status=0 WHERE id=1');refusal(fn()=>$installer->handle(['operation'=>'activation_install_confirm','job_id'=>$next['id'],'token'=>$next['token']],1),'permission_revoked');$pdo->exec('UPDATE users SET status=1 WHERE id=1');$rUserInfo=['id'=>1,'status'=>1,'member_group_id'=>1];$rPermissions=$freshPermissions;
 $uncertain=$store->read($next['id']);$uncertain['state']='unknown';$uncertain['expires']=time()-1000;unset($uncertain['secret']);$store->write($uncertain);refusal(fn()=>$installer->handle($input,1),'INSTALL_TARGET_BUSY');check(!isset($store->read($next['id'])['secret']),'Unknown job retained password');
 check(count($installer->pending(1))===1&&$installer->pending(1)[0]['state']==='unknown','Reload loses uncertain job');check($installer->pending(2)===[],'Pending job ownership leak');
 $accept=['operation'=>'activation_install_reconcile_accept','job_id'=>$next['id'],'token'=>$next['token']];refusal(fn()=>$installer->handle($accept,1),'STALE_PROPOSAL');
 $reconcile=['operation'=>'activation_install_reconcile','job_id'=>$next['id'],'token'=>$next['token'],'root_password'=>'FIXTURE_PASSWORD'];
 FakeActivationRoot::$statusOverrides=['machine_id'=>str_repeat('0',32)];refusal(fn()=>$installer->handle($reconcile,1),'INSTALL_MACHINE_MISMATCH');FakeActivationRoot::$statusOverrides=['node_id'=>999];refusal(fn()=>$installer->handle($reconcile,1),'INSTALL_IDENTITY_MISMATCH');FakeActivationRoot::$statusOverrides=[];
 $inspected=$installer->handle($reconcile,1)['installation'];check($inspected['state']==='unknown'&&$inspected['reconciliation']['evidence']['safe_to_close'],'Read-only inspection cleared uncertainty prematurely');check(!str_contains(json_encode($inspected),'MUST_NOT_ESCAPE')&&!isset($store->read($next['id'])['secret']),'Reconciliation secret retained/leaked');
 refusal(fn()=>$installer->handle($accept,1),'STALE_PROPOSAL');$accept['token']=$inspected['token'];$closed=$installer->handle($accept,1)['installation'];check($closed['state']==='reconciled','Explicit reviewed close failed');check(!$profiles->get($node['id'])['ready'],'Reconciliation forged readiness');check($installer->pending(1)===[],'Reconciled marker still blocks UI');
 $again=$installer->handle($input,1)['installation'];check($again['state']==='review','Reconciled target did not require fresh inspection');check(count(array_filter(array_merge(...array_map(static fn($remote)=>$remote->commands,$remotes)),static fn($command)=>str_contains($command,'--apply')))===1,'Reconciliation retried remote installation');
 $rUserInfo=['id'=>1,'status'=>1,'member_group_id'=>1];$rPermissions=$freshPermissions;
 $httpRoute=array_replace($route,['name'=>'HTTP client','protocol'=>'http','port'=>80]);$httpNode=$profiles->save(0,['name'=>'HTTP dedicated','server_ip'=>'8.8.4.4','routes'=>[$httpRoute]],'',['id'=>1]);
 $httpRemotes=[];$httpFactory=function($ip,$port,$password,$pin)use(&$httpRemotes){check($ip==='8.8.4.4'&&$port===22&&$password==='FIXTURE_PASSWORD','Wrong HTTP-only target');$remote=new FakeActivationRoot();$httpRemotes[]=$remote;return $remote;};
 $httpInstaller=new ActivationInstallation($store,$pdo,$httpFactory,$builder,$profilesProxy);$httpInput=['operation'=>'activation_install_prepare','id'=>(string)$httpNode['id'],'revision'=>$httpNode['revision'],'root_password'=>'FIXTURE_PASSWORD'];
 $httpJob=$httpInstaller->handle($httpInput,1)['installation'];check($httpJob['state']==='review','HTTP-only fresh install requires TLS');check($httpJob['plan']['routes'][0]['protocol']==='http','Reviewed plan hides protocol');
 $httpPayload=null;foreach($httpRemotes[0]->uploads as $path=>$bytes)if(str_ends_with($path,'private.json'))$httpPayload=json_decode($bytes,true);
 check(is_array($httpPayload)&&$httpPayload['config']['http_ports']===[80]&&$httpPayload['config']['https_ports']===[],'HTTP-only wire listener mismatch');check(!isset($httpPayload['tls']),'HTTP-only plan supplies TLS private paths');
 $privateHttp=$store->read($httpJob['id']);check($privateHttp['data']['tls_cert_file']===''&&$privateHttp['data']['tls_key_file']==='','HTTP-only retained certificate paths');
 $httpInstaller->handle(['operation'=>'activation_install_cancel','job_id'=>$httpJob['id'],'token'=>$httpJob['token']],1);
 $mixed=$profiles->save($httpNode['id'],['routes'=>[$httpRoute,array_replace($route,['name'=>'HTTPS client','protocol'=>'https','port'=>443])]],$httpNode['revision'],['id'=>1]);$httpInput['revision']=$mixed['revision'];
 refusal(fn()=>$httpInstaller->handle($httpInput,1),'INVALID_TLS_FILE');check(count($httpRemotes)===1,'Missing mixed TLS reached SSH');
 $httpInput['tls_cert_file']='/etc/ssl/server.crt';$httpInput['tls_key_file']='/etc/ssl/private/server.key';$mixedJob=$httpInstaller->handle($httpInput,1)['installation'];check($mixedJob['state']==='review','Mixed HTTP/HTTPS inspection failed');
 $mixedPayload=null;foreach($httpRemotes[1]->uploads as $path=>$bytes)if(str_ends_with($path,'private.json'))$mixedPayload=json_decode($bytes,true);
 check($mixedPayload['config']['http_ports']===[80]&&$mixedPayload['config']['https_ports']===[443]&&$mixedPayload['tls']['mode']==='provided','Mixed TLS override/listeners missing');
 $httpInstaller->handle(['operation'=>'activation_install_cancel','job_id'=>$mixedJob['id'],'token'=>$mixedJob['token']],1);check((int)$pdo->query('SELECT COUNT(*) FROM servers')->fetchColumn()===2,'HTTP capability created playback server');
 $all=require $base.'Public/Views/shared/activation_servers_i18n.php';foreach(['en','ar','fr','es'] as $language){check(array_keys($all[$language])===array_keys($all['en']),'Translation keys '.$language);check(!preg_match('/horus|حورس/i',implode(' ',$all[$language])),'Tenant branding leak '.$language);}
 echo 'PASS activation root/UI guards: '.$checks." checks\n";
}finally{
 $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($iterator as $entry){if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());}rmdir($directory);
}
