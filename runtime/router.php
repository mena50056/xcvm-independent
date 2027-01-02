<?php
declare(strict_types=1);
require_once __DIR__.'/ActivationPublicListener.php';
$_SERVER = HorusActivationPublicListener::resolve($_SERVER);
$activationHttpFailure = HorusActivationPublicListener::httpEntryFailure($_SERVER,
    dirname(__DIR__).'/panel/src/config/horus_activation');
if ($activationHttpFailure !== null) {
    http_response_code($activationHttpFailure['status']);
    header('Content-Type: application/json');header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');echo $activationHttpFailure['body'];return;
}
// The opt-in management bridge authenticates before loading the panel or database.
if (parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)==='/horus-connect/v1/rpc') {require __DIR__.'/hosted-connect.php';return;}
require_once __DIR__.'/bootstrap.php';
if (!defined('MAIN_HOME')) define('MAIN_HOME',dirname(__DIR__).'/panel/src/');
require_once MAIN_HOME.'vendor/autoload.php';
\XcVm\Core\Config\ConstantsInitializer::init(MAIN_HOME);
$_SERVER['SERVER_ADDR']='127.0.0.1';
if(($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https')$_SERVER['HTTPS']='on';
if(($_SERVER['REMOTE_ADDR']??'')==='127.0.0.1' && filter_var($_SERVER['HTTP_X_REAL_IP']??'',FILTER_VALIDATE_IP))$_SERVER['REMOTE_ADDR']=$_SERVER['HTTP_X_REAL_IP'];
// A stateless reseller integration remains on MAIN when its graphical UI is
// hosted. It never enters a browser session or the unrestricted REST surface.
if(parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)==='/api/reseller/v1') {
    require_once __DIR__.'/ResellerApiListener.php';
    $resellerAnswer=HorusResellerApiListener::route($_SERVER,
        static fn():string=>(string)file_get_contents('php://input',false,null,0,HorusResellerApiListener::MAX_BODY+1),
        static function(array $request):array {
            \XcVm\Infrastructure\Bootstrap\WebApiBootstrap::init('reseller');
            return (new \XcVm\Public\Controllers\Api\ResellerIntegrationController())->index($request);
        });
    HorusResellerApiListener::emit($resellerAnswer);return;
}
$path=(string)parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(isset($_SERVER['HTTP_X_HORUS_ORIGINAL_KEY'])&&str_starts_with($path,'/horus_xc/')) {
    require_once __DIR__.'/OriginalPanelPeer.php';
    try {$_SERVER=HorusOriginalPanelPeer::resolve($_SERVER,(string)getenv('XCVM_LAB_STATE'));}
    catch(HorusConnectError $e){http_response_code($e->status);header('Cache-Control: no-store');echo 'UI relay denied.';return;}
}
if(!str_starts_with($path,'/horus_xc/assets/')) {
    require_once __DIR__.'/ProxyPeer.php';
    $proxyPeers=\XcVm\Core\Cache\FileCache::getCache('proxy_servers')?:[];
    $_SERVER=HorusProxyPeer::resolve($_SERVER,is_array($proxyPeers)?$proxyPeers:[]);
    // Initial credentials are not the only playback entry: replaying a /play,
    // /auth, /hls or /key token on MAIN must obey the same proxy-only policy.
    if(HorusProxyPeer::isStreamingPath($path)) {
        $streamSettings=\XcVm\Core\Cache\FileCache::getCache('settings');
        $streamServers=\XcVm\Core\Cache\FileCache::getCache('servers');
        $streamStatus=HorusProxyPeer::streamingStatus($path,$_SERVER,
            is_array($streamSettings)?$streamSettings:null,is_array($streamServers)?$streamServers:null,
            is_array($proxyPeers)?$proxyPeers:[],(int)\XcVm\Core\Config\ConfigReader::get('server_id'));
        if($streamStatus!==0){
            http_response_code($streamStatus);header('Cache-Control: no-store');
            echo $streamStatus===403?'Proxy access required.':'Streaming configuration unavailable.';return;
        }
    }
}
if($path==='/horus-proxy/v1/sync'){require __DIR__.'/proxy-sync.php';return;}
if($path==='/.well-known/horus-proxy-origin'){require __DIR__.'/proxy-origin-health.php';return;}
if(str_starts_with($path,'/cluster/v1/')){require __DIR__.'/cluster-http.php';return;}
if($path==='/horus-activation/v1/relay'){require __DIR__.'/activation-relay.php';return;}
// Activation profiles cannot take over media or management routes. A bad
// control registry must not interrupt the independent streaming data plane.
$activationControlPath = !str_starts_with($path, '/horus_xc/')
    && !str_starts_with($path, '/api/reseller')
    && !(class_exists('HorusProxyPeer', false) && HorusProxyPeer::isStreamingPath($path))
    && !str_starts_with($path, '/playlist/')
    && !in_array($path, ['/horus_xc','/player_api.php','/get.php','/playlist','/playlist.php','/api/playlist','/epg','/xmltv.php','/enigma2.php','/metrics'], true);
if($activationControlPath && is_file(CONFIG_PATH.'horus_activation/registry.json')) {
    try {
        $activationAnswer = \XcVm\Domain\Activation\ActivationMain::tryHandle($_SERVER,
            static fn(): string => (string)file_get_contents('php://input', false, null, 0, 32769));
        if($activationAnswer !== null) {
            http_response_code($activationAnswer['status']);
            foreach($activationAnswer['headers'] as $headerName=>$headerValue)header($headerName.': '.$headerValue);
            echo $activationAnswer['body'];return;
        }
    } catch(\Throwable) {
        http_response_code(503);header('Content-Type: application/json');header('Cache-Control: no-store');
        echo '{"error":"ACTIVATION_CONFIGURATION_UNAVAILABLE"}';return;
    }
}
// Subscriber application metadata remains on MAIN when management is hosted.
if($path==='/player_api.php') {
    $_SERVER['XC_SCOPE']='api';$_SERVER['XC_API']='player_api';
    require MAIN_HOME.'Public/index.php';return;
}
// Native or imported Trend compatibility is selected on MAIN, never by a request field.
// Both V1 source routes use the same admission, subscription and device checks.
if(in_array($path,['/api/active','/api/login'],true)) {
    $_SERVER['XC_SCOPE']='api';$_SERVER['XC_API']='master_active';
    require MAIN_HOME.'Public/index.php';return;
}
// Native JSON clients have a separate entry point; this never selects or
// changes the imported Trend backend, and never exposes management actions.
if(in_array($path,['/api/active_codes','/api/active_code','/active_codes.php','/active_code.php'],true)) {
    $_SERVER['XC_SCOPE']='api';$_SERVER['XC_API']='active_code';
    $_SERVER['HORUS_ACTIVE_CODE_CLIENT_ONLY']='1';
    require MAIN_HOME.'Public/index.php';return;
}
// Public playlist downloads use subscriber authentication, never an admin session.
if (in_array($path, ['/get.php', '/playlist', '/playlist.php', '/api/playlist'], true)
    || preg_match('~^/playlist/([^/]+)/([^/]+)(?:/([^/]+))?$~', $path, $playlistCredentials)
    || preg_match('~^/playlist/([^/]+)$~', $path, $playlistToken)) {
    if (!empty($playlistCredentials)) {
        $_GET['username'] = rawurldecode($playlistCredentials[1]);
        $_GET['password'] = rawurldecode($playlistCredentials[2]);
        if (isset($playlistCredentials[3])) $_GET['type'] = rawurldecode($playlistCredentials[3]);
    } elseif (!empty($playlistToken)) {
        $_GET['token'] = rawurldecode($playlistToken[1]);
    }
    $_SERVER['XC_SCOPE'] = 'api';
    $_SERVER['XC_API'] = 'playlist';
    require MAIN_HOME.'Public/index.php';return;
}
if(preg_match('~^/live/([^/]+)/([^/]+)/(\d+)\.(ts|m3u8)$~',$path,$m)) {
    $_GET+=['type'=>'live','username'=>rawurldecode($m[1]),'password'=>rawurldecode($m[2]),'stream'=>$m[3],'extension'=>$m[4]];
    $_SERVER['XC_STREAM']='auth';require MAIN_HOME.'Public/stream/index.php';return;
}
// Both web players also issue the ordinary Xtream VOD paths. They enter the
// same subscriber admission as encrypted playlist URLs, never the file handler.
if(preg_match('~^/(movie|series)(?:/|$)~D',$path)) {
    if(!preg_match('~^/(movie|series)/([^/]+)/([^/]+)/([1-9][0-9]{0,9})\.([A-Za-z0-9]{1,8})$~D',$path,$m)
        || (int)$m[4]>2147483647) {
        http_response_code(400);header('Cache-Control: no-store');echo 'Invalid playback path.';return;
    }
    $username=rawurldecode($m[2]);$password=rawurldecode($m[3]);
    foreach([$username,$password] as $credential) {
        if($credential==='' || $credential==='.' || $credential==='..'
            || preg_match('~[\\\\/\x00-\x1f\x7f]~',$credential)) {
            http_response_code(400);header('Cache-Control: no-store');echo 'Invalid playback path.';return;
        }
    }
    // The path is authoritative. A token or UTC query must not replace its
    // credentials or turn a movie/episode request into another playback type.
    unset($_GET['token'],$_GET['utc']);
    $_GET['type']=$m[1];$_GET['username']=$username;$_GET['password']=$password;
    $_GET['stream']=$m[4];$_GET['extension']=strtolower($m[5]);
    $_SERVER['XC_STREAM']='auth';require MAIN_HOME.'Public/stream/index.php';return;
}
// Encrypted playlist entries still pass through subscriber admission: the
// auth endpoint decrypts the token and checks the line, bouquet and output.
if(preg_match('~^/play/([^/]+)$~',$path,$m)) {
    $_GET['token']=rawurldecode($m[1]);$_SERVER['XC_STREAM']='auth';require MAIN_HOME.'Public/stream/index.php';return;
}
if(preg_match('~^/auth/([^/]+)$~',$path,$m)) {
    $_GET['token']=rawurldecode($m[1]);$_SERVER['XC_STREAM']='live';require MAIN_HOME.'Public/stream/index.php';return;
}
if(preg_match('~^/vauth/([^/]+)$~',$path,$m)) {
    // CDN links name the media in the path and carry the sealed token in
    // the query. For ordinary links the path token remains authoritative.
    if(!preg_match('~^[1-9][0-9]*\.[A-Za-z0-9]+$~D',$m[1]) || !isset($_GET['token'])) {
        $_GET['token']=rawurldecode($m[1]);
    }
    $_SERVER['XC_STREAM']='vod';require MAIN_HOME.'Public/stream/index.php';return;
}
if(preg_match('~^/(hls|key)/([^/]+)$~',$path,$m)) {
    $_GET['token']=rawurldecode($m[2]);$_SERVER['XC_STREAM']=$m[1]==='hls'?'segment':'key';require MAIN_HOME.'Public/stream/index.php';return;
}
// Hosted UI availability/configuration is deliberately outside all playback paths.
require_once __DIR__.'/ManagementMode.php';
if(HorusManagementMode::handle($path,(string)getenv('XCVM_LAB_STATE')))return;
// Keep existing page requests valid while the canonical panel prefix changes.
if($path === '/lab' || str_starts_with($path,'/lab/')) {
    $suffix=substr((string)$_SERVER['REQUEST_URI'],4);
    header('Location: /horus_xc'.($suffix === '' ? '/' : $suffix),true,307);return;
}
if($path === '/horus_xc'){header('Location: /horus_xc/',true,307);return;}
// Expose assets only, never the state, source tree, exports or arbitrary PHP.
if (preg_match('~^/horus_xc/assets/(.+)$~',$path,$m)) {
    require_once __DIR__ . '/StaticAssets.php';
    HorusStaticAssets::serve(MAIN_HOME . 'Public/assets/admin', $m[1]);
    return;
}
if(!str_starts_with($path,'/horus_xc/')){header('Location: /horus_xc/login');return;}
$_SERVER['XC_SCOPE']='admin';$_SERVER['XC_CODE']='horus_xc';
require MAIN_HOME.'Public/index.php';
