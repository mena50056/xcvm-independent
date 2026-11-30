<?php
declare(strict_types=1);
// nginx auth_request only. Native MAIN sessions authenticate the actual panel user.
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';
require_once __DIR__.'/PanelPath.php';
header('Cache-Control: no-store');
try {
    if(($_SERVER['HORUS_ORIGINAL_ACCESS']??'')!=='1')throw new HorusConnectError(404,'NOT_FOUND');
    $state=(string)getenv('HORUS_UI_STATE');$base=HorusPanelPath::configured();
    $config=HorusConnectProtocol::load($state.'/config.json');$relay=HorusConnectProtocol::load($state.'/original.json');
    if($base!==($config['base_path']??null)||$base!==($relay['base_path']??null))throw new HorusConnectError(403,'PANEL_ROUTE_MISMATCH');
    if(!empty($_SERVER['HTTP_ORIGIN'])&&$_SERVER['HTTP_ORIGIN']!==($config['origin']??''))throw new HorusConnectError(403,'ORIGIN_DENIED');
    $accounts=HorusConnectProtocol::load($state.'/accounts.json');$account=$accounts[$relay['subscription_account']??'admin']??null;
    if(!$account||empty($account['enabled'])||(int)($account['starts']??0)>time()||(int)($account['expires']??0)<=time()
        ||empty($account['main_url'])||$account['main_url']!==($relay['main_url']??null))throw new HorusConnectError(403,'PANEL_SUBSCRIPTION_OR_PAIRING_REQUIRED');
    http_response_code(204);
}catch(HorusConnectError $e){http_response_code($e->status);}catch(Throwable $e){error_log('Original UI access: '.get_class($e));http_response_code(503);}
