<?php
declare(strict_types=1);
require_once __DIR__.'/ConnectProtocol.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
try {
    $state=(string)getenv('XCVM_LAB_STATE');
    $config=$state.'/connect/grants.json';
    if (!$state || !is_file($config)) throw new HorusConnectError(404,'NOT_ENABLED');
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {header('Allow: POST');throw new HorusConnectError(405,'POST_REQUIRED');}
    if (strtolower(explode(';',$_SERVER['CONTENT_TYPE']??'')[0])!=='application/json') throw new HorusConnectError(415,'JSON_REQUIRED');
    $body=(string)file_get_contents('php://input',false,null,0,HorusConnectProtocol::MAX_BODY+1);
    if (strlen($body)>HorusConnectProtocol::MAX_BODY) throw new HorusConnectError(413,'REQUEST_TOO_LARGE');
    $grant=HorusConnectProtocol::authenticate($_SERVER,$body,HorusConnectProtocol::load($config),$state.'/connect');
    $request=HorusConnectProtocol::request($body);
    HorusConnectProtocol::authorize($grant,$request['operation']);
    require_once __DIR__.'/bootstrap.php';
    require_once dirname(__DIR__).'/panel/src/bootstrap.php';
    XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
    XC_Bootstrap::defineStatusConstants();
    require_once __DIR__.'/HostedStreams.php';
    $api=new HorusHostedStreams($grant);
    // Check actor permissions even when returning an earlier idempotent result.
    $api->authorize($request['operation'],$request['params']);
    $result=HorusConnectProtocol::execute($state.'/connect',$grant['key_id'],$request,fn()=>$api->dispatch($request['operation'],$request['params']));
    echo HorusConnectProtocol::json(['ok'=>true,'data'=>$result,'request_id'=>$request['request_id']]);
} catch (HorusConnectError $e) {
    http_response_code($e->status);echo HorusConnectProtocol::json(['ok'=>false,'error'=>$e->getMessage()]);
} catch (Throwable $e) {
    error_log('Horus connect failed: '.get_class($e));http_response_code(500);echo '{"ok":false,"error":"CONNECT_FAILED"}';
}
