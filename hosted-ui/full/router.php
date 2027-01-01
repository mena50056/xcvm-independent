<?php
declare(strict_types=1);
use Horus\Ui\Frontend\Runtime;
use Horus\Ui\Frontend\Filesystem;
require dirname(__DIR__).'/server/PanelPath.php';
require dirname(__DIR__,2).'/runtime/ConnectProtocol.php';
require_once dirname(__DIR__,2).'/runtime/ui-shared/Branding.php';
header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');header('X-Frame-Options: SAMEORIGIN');
$base=HorusPanelPath::configured();$outer=(string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);$path=HorusPanelPath::strip($outer,$base);
if($path===null){http_response_code(404);exit('Not found');}
$root=dirname(__DIR__,2);$state=(string)getenv('HORUS_UI_STATE');
if(str_starts_with($path,'/control')){require dirname(__DIR__).'/control/router.php';return;}
if(!is_file($state.'/runtime.json')){header('Location: '.$base.'/control');http_response_code(303);return;}
try {
    $config=HorusConnectProtocol::load($state.'/config.json');$link=HorusConnectProtocol::load($state.'/runtime.json');$accounts=HorusConnectProtocol::load($state.'/accounts.json');$account=$accounts[$link['subscription_account']??'admin']??null;
    if(in_array($_SERVER['REMOTE_ADDR']??'',$config['trusted_proxies']??[],true)&&($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'){$_SERVER['HTTPS']='on';if(filter_var($_SERVER['HTTP_X_REAL_IP']??'',FILTER_VALIDATE_IP))$_SERVER['REMOTE_ADDR']=$_SERVER['HTTP_X_REAL_IP'];}
    if($base!==($config['base_path']??null)||$base!==($link['base_path']??null)||($config['origin']??null)!==($link['origin']??null)||!$account||empty($account['enabled'])||($account['starts']??0)>time()||($account['expires']??0)<=time()||($account['main_url']??null)!==($link['main_url']??null))throw new RuntimeException('Panel subscription or pairing is unavailable');
    if(preg_match('~^/(?:[A-Za-z0-9_-]{4,128}/)?assets/(.+)$~D',$path,$asset)){require $root.'/runtime/StaticAssets.php';HorusStaticAssets::serve($root.'/panel/src/Public/assets/admin',$asset[1]);exit;}
    if(($_SERVER['HTTPS']??'')!=='on')throw new RuntimeException('HTTPS is required');
    if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)&&($_SERVER['HTTP_ORIGIN']??'')!==$config['origin']){http_response_code(403);exit('Invalid origin');}
    define('HORUS_FULL_UI',true);define('XCVM_INDEPENDENT_LAB',true);define('MAIN_HOME',$root.'/panel/src/');define('OPENSSL_EXTRA','__HORUS_MAIN_OPENSSL_EXTRA__');
    $scope='admin';$codeId=(int)($link['main_code_id']??0);$panelBase=$base;
    if(preg_match('~^/([A-Za-z0-9_-]{4,128})/(.*)$~D',$path,$nested)){
        require __DIR__.'/Transport.php';
        $lookup=new \Horus\Ui\Frontend\Transport($link,$_SERVER['REMOTE_ADDR'],bin2hex(random_bytes(32)));
        try{$access=$lookup->call('access.resolve',['code'=>$nested[1]]);}finally{$lookup->close();}
        if(!$access){http_response_code(404);exit('Not found');}
        $scope=$access['scope'];$codeId=$access['id'];$panelBase.='/'.$access['code'];
    }
    define('HORUS_MAIN_CODE_ID',$codeId);define('HORUS_UI_PANEL_BASE',$base);
    $repo=json_decode((string)file_get_contents($root.'/deployment/repository.json'),true)['repository']??'';if(!preg_match('~^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$~D',$repo,$match))throw new RuntimeException('Repository metadata missing');define('GIT_OWNER',$match[1]);foreach(['GIT_REPO_MAIN','GIT_REPO_DEV','GIT_REPO_UPDATE','GIT_REPO_BIN','GIT_REPO_FANOUT','GIT_REPO_PROXY','GIT_REPO_FFMPEG'] as $key)define($key,$match[2]);
    ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','3600');session_save_path($state.'/sessions');session_name($panelBase===$base?'PHPSESSID':HorusPanelPath::cookieName($panelBase));session_set_cookie_params(['lifetime'=>0,'path'=>$panelBase.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);session_start();
    $binding=hash('sha256',(string)$link['key_id']);if(!isset($_SESSION['horus_binding'])||!hash_equals($_SESSION['horus_binding'],$binding)){$_SESSION=[];session_regenerate_id(true);}$_SESSION['horus_binding']=$binding;
    $_SERVER['XC_CODE']=ltrim($panelBase,'/');$_SERVER['XC_SCOPE']=$scope;
    $_SERVER['SERVER_PORT']=(string)(parse_url($config['origin'],PHP_URL_PORT)?:443);
    require_once MAIN_HOME.'vendor/autoload.php';
    if(class_exists(\XcVm\Core\Auth\ReadOnlyAdminSession::class)&&method_exists(\XcVm\Core\Auth\ReadOnlyAdminSession::class,'initializeRequest'))\XcVm\Core\Auth\ReadOnlyAdminSession::initializeRequest();
    require __DIR__.'/Runtime.php';require __DIR__.'/Filesystem.php';Runtime::initialize($root,$state);Filesystem::register();require __DIR__.'/Redis.php';require __DIR__.'/Core.php';
    foreach(\XcVm\Core\Config\ConstantsInitializer::paths(MAIN_HOME) as $key=>$value){
        foreach(['content'=>'content','tmp'=>'tmp','storage'=>'storage','signals'=>'signals'] as $directory=>$alias)if(str_starts_with($value,MAIN_HOME.$directory.'/')){$value='horus-main://'.$alias.'/'.substr($value,strlen(MAIN_HOME.$directory.'/'));break;}
        if($key==='LOGS_TMP_PATH')$value=$state.'/logs/';
        if(!defined($key))define($key,$value);
    }
    define('PHP_BIN',PHP_BINARY);
    if($_FILES!==[])Runtime::stageUploads();
    header('X-Horus-UI-Renderer: local-php');header('Cache-Control: no-store');
    require MAIN_HOME.'Public/index.php';
}catch(\Horus\Ui\Frontend\AuthenticationExpired $e){
    if(class_exists(\XcVm\Core\Auth\ReadOnlyAdminSession::class,false)&&\XcVm\Core\Auth\ReadOnlyAdminSession::managed()){
        \XcVm\Core\Auth\ReadOnlyAdminSession::invalidate();
    }else{
        if(session_status()!==PHP_SESSION_ACTIVE)session_start();$_SESSION=[];session_regenerate_id(true);session_write_close();
    }
    if(!headers_sent()){
        header('Cache-Control: no-store');
        if(strtolower($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='xmlhttprequest'){http_response_code(401);header('Content-Type: application/json');echo '{"result":false,"error":"SESSION_EXPIRED"}';}
        else{http_response_code(303);header('Location: '.($panelBase??$base).'/login');}
    }
}catch(Throwable $e){error_log('Horus full UI: '.get_class($e).': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine().' via '.json_encode(array_map(static fn($f)=>($f['class']??'').($f['type']??'').($f['function']??''),$e->getTrace())));if(!headers_sent()){http_response_code(503);header('Content-Type: text/plain; charset=utf-8');header('Cache-Control: no-store');}echo 'تعذر الاتصال ببيانات البانل. البث على المين مستقل عن الواجهة.'."\n".'إعداد المين أو تغييره: '.($config['origin']??'').$base.'/control';}
