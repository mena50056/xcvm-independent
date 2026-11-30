<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Core/Util/PublicAddress.php';
require dirname(__DIR__).'/panel/src/Domain/Server/ProxyRoute.php';
require dirname(__DIR__).'/panel/src/Domain/Stream/AdminPreview.php';
use XcVm\Domain\Stream\AdminPreview;
define('OPENSSL_EXTRA','preview-route-fixture');
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
$origin=['enabled'=>1,'server_online'=>true,'server_type'=>0,'enable_proxy'=>1,'is_main'=>0,'server_ip'=>'192.0.2.8','domain_name'=>'','https_broadcast_port'=>443,'http_broadcast_port'=>80];
$edge=['enabled'=>1,'server_online'=>true,'server_type'=>1,'server_ip'=>'192.0.2.2','domain_name'=>'edge.example,alias.example','https_broadcast_port'=>8443,'http_broadcast_port'=>8080,'parent_id'=>[8,1],'proxy_key_gen'=>1];
$servers=[8=>$origin,2=>$edge,1=>array_replace($origin,['is_main'=>1])];$row=['server_id'=>8,'pid'=>55,'monitor_pid'=>9,'stream_status'=>0,'to_analyze'=>0,'on_demand'=>0];
$pick=AdminPreview::select([],[$row],$servers,'live','https');
check($pick['state']==='ready' && str_starts_with($pick['route']['base'],'https://edge.example:8443/') && str_ends_with($pick['route']['base'],'/'),'HTTPS preview uses the configured edge authority and port');
check(!str_contains($pick['route']['base'],$origin['server_ip']),'Origin address is absent from a required-proxy URL');
$route=AdminPreview::publicBase(1,$servers,'https');check(substr_count($route['base'],'/')===4,'MAIN preview also names its parent route');
foreach(['enabled','server_online'] as $field){$copy=$servers;$copy[2][$field]=0;check(AdminPreview::select([],[$row],$copy,'live','https')['state']==='proxy_unavailable','No origin fallback when edge '.$field.' is false');}
$copy=$servers;$copy[2]['https_broadcast_port']=0;check(AdminPreview::publicBase(8,$copy,'https')===null,'HTTPS never downgrades to HTTP');
$copy[3]=$edge;$copy[3]['https_broadcast_port']=443;check(str_contains(AdminPreview::publicBase(8,$copy,'https')['base'],':443/'),'Another online HTTPS proxy remains usable');
$copy=$servers;$copy[8]['enable_proxy']=0;$copy[8]['server_ip']='2001:db8::8';check(AdminPreview::publicBase(8,$copy,'https')['base']==='https://[2001:db8::8]:443/','Direct preview remains available when the admin disables proxy routing');
$copy=$row;$copy['stream_status']=2;check(AdminPreview::select([],[$copy],$servers,'live','https')['state']==='preparing','A launched but unconfirmed producer remains preparing');
$copy['stream_status']=1;check(AdminPreview::select([],[$copy],$servers,'live','https')['state']==='source_failed','A failed source has an explicit state');
$copy=$row;$copy['pid']=null;check(AdminPreview::select([],[$copy],$servers,'live','https')['state']==='stopped','Stopped streams are not started by status polling');
$copy['on_demand']=1;check(AdminPreview::select([],[$copy],$servers,'live','https')['on_demand']===true,'On-demand preview may initiate playback through its signed media request');
check(AdminPreview::select([],[],$servers,'live','https')['state']==='unassigned','Unassigned streams do not emit a media URL');
check(AdminPreview::select(['tv_archive_server_id'=>8,'tv_archive_duration'=>1],[],$servers,'timeshift','https')['state']==='ready','An available archive does not require a currently running live producer');
check(AdminPreview::select([],[],$servers,'timeshift','https')['state']==='archive_unavailable','Missing archive settings have an explicit state');
