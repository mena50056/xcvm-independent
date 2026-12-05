<?php
declare(strict_types=1);

/** Saved-profile proxy installation: real policy/storage, no SSH or host mutation. */
class ProxyInstallWizardSSH {
    public static bool $fail = false;
    public static string $key = '';
    public static array $connections = [];
    public static int $closed = 0;
    public function connect(string $host, int $port): bool {
        self::$connections[] = [$host, $port];
        return !self::$fail;
    }
    public function hostKey(): string {return self::$key;}
    public function close(): void {self::$closed++;}
}
class_alias(ProxyInstallWizardSSH::class, 'XcVm\\Cli\\Commands\\SshSession');
require __DIR__.'/../panel/src/Core/Auth/Authorization.php';
require __DIR__.'/../panel/src/Core/Proxy/ProxyProfile.php';
require __DIR__.'/../panel/src/Core/Proxy/ProxyProfiles.php';
require __DIR__.'/../panel/src/Domain/Server/InstallCredentials.php';
require __DIR__.'/../panel/src/Domain/Assistant/InstallationStore.php';
require __DIR__.'/../panel/src/Domain/Assistant/InstallationWizard.php';

use XcVm\Core\Proxy\ProxyProfile;
use XcVm\Domain\Assistant\{InstallationStore, InstallationWizard};

define('XCVM_INDEPENDENT_LAB', true);
$root = sys_get_temp_dir().'/horus-proxy-root-wizard-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
define('CONFIG_PATH', $root.'/config/');
mkdir(CONFIG_PATH.'horus_proxy', 0700, true);
const ROOT_PASSWORD = 'QA_ROOT_PASSWORD_SENTINEL_123$[]';

