<?php
declare(strict_types=1);
require __DIR__.'/Auth.php';require __DIR__.'/Queue.php';
use Horus\Manager\Common;
$state=(string)getenv('HORUS_MANAGER_STATE');$base=(string)getenv('HORUS_MANAGER_BASE');
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
try{
    if(!preg_match('~^/[a-z][a-z0-9-]{2,23}$~D',$base)||!$state)throw new RuntimeException('MANAGER_NOT_CONFIGURED');
    $outer=(string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);if(!str_starts_with($outer,$base.'/')){http_response_code(404);exit;}$path=substr($outer,strlen($base));
    if(preg_match('~^/assets/(app\.(?:js|css)|operations\.js|i18n/(?:en|ar|fr|es)\.json)$~D',$path,$m)){$file=__DIR__.'/public/'.$m[1];header('Content-Type: '.(['js'=>'text/javascript','css'=>'text/css','json'=>'application/json'][pathinfo($file,PATHINFO_EXTENSION)]));readfile($file);exit;}
    if(preg_match('~^/assets/(horus\.svg|cairo-panel-(?:400|700)\.woff2)$~D',$path,$m)){$file=dirname(__DIR__).'/public/assets/'.$m[1];header('Content-Type: '.(str_ends_with($file,'.svg')?'image/svg+xml':'font/woff2'));readfile($file);exit;}
    if(preg_match('~^/assets/usage-guide\.(js|css)$~D',$path,$m)){header('Content-Type: '.($m[1]==='js'?'text/javascript':'text/css'));readfile(dirname(__DIR__).'/public/assets/usage-guide.'.$m[1]);exit;}
    if($path==='/assets/qrcode.js'){header('Content-Type: text/javascript');readfile(dirname(__DIR__,2).'/panel/src/Public/assets/admin/vendor/libs/qrcode-generator/qrcode.js');exit;}
    if($path==='/'){header('Content-Type: text/html; charset=utf-8');echo str_replace('@@BASE@@',htmlspecialchars($base,ENT_QUOTES),file_get_contents(__DIR__.'/public/index.html'));exit;}
    if(!str_starts_with($path,'/api/')){http_response_code(404);exit;}
    header('Content-Type: application/json');$config=Common::read($state.'/control.json',8192);$auth=new \Horus\Manager\Auth($state,$base);$auth->start();$method=$_SERVER['REQUEST_METHOD']??'GET';$queue=new \Horus\Manager\Queue($state);
    if($method==='GET'&&$path==='/api/session'){$result=$auth->status();}
    elseif($method==='GET'&&$path==='/api/guide'){$auth->account();require_once dirname(__DIR__).'/server/UsageGuide.php';$result=HorusHostedUsageGuide::read('manager');}
    elseif($method==='GET'&&$path==='/api/security'){$result=$auth->overview();}
    elseif($method==='GET'&&$path==='/api/overview'){$auth->account();$result=$queue->snapshot();$result['server_time']=time();}
    elseif($method==='GET'&&$path==='/api/operations'){$auth->account();$result=$queue->operations();$result['server_time']=time();}
    elseif($method==='GET'&&$path==='/api/operations/clients'){$auth->account();$result=$queue->clients(is_string($_GET['ids']??null)?$_GET['ids']:'');}
    elseif($method==='GET'&&$path==='/api/job'){$auth->account();$result=$queue->result((string)($_GET['id']??''));}
    elseif($method==='GET'&&$path==='/api/panel'){$auth->account();$id=$_GET['id']??'';if(!is_string($id)||!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$id))throw new HorusConnectError(400,'INVALID_PANEL_ID');$file=$state.'/panel-'.$id.'.json';if(!is_file($file))throw new HorusConnectError(404,'PANEL_NOT_FOUND');$result=Common::read($file,16384);}
    elseif($method==='POST'){
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config['origin']||!hash_equals($_SESSION['csrf'],(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'')))throw new HorusConnectError(403,'INVALID_CSRF');
        if(strtolower(explode(';',$_SERVER['CONTENT_TYPE']??'')[0])!=='application/json')throw new HorusConnectError(415,'JSON_REQUIRED');$raw=file_get_contents('php://input',false,null,0,32769);if(strlen($raw)>32768)throw new HorusConnectError(413,'REQUEST_TOO_LARGE');$data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);if(!is_array($data))throw new HorusConnectError(400,'INVALID_REQUEST');
        if($path==='/api/login'){$result=$auth->login($data);}
        elseif($path==='/api/challenge'){$result=$auth->challenge($data);}
        elseif($path==='/api/logout'){$auth->logout();$result=['authenticated'=>false];}
        elseif($path==='/api/password'){$auth->changePassword((string)($data['new_password']??''),$data);$result=['csrf'=>$_SESSION['csrf']];}
        elseif($path==='/api/security/enroll'){$result=$auth->enroll($data);}
        elseif($path==='/api/security/cancel'){$auth->cancelEnrollment();$result=[];}
        elseif(in_array($path,['/api/security/enable','/api/security/disable','/api/security/recovery'],true)){$result=$auth->updateSecurity(basename($path),$data);}
        elseif($path==='/api/security/revoke'){$result=$auth->revoke($data);}
        elseif($path==='/api/request'){$a=$auth->account();$op=(string)($data['operation']??'');if($op!=='ack')$auth->confirm($data['account_password']??null);if(!is_array($data['data']??null))throw new HorusConnectError(400,'INVALID_REQUEST');$id=$queue->send((string)($data['request_id']??''),$op,$data['data'],$a);$result=['id'=>$id];}
        else throw new HorusConnectError(404,'NOT_FOUND');
    }else throw new HorusConnectError(405,'METHOD_NOT_ALLOWED');
    echo HorusConnectProtocol::json(['ok'=>true,'data'=>$result]);
}catch(HorusConnectError $e){http_response_code($e->status);header('Content-Type: application/json');echo HorusConnectProtocol::json(['ok'=>false,'error'=>$e->getMessage()]);}
catch(JsonException){http_response_code(400);header('Content-Type: application/json');echo '{"ok":false,"error":"INVALID_JSON"}';}
catch(Throwable $e){error_log('Horus manager request: '.get_class($e));http_response_code(503);header('Content-Type: application/json');echo '{"ok":false,"error":"MANAGER_UNAVAILABLE"}';}
