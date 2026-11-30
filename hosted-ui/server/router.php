<?php
declare(strict_types=1);
header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self' https:; media-src https: blob:; worker-src blob:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
$path=(string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
require_once __DIR__.'/PanelPath.php';
try {$base=HorusPanelPath::configured();}catch(Throwable){http_response_code(503);echo 'Invalid panel configuration';return;}
if($base!==''&&$path===$base){header('Location: '.$base.'/',true,308);return;}
$path=HorusPanelPath::strip($path,$base);
if($path===null){http_response_code(404);echo 'Not found';return;}
if(str_starts_with($path,'/api/')){
    require __DIR__.'/Gateway.php';
    try{(new HorusHostedGateway())->run($path);}catch(HorusConnectError $e){http_response_code($e->status);header('Content-Type: application/json');header('Cache-Control: no-store');echo HorusConnectProtocol::json(['ok'=>false,'error'=>$e->getMessage()]);}catch(Throwable $e){error_log('Hosted UI: '.get_class($e));http_response_code(500);header('Content-Type: application/json');echo '{"ok":false,"error":"GATEWAY_FAILED"}';}return;
}
if(in_array($path,['/','/streams'],true)){header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-cache');echo str_replace('@@HORUS_BASE@@',htmlspecialchars($base,ENT_QUOTES),file_get_contents(dirname(__DIR__).'/public/index.html'));return;}
if(preg_match('~^/assets/([A-Za-z0-9_.-]+)$~D',$path,$m)){
    $file=dirname(__DIR__).'/public/assets/'.$m[1];$ext=pathinfo($file,PATHINFO_EXTENSION);
    $types=['js'=>'application/javascript','css'=>'text/css','woff2'=>'font/woff2','svg'=>'image/svg+xml','txt'=>'text/plain'];
    if(is_file($file)&&isset($types[$ext])){
        $etag='"'.hash_file('sha256',$file).'"';header('Content-Type: '.$types[$ext]);header('ETag: '.$etag);
        header('Cache-Control: '.($ext==='woff2'?'public, max-age=86400':'public, max-age=0, must-revalidate'));
        if(($_SERVER['HTTP_IF_NONE_MATCH']??'')===$etag){http_response_code(304);return;}
        readfile($file);return;
    }
}
http_response_code(404);echo 'Not found';