function check(bool $condition, string $reason): void {
    if (!$condition) throw new RuntimeException($reason);
}
function refused(callable $operation, string $code): void {
    try {$operation();}
    catch (RuntimeException $error) {
        check($error->getMessage() === $code, 'Wrong refusal: '.$error->getMessage().' (expected '.$code.')');
        return;
    }
    throw new RuntimeException('Expected refusal: '.$code);
}
function profileWrite(array $document): void {
    file_put_contents(CONFIG_PATH.'horus_proxy/3.json', json_encode($document, JSON_THROW_ON_ERROR));
    chmod(CONFIG_PATH.'horus_proxy/3.json', 0600);
}
function scenario(string $name): array {
    global $root, $db, $rUserInfo, $rPermissions;
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE servers (id INTEGER PRIMARY KEY,server_name TEXT,server_ip TEXT,private_ip TEXT,server_type INTEGER,is_main INTEGER,enabled INTEGER,https_broadcast_port INTEGER,proxy_signed INTEGER,last_check_ago INTEGER)');
    $pdo->exec("INSERT INTO servers VALUES
        (1,'MAIN','8.8.8.8','10.1.0.1',0,1,1,443,0,0),
        (2,'LB','8.8.4.4','',0,0,1,8443,0,0),
        (3,'Proxy saved','9.9.9.9','',1,0,0,0,0,0)");
    $pdo->exec('ALTER TABLE servers ADD COLUMN proxy_key_gen INTEGER NOT NULL DEFAULT 1');
    $profile = ProxyProfile::normalize([
        'name'=>'Horus saved proxy', 'server_ip'=>'9.9.9.9', 'enabled'=>true,
        'parent_ids'=>[1,2], 'default_parent_id'=>1,
        'http_ports'=>[80,8080], 'https_ports'=>[443,8443], 'connection_limit'=>25000,
        'hosts'=>[
            ['host'=>'alias.example.test', 'parent_id'=>0, 'certificate'=>'auto'],
            ['host'=>'vod.example.test', 'parent_id'=>2, 'certificate'=>'vod'],
        ],
    ], [1,2]);
    $document = ['revision'=>str_repeat('b',64), 'saved_at'=>time(), 'profile'=>$profile];
    profileWrite($document);
    $db = (object)['dbh'=>$pdo];
    $rUserInfo = ['id'=>1, 'member_group_id'=>1];
    $rPermissions = ['is_admin'=>1, 'advanced'=>[]];
    ProxyInstallWizardSSH::$fail = false;
    ProxyInstallWizardSSH::$key = str_repeat('a',40);
    ProxyInstallWizardSSH::$connections = [];
    ProxyInstallWizardSSH::$closed = 0;
    $store = new InstallationStore($root.'/'.$name);
    return [new InstallationWizard($store,$pdo), $store, $pdo, $document];
}
function input(array $changes=[]): array {
    return array_replace([
        'operation'=>'proxy_install_begin', 'profile_id'=>3, 'revision'=>str_repeat('b',64),
        'ssh_port'=>'22', 'tls_mode'=>'later', 'root_username'=>'root',
        'root_password'=>ROOT_PASSWORD, 'fresh'=>'yes',
    ], $changes);
}
function prepare(InstallationWizard $wizard, array $changes=[]): array {
    return $wizard->handle(input($changes))['installation'];
}
function confirm(InstallationWizard $wizard, array $job): array {
    return $wizard->handle(['operation'=>'install_confirm','job_id'=>$job['id'],'token'=>$job['token']])['installation'];
}
function cancel(InstallationWizard $wizard, array $job): array {
    return $wizard->handle(['operation'=>'install_cancel','job_id'=>$job['id'],'token'=>$job['token']])['installation'];
}
function profileSnapshot(PDO $pdo): array {
    $files=[];
    foreach (glob(CONFIG_PATH.'horus_proxy/*') ?: [] as $file) {
        if (is_file($file)) $files[basename($file)] = file_get_contents($file);
    }
    ksort($files);
    return ['rows'=>$pdo->query('SELECT * FROM servers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'files'=>$files];
}
function cleanupFixture(string $path): void {
    $resolved = realpath($path);
    check($resolved !== false && str_starts_with(basename($resolved),'horus-proxy-root-wizard-')
        && dirname($resolved) === realpath(sys_get_temp_dir()), 'Unexpected fixture cleanup path');
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($resolved);
}

try {
    [$wizard,$store,$pdo,$document] = scenario('saved-plan');
    $before = profileSnapshot($pdo);
    // Request fields cannot replace the saved IP, listeners or routing policy.
    $job = prepare($wizard, ['ip'=>'127.0.0.1','host'=>'localhost','http_ports'=>[9999],'hosts'=>[]]);
    check($job['state']==='review' && $job['ssh_user']==='root', 'Preparation did not return root-only review');
    check($job['plan']['profile_id']===3 && $job['plan']['profile_revision']===$document['revision'], 'Saved profile identity not pinned');
    check($job['plan']['profile_generation']===1, 'Saved positive proxy-key generation not pinned');
    foreach (['name','server_ip','parent_ids','http_ports','https_ports','hosts'] as $field) {
        $planField = $field==='server_ip' ? 'ip' : $field;
        check($job['plan'][$planField]===$document['profile'][$field], 'Saved profile field changed: '.$field);
    }
    check($job['http_ports']===[80,8080] && $job['https_ports']===[443,8443], 'Multiport summary lost');
    check($job['plan']['capacity']===$document['profile']['connection_limit'], 'Saved capacity lost');
    check(ProxyInstallWizardSSH::$connections===[['9.9.9.9',22]] && ProxyInstallWizardSSH::$closed===1, 'Wrong SSH target or unclosed pin capture');
    check(profileSnapshot($pdo)===$before, 'Prepare changed proxy profile or server rows');
    check(!str_contains(json_encode($job,JSON_THROW_ON_ERROR),ROOT_PASSWORD), 'Password leaked in public review');
    $private = $store->read($job['id']);
    check(!str_contains(json_encode($private,JSON_THROW_ON_ERROR),ROOT_PASSWORD), 'Password stored in plaintext');
    check($store->open($private['secret'])===ROOT_PASSWORD, 'Encrypted worker credential missing');
    check((fileperms($store->directory.'/'.$job['id'].'.json')&0777)===0600, 'Private job file permissions');
    check((fileperms($store->directory.'/.secret-key')&0777)===0600, 'Private secret key permissions');
    $private['expires']=time()+1;$store->write($private);
    $correctedPassword=ROOT_PASSWORD.'_CORRECTED';
    $again = prepare($wizard,['root_password'=>$correctedPassword]);
    $refreshed=$store->read($job['id']);
    check($again['id']===$job['id'] && $again['token']!==$job['token'] && count($store->all())===1, 'Repeated prepare did not refresh the same proposal');
    check($refreshed['secret']!==$private['secret'] && $store->open($refreshed['secret'])===$correctedPassword, 'Corrected password was not resealed');
    check($refreshed['expires']>=time()+298, 'Repeated prepare did not refresh review expiry');
    check(!str_contains(json_encode($again,JSON_THROW_ON_ERROR),$correctedPassword)
        && !str_contains(json_encode($refreshed,JSON_THROW_ON_ERROR),$correctedPassword), 'Corrected password leaked');
    check(count(ProxyInstallWizardSSH::$connections)===1, 'Idempotent prepare repeated SSH');
    refused(fn()=>confirm($wizard,$job),'STALE_PROPOSAL');
    $queued = confirm($wizard,$again);
    check($queued['state']==='queued' && $queued['phase']==='queued' && $queued['token']!==$again['token'], 'Confirmed proposal not queued once');
    check($store->open($store->read($job['id'])['secret'])===$correctedPassword, 'Queued worker would receive the old password');
    check(profileSnapshot($pdo)===$before, 'Confirmation installed or changed server/profile directly');
    refused(fn()=>confirm($wizard,$job),'STALE_PROPOSAL');
    refused(fn()=>prepare($wizard),'INSTALL_TARGET_BUSY');
    check(cancel($wizard,$queued)['state']==='cancelled' && !isset($store->read($job['id'])['secret']), 'Queued cancellation retained credentials');

    [$wizard,$store] = scenario('permissions');
    $rPermissions['is_admin']=0;
    refused(fn()=>prepare($wizard),'FORBIDDEN');
    $rPermissions=['is_admin'=>1,'advanced'=>['add_server']];$rUserInfo['member_group_id']=2;
    refused(fn()=>prepare($wizard),'FORBIDDEN');
    $rPermissions=['is_admin'=>1,'advanced'=>[]];$rUserInfo['member_group_id']=1;
    $job=prepare($wizard);$rUserInfo['id']=2;
    refused(fn()=>$wizard->handle(['operation'=>'install_status','job_id'=>$job['id']]),'FORBIDDEN');
    refused(fn()=>confirm($wizard,$job),'FORBIDDEN');
    refused(fn()=>prepare($wizard),'INSTALL_TARGET_BUSY');
    $rUserInfo['id']=1;cancel($wizard,$job);

    [$wizard,$store] = scenario('profile-bound-actions');
    $job=prepare($wizard);
    $status=$wizard->handle(['operation'=>'install_status','profile_id'=>3,'job_id'=>$job['id']])['installation'];
    check($status['id']===$job['id'], 'Matching profile could not read its proposal');
    refused(fn()=>$wizard->handle(['operation'=>'install_status','profile_id'=>4,'job_id'=>$job['id']]),'INSTALL_PROFILE_MISMATCH');
    refused(fn()=>$wizard->handle(['operation'=>'install_confirm','profile_id'=>4,'job_id'=>$job['id'],'token'=>'wrong-token']),'INSTALL_PROFILE_MISMATCH');
    refused(fn()=>$wizard->handle(['operation'=>'install_cancel','profile_id'=>4,'job_id'=>$job['id'],'token'=>$job['token']]),'INSTALL_PROFILE_MISMATCH');
    check($store->read($job['id'])['state']==='review' && isset($store->read($job['id'])['secret']), 'Wrong profile changed the proposal or credentials');
    $queued=$wizard->handle(['operation'=>'install_confirm','profile_id'=>3,'job_id'=>$job['id'],'token'=>$job['token']])['installation'];
    check($queued['state']==='queued', 'Matching-profile confirmation was rejected');
    cancel($wizard,$queued);
    [$wizard,$store] = scenario('generic-ai-actions');
    $generic=$wizard->handle(['operation'=>'install_begin'])['installation'];
    check($wizard->handle(['operation'=>'install_status','job_id'=>$generic['id']])['installation']['state']==='draft', 'Generic AI wizard status changed');
    refused(fn()=>$wizard->handle(['operation'=>'install_status','profile_id'=>3,'job_id'=>$generic['id']]),'INSTALL_PROFILE_MISMATCH');
    refused(fn()=>$wizard->handle(['operation'=>'install_confirm','profile_id'=>3,'job_id'=>$generic['id'],'token'=>'wrong-token']),'INSTALL_PROFILE_MISMATCH');
    check(cancel($wizard,$generic)['state']==='cancelled', 'Generic AI wizard cancellation changed');

    foreach ([['profile_id',0,'INVALID_ARGUMENTS'],['profile_id',999,'INSTALL_PROFILE_REQUIRED'],
              ['profile_id',1,'INSTALL_PROFILE_REQUIRED'],['revision','bad','INSTALL_PROFILE_CHANGED'],
              ['revision',str_repeat('c',64),'INSTALL_PROFILE_CHANGED'],['root_username','admin','INVALID_ARGUMENTS'],
              ['fresh','no','INVALID_ARGUMENTS'],['ssh_port','0','INVALID_ARGUMENTS'],
              ['ssh_port','65536','INVALID_ARGUMENTS'],['tls_mode','unsupported','INVALID_ARGUMENTS'],
              ['expected_hostkey','not-a-key','INVALID_ARGUMENTS']] as $index=>[$field,$value,$code]) {
        [$wizard,$store] = scenario('invalid-'.$index);
        refused(fn()=>prepare($wizard,[$field=>$value]),$code);
        check($store->all()===[] && ProxyInstallWizardSSH::$connections===[], 'Invalid request staged credentials or contacted a host');
    }
    foreach ([null,0,[], '', str_repeat('x',513), "invalid\0password"] as $index=>$password) {
        [$wizard,$store]=scenario('password-'.$index);
        refused(fn()=>prepare($wizard,['root_password'=>$password]),'INVALID_ARGUMENTS');
        check($store->all()===[] && ProxyInstallWizardSSH::$connections===[], 'Invalid password was accepted or sent');
    }
    foreach (['127.0.0.1','10.0.0.1','192.168.1.1','172.16.1.1','169.254.1.1','0.0.0.0','255.255.255.255','::1'] as $index=>$ip) {
        [$wizard,$store,$pdo,$document]=scenario('address-'.$index);
        $pdo->prepare('UPDATE servers SET server_ip=? WHERE id=3')->execute([$ip]);
        $document['profile']['server_ip']=$ip;profileWrite($document);
        refused(fn()=>prepare($wizard),'INVALID_ARGUMENTS');
        check($store->all()===[] && ProxyInstallWizardSSH::$connections===[], 'Restricted address reached SSH');
    }

    [$wizard,$store,$pdo] = scenario('existing-ip');
    $pdo->exec("INSERT INTO servers VALUES(4,'Existing','9.9.9.9','',0,0,1,443,0,0,1)");
    refused(fn()=>prepare($wizard),'INSTALL_EXISTING_SERVER');
    check(ProxyInstallWizardSSH::$connections===[], 'Existing server was probed for fresh install');
    [$wizard,$store,$pdo] = scenario('connected-proxy');
    $pdo->exec('UPDATE servers SET proxy_signed=1,last_check_ago='.time().' WHERE id=3');
    refused(fn()=>prepare($wizard),'INSTALL_ALREADY_CONNECTED');

    [$wizard,$store,$pdo,$document] = scenario('public-tls-disabled');
    $document['profile']['enabled']=false;profileWrite($document);
    refused(fn()=>prepare($wizard,['tls_mode'=>'public_ip']),'INSTALL_ENABLE_FOR_PUBLIC_TLS');
    check($store->all()===[] && ProxyInstallWizardSSH::$connections===[], 'Disabled public TLS profile reached SSH');
    [$wizard,$store,$pdo,$document] = scenario('public-tls-port80');
    $document['profile']['http_ports']=[8080];profileWrite($document);
    refused(fn()=>prepare($wizard,['tls_mode'=>'public_ip']),'INSTALL_PUBLIC_TLS_PORT80');
    check($store->all()===[] && ProxyInstallWizardSSH::$connections===[], 'Public TLS without port 80 reached SSH');
    [$wizard,$store,$pdo] = scenario('public-tls-review');
    $before=profileSnapshot($pdo);$job=prepare($wizard,['tls_mode'=>'public_ip','ssh_port'=>'2222']);
    check($job['plan']['tls_mode']==='public_ip' && $job['plan']['ssh_port']===2222, 'Public TLS or custom SSH port not reviewed');
    check(ProxyInstallWizardSSH::$connections===[['9.9.9.9',2222]] && profileSnapshot($pdo)===$before, 'Public TLS review mutated profile or used another SSH target');
    cancel($wizard,$job);

    [$wizard,$store] = scenario('ssh-failure');
    ProxyInstallWizardSSH::$fail=true;
    refused(fn()=>prepare($wizard),'INSTALL_SSH_UNAVAILABLE');
    check($store->all()===[] && ProxyInstallWizardSSH::$closed===1, 'Failed SSH left a proposal or connection');
    ProxyInstallWizardSSH::$fail=false;
    refused(fn()=>prepare($wizard,['expected_hostkey'=>str_repeat('f',40)]),'INSTALL_SSH_FINGERPRINT');
    check($store->all()===[], 'Mismatched host key retained credentials');
    ProxyInstallWizardSSH::$key='';
    refused(fn()=>prepare($wizard),'INSTALL_SSH_UNAVAILABLE');
    ProxyInstallWizardSSH::$key=str_repeat('a',40);
    $job=prepare($wizard,['expected_hostkey'=>str_repeat('a',40)]);
    check($job['plan']['fingerprint']===str_repeat('a',40), 'Accepted pin not captured');
    cancel($wizard,$job);

    [$wizard,$store,$pdo,$document] = scenario('stale-profile');
    $job=prepare($wizard);$document['revision']=str_repeat('c',64);profileWrite($document);
    $before=profileSnapshot($pdo);
    refused(fn()=>confirm($wizard,$job),'INSTALL_PROFILE_CHANGED');
    check($store->read($job['id'])['state']==='review' && profileSnapshot($pdo)===$before, 'Stale confirmation mutated the proposal or profile');
    cancel($wizard,$job);
    [$wizard,$store,$pdo] = scenario('disabled-parent');
    $job=prepare($wizard);$pdo->exec('UPDATE servers SET enabled=0 WHERE id=2');
    refused(fn()=>confirm($wizard,$job),'INSTALL_PROFILE_CHANGED');
    cancel($wizard,$job);

    [$wizard,$store,$pdo,$document] = scenario('rotated-key-generation');
    $job=prepare($wizard);$pdo->exec('UPDATE servers SET proxy_key_gen=2 WHERE id=3');
    check(json_decode((string)file_get_contents(CONFIG_PATH.'horus_proxy/3.json'),true)['revision']===$document['revision'], 'Generation fixture unexpectedly changed document revision');
    refused(fn()=>confirm($wizard,$job),'INSTALL_PROFILE_CHANGED');
    check($store->read($job['id'])['state']==='review', 'Rotated proxy key was queued with old generation');
    cancel($wizard,$job);
    foreach ([0,-1] as $generation) {
        [$wizard,$store,$pdo] = scenario('invalid-generation-'.abs($generation));
        $pdo->prepare('UPDATE servers SET proxy_key_gen=? WHERE id=3')->execute([$generation]);
        refused(fn()=>prepare($wizard),'INSTALL_PROFILE_CHANGED');
        check($store->all()===[] && ProxyInstallWizardSSH::$connections===[], 'Invalid generation reached SSH or credential staging');
    }

    foreach (['draft','queued','running','unknown'] as $state) {
        [$wizard,$store] = scenario('busy-'.$state);
        $job=prepare($wizard);$private=$store->read($job['id']);$private['state']=$state;$store->write($private);
        refused(fn()=>prepare($wizard),'INSTALL_TARGET_BUSY');
        check(count($store->all())===1 && count(ProxyInstallWizardSSH::$connections)===1, 'Busy target was retried');
    }
    [$wizard,$store] = scenario('review-busy');
    $job=prepare($wizard);
    refused(fn()=>prepare($wizard,['ssh_port'=>'2222']),'INSTALL_TARGET_BUSY');
    refused(fn()=>prepare($wizard,['expected_hostkey'=>str_repeat('f',40)]),'INSTALL_TARGET_BUSY');
    check(cancel($wizard,$job)['state']==='cancelled' && !isset($store->read($job['id'])['secret']), 'Review cancellation retained password');
    [$wizard,$store] = scenario('expired');
    $job=prepare($wizard);$private=$store->read($job['id']);$private['expires']=time()-1;$store->write($private);
    $status=$wizard->handle(['operation'=>'install_status','job_id'=>$job['id']])['installation'];
    check($status['state']==='expired' && !isset($store->read($job['id'])['secret']), 'Expired proposal retained password');
    refused(fn()=>confirm($wizard,$job),'STALE_PROPOSAL');

    echo "PASS: root-only saved-profile proxy preparation, immutable routes, permissions, encrypted credentials, SSH pins, idempotency, busy/stale targets, queue, cancellation and expiry\n";
} finally {
    cleanupFixture($root);
}
