<?php
declare(strict_types=1);
require dirname(__DIR__).'/hosted-ui/manager/Operations.php';require dirname(__DIR__).'/hosted-ui/server/RegistryStore.php';
use Horus\Manager\{Common,MonitorStore,Operations};
function check(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);echo 'PASS '.$m.PHP_EOL;}
$root=sys_get_temp_dir().'/horus-client-health-'.bin2hex(random_bytes(8));Common::directory($root);
try{
 foreach(['web','worker','lifecycle','panels/SER1','panels/SER2'] as $p)Common::directory($root.'/'.$p);
 $registry=new HorusUiRegistry($root.'/registry');$registry->create('SER1','https://192.0.2.10');$registry->create('SER2','https://192.0.2.10');
 $grant=['protocol'=>'horus-ui-core-v1','origin'=>'https://192.0.2.10','base_path'=>'/SER1','key_id'=>bin2hex(random_bytes(12)),'secret'=>bin2hex(random_bytes(32)),'main_code_id'=>1];$registry->pairRuntime('SER1','https://198.51.100.10',$grant);
 $store=new MonitorStore($root.'/worker');$now=time();$store->heartbeat($now);$p=$registry->monitorListing()[0];$store->record('SER1',$p['connection_version'],['main'=>['status'=>'online'],'gui'=>['status'=>'online'],'backup'=>['state'=>'success','timestamp'=>$now-60],'health'=>['php'=>'8.3.37','disk_free_percent'=>80]],$now);
 $ops=new Operations($store,['web_state'=>$root.'/web','lifecycle_state'=>$root.'/lifecycle','snapshots'=>$root.'/panels']);$ops->publish($registry->monitorListing(),$now);
 $file=$root.'/panels/SER1/client-health.json';$own=Common::read($file);$other=Common::read($root.'/panels/SER2/client-health.json');check($own['panel']==='SER1'&&$own['main_url']==='https://198.51.100.10'&&$own['main']['status']==='online','The customer sees only its own verified connection projection');
 check(!str_contains(file_get_contents($file),$grant['secret'])&&!str_contains(file_get_contents($file),$grant['key_id'])&&!isset($own['lifecycle'],$own['history'],$own['alerts'],$own['subscription']),'Customer health excludes grants, owner incidents and private setup history');check($other['panel']==='SER2'&&$other['main']['status']==='not_paired','Another panel receives a separate unpaired projection');check((fileperms($file)&0077)===0,'The customer health file is private');
 $registry->pairRuntime('SER1','https://198.51.100.20',$grant);$ops->publish($registry->monitorListing(),$now+1);$own=Common::read($file);check($own['main_url']==='https://198.51.100.20'&&$own['main']['status']==='unknown','Rebinding cannot reuse the previous MAIN health');
 $ops->publish($registry->monitorListing(),$now+1000);check(Common::read($file)['stale'],'Stale health remains explicitly unverified');
}finally{unset($ops,$store,$registry);foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $p)$p->isDir()?rmdir($p->getPathname()):unlink($p->getPathname());rmdir($root);}
