<?php
declare(strict_types=1);
require dirname(__DIR__).'/runtime/ActivationPublicListener.php';
$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
$dir=sys_get_temp_dir().'/activation-http-entry-'.bin2hex(random_bytes(6));mkdir($dir,0700);
$route=['id'=>str_repeat('a',24),'name'=>'Fixture HTTP','host'=>'8.8.8.8','port'=>8081,'path'=>'/activation-test','protocol'=>'http','backend'=>'native_rest','scope'=>'all','group_ids'=>[],'pool_ids'=>[],'context_id'=>null,'key_ref'=>null,'enabled'=>false,'tls_certificate'=>'auto'];
$registry=['schema'=>1,'nodes'=>[1=>['id'=>1,'target_role'=>'main','routes'=>[$route]]],'history'=>[]];
$file=$dir.'/registry.json';
function saveRegistry(string $file,array $registry):void{file_put_contents($file,json_encode($registry,JSON_THROW_ON_ERROR));chmod($file,0600);clearstatcache();}
$server=['REMOTE_ADDR'=>'127.0.0.1','SERVER_PORT'=>18080,'HTTP_HOST'=>'8.8.8.8:8081','REQUEST_URI'=>'/activation-test','HTTP_X_HORUS_PUBLIC_PORT'=>'8081','HTTP_X_HORUS_PUBLIC_SCHEME'=>'http','HTTP_X_HORUS_ACTIVATION_HTTP_ENTRY'=>'1'];
try{
 saveRegistry($file,$registry);$resolved=HorusActivationPublicListener::resolve($server);
 check($resolved['HORUS_ACTIVATION_HTTP_ENTRY']===true,'trusted nginx HTTP entry');
 check(HorusActivationPublicListener::httpEntryFailure($resolved,$dir)===null,'registered disabled route reaches activation gate, not legacy fallback');
 check(!class_exists('XC_VM',false),'HTTP gate never loads core or database');
 $unknown=$resolved;$unknown['REQUEST_URI']='/api/active';check(HorusActivationPublicListener::httpEntryFailure($unknown,$dir)['status']===403,'stale map cannot reach builtin API');
 $encoded=$resolved;$encoded['REQUEST_URI']='/act%69vation-test';check(HorusActivationPublicListener::httpEntryFailure($encoded,$dir)['status']===403,'normalized nginx URI cannot bypass raw path match');
 $spoof=$server;$spoof['REMOTE_ADDR']='8.8.4.4';$spoof=HorusActivationPublicListener::resolve($spoof);check($spoof['HORUS_ACTIVATION_HTTP_ENTRY']===false,'remote headers never assert trusted HTTP entry');
 $tls=$server;$tls['HTTP_X_HORUS_PUBLIC_SCHEME']='https';$tls=HorusActivationPublicListener::resolve($tls);check($tls['HORUS_ACTIVATION_HTTP_ENTRY']===false,'HTTPS unchanged by HTTP marker');
 $legacy=$registry;unset($legacy['nodes'][1]['routes'][0]['protocol']);saveRegistry($file,$legacy);check(HorusActivationPublicListener::httpEntryFailure($resolved,$dir)['status']===403,'old routes remain HTTPS');
 foreach(['/vauth/token','/horus_xc/users','/get.php','/api/playlist','/api/reseller','/api/reseller/v1','/horus-activation/v1/relay'] as $path){$bad=$registry;$bad['nodes'][1]['routes'][0]['path']=$path;saveRegistry($file,$bad);$request=$resolved;$request['REQUEST_URI']=$path;check(HorusActivationPublicListener::httpEntryFailure($request,$dir)['status']===503,'malformed stored policy cannot publish protected path');}
 file_put_contents($file,'{');check(HorusActivationPublicListener::httpEntryFailure($resolved,$dir)['status']===503,'corrupt policy fails closed before core');
 check(!class_exists('XC_VM',false),'rejected requests never initialize database');
 echo 'PASS HTTP activation entry: '.$checks." checks\n";
}finally{if(is_file($file))unlink($file);rmdir($dir);}
