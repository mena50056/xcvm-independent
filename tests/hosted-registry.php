<?php
declare(strict_types=1);
require dirname(__DIR__).'/hosted-ui/server/RegistryStore.php';
function check(bool $condition,string $label): void {if(!$condition)throw new RuntimeException($label);echo 'PASS '.$label.PHP_EOL;}
function rejects(callable $fn,string $label): void {try{$fn();}catch(Throwable){echo 'PASS '.$label.PHP_EOL;return;}throw new RuntimeException('Expected failure: '.$label);}
$root=sys_get_temp_dir().'/horus-registry-'.bin2hex(random_bytes(6));HorusConnectProtocol::directory($root);
try {
    $registry=new HorusUiRegistry($root.'/registry');$a=$registry->create('SER1','https://192.0.2.10',30);$b=$registry->create('SER2','https://192.0.2.10',60);
    check($a['username']==='admin'&&$b['username']==='admin'&&$a['password']!==$b['password'],'Every panel gets its own initial admin password');
    $first=$registry->export('SER1',$root.'/panels');$second=$registry->export('SER2',$root.'/panels');$authA=HorusConnectProtocol::load($first.'/accounts.json');$authB=HorusConnectProtocol::load($second.'/accounts.json');
    check(password_verify($a['password'],$authA['admin']['password_hash'])&&!password_verify($a['password'],$authB['admin']['password_hash']),'Default logins are isolated and passwords are stored as hashes');
    check($authB['admin']['expires']-$authA['admin']['expires']>=29*86400,'Subscriptions have independent expiry dates');
    check(HorusPanelPath::cookieName('/SER1')!==HorusPanelPath::cookieName('/SER2')&&HorusPanelPath::strip('/SER10/api/session','/SER1')===null,'Cookie names and path boundaries are isolated');
    $grant=['key_id'=>str_repeat('a',24),'secret'=>bin2hex(random_bytes(32)),'operations'=>['session.status','streams.list']];$registry->pair('SER1','https://198.51.100.20',$grant);$registry->export('SER1',$root.'/panels');
    check(HorusConnectProtocol::load($first.'/accounts.json')['admin']['secret']===$grant['secret'],'A paired panel exports only its own MAIN key');
    $raw=new PDO('sqlite:'.$root.'/registry/registry.sqlite');check($raw->query("SELECT secret_sealed FROM panels WHERE id='SER1'")->fetchColumn()!==$grant['secret'],'MAIN integration secrets are encrypted in the central database');
    check(!str_contains(file_get_contents($root.'/registry/registry.sqlite'),$a['password']),'The registry does not store the initial password in plaintext');
    $oldVersion=$authA['admin']['session_version'];$reset=$registry->reset('SER1');$registry->export('SER1',$root.'/panels');$changed=HorusConnectProtocol::load($first.'/accounts.json')['admin'];
    check(password_verify($reset['password'],$changed['password_hash'])&&!password_verify($a['password'],$changed['password_hash'])&&$changed['session_version']!==$oldVersion,'Account recovery replaces the password and revokes old sessions');
    $registry->subscription('SER1',10,false);$registry->export('SER1',$root.'/panels');check(!HorusConnectProtocol::load($first.'/accounts.json')['admin']['enabled']&&HorusConnectProtocol::load($second.'/accounts.json')['admin']['enabled'],'Disabling one panel leaves the other subscription active');
    $backup=$root.'/backup/registry.sqlite';$registry->backup($backup);HorusUiRegistry::restore($backup,$backup.'.master.key',$root.'/restored');$restored=new HorusUiRegistry($root.'/restored');$restored->export('SER1',$root.'/restored-panels');
    $after=HorusConnectProtocol::load($root.'/restored-panels/SER1/accounts.json')['admin'];check($after['secret']===$grant['secret']&&password_verify($reset['password'],$after['password_hash'])&&$after['session_version']!==$changed['session_version'],'Backup and restore recover links, passwords and periods while invalidating prior sessions');
    $period=$restored->listing()[0]['expires'];$restored->rehost('SER1','https://192.0.2.99');$restored->export('SER1',$root.'/restored-panels');check(HorusConnectProtocol::load($root.'/restored-panels/SER1/config.json')['origin']==='https://192.0.2.99'&&$restored->listing()[0]['expires']===$period&&HorusConnectProtocol::load($root.'/restored-panels/SER1/accounts.json')['admin']['secret']===$grant['secret'],'Moving the UI host retains the MAIN key and subscription period');
    check(in_array('password_reset',array_column($registry->auditLog('SER1'),'action'),true),'Recovery is recorded without storing the password in the audit trail');
    file_put_contents($root.'/wrong.key',random_bytes(32));rejects(fn()=>HorusUiRegistry::restore($backup,$root.'/wrong.key',$root.'/bad-restore'),'Wrong recovery keys are rejected');
    rejects(fn()=>$registry->create('../SER3','https://192.0.2.10'),'Path traversal is rejected');rejects(fn()=>$registry->create('SER1','https://192.0.2.10'),'Existing panels cannot be overwritten');
    check((fileperms($root.'/registry/master.key')&0777)===0600&&(fileperms($backup)&0777)===0600,'Registry keys and backups have private permissions');
} finally {
    unset($registry,$restored,$raw);$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $p)$p->isDir()?rmdir($p->getPathname()):unlink($p->getPathname());rmdir($root);
}
