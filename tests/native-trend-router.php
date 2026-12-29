<?php
declare(strict_types=1);
$app=(string)getenv('HORUS_NATIVE_TREND_APP');$work=(string)getenv('HORUS_NATIVE_TREND_WORK');
if(!preg_match('~^/tmp/horus-native-trend-[a-f0-9]{12}$~D',$work)||$app!==$work.'/xcvm-independent-lab'||!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)){http_response_code(403);exit;}
$path=(string)parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
if(str_starts_with($path,'/reseller_qa/')){
 require $app.'/runtime/bootstrap.php';define('MAIN_HOME',$app.'/panel/src/');require MAIN_HOME.'vendor/autoload.php';XcVm\Core\Config\ConstantsInitializer::init(MAIN_HOME);$_SERVER['SERVER_ADDR']='127.0.0.1';
 if(preg_match('~^/reseller_qa/assets/(.+)$~',$path,$match)){require $app.'/runtime/StaticAssets.php';HorusStaticAssets::serve(MAIN_HOME.'Public/assets/admin',$match[1]);return;}
 $_SERVER['XC_SCOPE']='reseller';$_SERVER['XC_CODE']='reseller_qa';require MAIN_HOME.'Public/index.php';return;
}
require $app.'/runtime/router.php';
