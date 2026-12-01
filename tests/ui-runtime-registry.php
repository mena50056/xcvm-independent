<?php
declare(strict_types=1);
require __DIR__.'/../hosted-ui/server/RegistryStore.php';
$root=sys_get_temp_dir().'/horus-full-registry-'.bin2hex(random_bytes(6));HorusConnectProtocol::directory($root);
try{
    $registry=new HorusUiRegistry($root.'/registry');$registry->create('SER1','https://192.0.2.10',30);$registry->create('SER2','https://192.0.2.10',60);
    $grant=['protocol'=>'horus-ui-core-v1','key_id'=>bin2hex(random_bytes(12)),'secret'=>bin2hex(random_bytes(32)),'origin'=>'https://192.0.2.10','base_path'=>'/SER1','main_code_id'=>4];
    $registry->pairRuntime('SER1','https://198.51.100.1',$grant);$dir=$registry->export('SER1',$root.'/panels');$other=$registry->export('SER2',$root.'/panels');
    $runtime=HorusConnectProtocol::load($dir.'/runtime.json');
    if($runtime['main_code_id']!==4||$runtime['secret']!==$grant['secret']||$runtime['base_path']!=='/SER1'||is_file($other.'/runtime.json'))throw new RuntimeException('Runtime pairing crossed tenants');
    $db=new PDO('sqlite:'.$root.'/registry/registry.sqlite');if(str_contains(file_get_contents($root.'/registry/registry.sqlite'),$grant['secret']))throw new RuntimeException('Runtime secret stored in plaintext');
    try{$registry->pairRuntime('SER2','https://198.51.100.2',$grant);throw new LogicException('Wrong binding accepted');}catch(RuntimeException){}
    $registry->subscription('SER1',10,false);$registry->export('SER1',$root.'/panels');if(HorusConnectProtocol::load($dir.'/accounts.json')['admin']['enabled'])throw new RuntimeException('Subscription did not gate native panel');
    $backup=$root.'/backup/registry.sqlite';$registry->backup($backup);HorusUiRegistry::restore($backup,$backup.'.master.key',$root.'/restored');$restored=new HorusUiRegistry($root.'/restored');$restored->export('SER1',$root.'/restored-panels');
    if(HorusConnectProtocol::load($root.'/restored-panels/SER1/runtime.json')['secret']!==$grant['secret'])throw new RuntimeException('Runtime link lost on recovery');
}finally{unset($registry,$restored,$db);$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $path)$path->isDir()?rmdir($path->getPathname()):unlink($path->getPathname());rmdir($root);}
echo "PASS Encrypted full-runtime registry pairing, tenant isolation, subscription gating and recovery\n";
