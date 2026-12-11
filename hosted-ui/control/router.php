<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/runtime/ui-shared/Branding.php';
header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
$controlPath=substr($path,strlen('/control'))?:'/';
if(preg_match('~^/assets/i18n/(en|ar|fr|es)\.json$~D',$controlPath,$m)){header('Content-Type: application/json; charset=utf-8');readfile(__DIR__.'/i18n/'.$m[1].'.json');return;}
if(str_starts_with($controlPath,'/api/')){
    require_once dirname(__DIR__).'/server/Gateway.php';
    try{(new HorusHostedGateway())->run($controlPath);}
    catch(HorusConnectError $e){http_response_code($e->status);header('Content-Type: application/json');echo HorusConnectProtocol::json(['ok'=>false,'error'=>$e->getMessage()]);}
    catch(Throwable $e){error_log('Horus control: '.get_class($e));http_response_code(503);header('Content-Type: application/json');echo '{"ok":false,"error":"CONTROL_UNAVAILABLE"}';}
    return;
}
if(preg_match('~^/assets/usage-guide\.(js|css)$~D',$controlPath,$m)){header('Content-Type: '.($m[1]==='js'?'text/javascript':'text/css'));readfile(dirname(__DIR__).'/public/assets/usage-guide.'.$m[1]);return;}
if(preg_match('~^/assets/(control\.(?:css|js)|migration\.js|maintenance\.js|horus\.svg|(?:aziptv|panel)-mark\.svg|cairo-panel-(?:400|700)\.woff2)$~D',$controlPath,$m)){
    $file=in_array($m[1],['aziptv-mark.svg','panel-mark.svg'],true)?dirname(__DIR__,2).'/panel/src/Public/assets/admin/xcvm/'.$m[1]:(in_array($m[1],['control.css','control.js','migration.js','maintenance.js'],true)?__DIR__.'/'.$m[1]:dirname(__DIR__).'/public/assets/'.$m[1]);
    header('Content-Type: '.(['css'=>'text/css','js'=>'text/javascript','svg'=>'image/svg+xml','woff2'=>'font/woff2'][pathinfo($file,PATHINFO_EXTENSION)]));readfile($file);return;
}
if(!in_array($controlPath,['/',''],true)){http_response_code(404);echo 'Not found';return;}
header('Content-Type: text/html; charset=utf-8');
$brand=\Horus\Ui\Branding::publicData(true);
$escape=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$brandName=$brand['custom']?$brand['name']:'HORUS';
echo strtr(file_get_contents(__DIR__.'/index.html'),['@@BASE@@'=>$escape($base),'@@BRAND@@'=>$escape($brandName),'@@BRAND_TITLE@@'=>$escape($brand['custom']?$brand['name']:'Horus'),'@@BRAND_LOGO@@'=>$escape($brand['logo']),'@@BRAND_CUSTOM@@'=>$brand['custom']?'true':'false']);
