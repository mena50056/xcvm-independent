<?php
declare(strict_types=1);
// Loopback-only test router: real session/scope code, synthetic MAIN metadata.
namespace XcVm\Domain\User {
    final class UserRepository {
        public static function getRegisteredUserById(int $id): ?array {
            $state=\fixtureState();file_put_contents(\fixtureDirectory().'/fresh-'.$GLOBALS['tag'],"user\n",FILE_APPEND);
            return !empty($state['missing']) ? null : $state['user'];
        }
    }
}
namespace XcVm\Core\Auth {
    function time(): int {return \fixtureNow();}
    final class AuthRepository {
        public static function getPermissions(int $id): array {
            file_put_contents(\fixtureDirectory().'/fresh-'.$GLOBALS['tag'],"permissions\n",FILE_APPEND);
            return \fixtureState()['permissions'];
        }
    }
}
namespace XcVm\Infrastructure\Bootstrap {function time(): int {return \fixtureNow();}}
namespace {
    if(PHP_SAPI!=='cli-server'||!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)||!getenv('HORUS_SESSION_TEST_DIR')){http_response_code(404);exit;}
    require dirname(__DIR__).'/panel/src/vendor/autoload.php';
    use XcVm\Core\Auth\ReadOnlyAdminSession;
    use XcVm\Core\Auth\SessionManager;
    use XcVm\Core\Bootstrap\BootState;
    use XcVm\Core\Bootstrap\Stage\SessionStage;
    use XcVm\Core\Container\ServiceContainer;
    use XcVm\Core\Enum\BootContext;
    use XcVm\Core\Validation\InputValidator;
    use XcVm\Infrastructure\Bootstrap\AdminScopeBootstrap;
    function fixtureDirectory(): string {return (string)getenv('HORUS_SESSION_TEST_DIR');}
    function fixtureNow(): int {return isset($_SERVER['HTTP_X_FIXTURE_NOW'])?(int)$_SERVER['HTTP_X_FIXTURE_NOW']:\time();}
    function fixtureState(): array {return json_decode((string)file_get_contents(fixtureDirectory().'/state.json'),true,32,JSON_THROW_ON_ERROR);}
    function fixtureSave(array $state): void {$tmp=fixtureDirectory().'/state-'.getmypid().'.tmp';file_put_contents($tmp,json_encode($state,JSON_THROW_ON_ERROR));rename($tmp,fixtureDirectory().'/state.json');}
    function fixtureOut(array $out): never {header('Content-Type: application/json');echo json_encode($out,JSON_THROW_ON_ERROR);exit;}
    class XC_Bootstrap {
        public const CONTEXT_ADMIN='admin';
        private static bool $booted=false;
        public static function boot(string $context): void {
            if(self::$booted)return;self::$booted=true;
            $state=new BootState(BootContext::Admin,[],ServiceContainer::getInstance());
            (new SessionStage())->run($state);
            $GLOBALS['during_boot_active']=session_status()===PHP_SESSION_ACTIVE;
            file_put_contents(fixtureDirectory().'/ready-'.$GLOBALS['tag'],json_encode(['locked'=>$GLOBALS['during_boot_active']]));
            usleep((int)($_SERVER['HTTP_X_FIXTURE_DELAY']??0)*1000);
            InputValidator::cleanGlobals($_SESSION);
            $fresh=fixtureState();$GLOBALS['rSettings']=$fresh['settings'];$GLOBALS['rMobile']=false;
            foreach(['rServers','rProxyServers','allServers'] as $name)$GLOBALS[$name]=[];
            $GLOBALS['db']=new class {
                public function query(string $sql,mixed ...$args): void {}
                public function get_row(): array {return ['count'=>1];}
            };
        }
    }
    $tag=(string)($_SERVER['HTTP_X_FIXTURE_TAG']??'default');if(!preg_match('/^[a-z0-9-]{1,50}$/D',$tag))exit;
    $_SERVER['REMOTE_ADDR']=(string)($_SERVER['HTTP_X_FIXTURE_IP']??'192.0.2.10');
    $_SERVER['XC_SCOPE']=($_SERVER['HTTP_X_FIXTURE_SCOPE']??'admin');$_SERVER['XC_CODE']='TREND';$_SERVER['HTTPS']='on';
    $path=(string)parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$page=basename($path);
    define('MAIN_HOME',fixtureDirectory().'/');define('TMP_PATH',fixtureDirectory().'/');define('SERVER_ID',1);
    if(($_SERVER['HTTP_X_FIXTURE_NATIVE']??'')!=='1')define('HORUS_FULL_UI',true);
    define('PAGE_NAME',$page);define('PHP_ERRORS',false);
    ini_set('session.save_path',fixtureDirectory().'/sessions');ini_set('session.gc_probability','0');ini_set('session.cache_limiter','');
    session_name('PHPSESSID');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');session_start();
    if($page==='seed') {
        $state=['user'=>['id'=>9,'username'=>'fixture','password'=>'fixture-credential','status'=>1,'member_group_id'=>1,'timezone'=>'','hue'=>0,'theme'=>0,'lang'=>'en'],
            'permissions'=>['is_admin'=>1,'allowed_pages'=>'[]'],'settings'=>['ip_logout'=>0,'ip_subnet_match'=>0,'update_version'=>'1','js_navigate'=>1]];
        fixtureSave($state);
        $_SESSION=['hash'=>9,'verify'=>md5('fixture||fixture-credential'),'code'=>123,'horus_binding'=>'fixture-binding','ip'=>'192.0.2.10','last_activity'=>fixtureNow(),
            'csrf'=>'old-token','prefs'=>['theme'=>'light'],'reseller'=>77,'rverify'=>'other-scope-proof'];
        $id=session_id();session_write_close();fixtureOut(['seeded'=>true,'sid'=>$id]);
    }
    if($page==='inspect') {$out=$_SESSION;session_write_close();fixtureOut($out);}
    if($page==='write') {
        $operation=(string)($_GET['operation']??'prefs');$state=fixtureState();
        $_SESSION['csrf']='new-token';$_SESSION['prefs']=['theme'=>'dark','nested'=>'../new'.chr(0).'value'];$_SESSION['unrelated']='retained';
        if($operation==='logout')SessionManager::clearContext('admin');
        if($operation==='rotate'){session_regenerate_id(true);$_SESSION['hash']=19;$_SESSION['verify']='new-login-proof';}
        if($operation==='code')$_SESSION['code']='new-code';
        if($operation==='ip')$_SESSION['ip']='192.0.2.11';
        if($operation==='strict-ip'){$_SESSION['ip']='192.0.2.11';$state['settings']['ip_logout']=1;}
        if($operation==='password')$state['user']['password']='changed-credential';
        if($operation==='disabled')$state['user']['status']=0;
        if($operation==='permissions')$state['permissions']['is_admin']=0;
        if($operation==='missing')$state['missing']=true;
        if($operation==='expired')$_SESSION['last_activity']=fixtureNow()-3601;
        if($operation==='boundary')$_SESSION['last_activity']=fixtureNow()-3600;
        if($operation==='delete'){session_destroy();fixtureOut(['deleted'=>true]);}
        fixtureSave($state);$id=session_id();session_write_close();fixtureOut(['written'=>true,'sid'=>$id]);
    }
    if(($_SERVER['HTTP_X_FIXTURE_OLD_ROUTER']??'')!=='1')ReadOnlyAdminSession::initializeRequest();
    if(isset($_SERVER['HTTP_X_FIXTURE_EXPIRE']))$_SESSION['last_activity']=fixtureNow()-(int)$_SERVER['HTTP_X_FIXTURE_EXPIRE'];
    if(($_SERVER['HTTP_X_FIXTURE_OLD_SCOPE']??'')==='1') {
        $_SESSION['last_activity']=time();session_write_close();XC_Bootstrap::boot('admin');
    } else {
        (new AdminScopeBootstrap())->boot();
    }
    $activeBeforeModule=session_status()===PHP_SESSION_ACTIVE;
    $_SESSION['module_csrf']='module-token';
    if(isset($_SERVER['HTTP_X_FIXTURE_LATE_DELAY'])) {
        session_write_close();file_put_contents(fixtureDirectory().'/late-'.$tag,'ready');
        usleep((int)$_SERVER['HTTP_X_FIXTURE_LATE_DELAY']*1000);
    }
    if(($_SERVER['HTTP_X_FIXTURE_LATE']??'')==='clear') {
        // Exercise the real late hydration/clear/JSON order, not a copied guard.
        $fresh=fixtureState();$fresh['user']['status']=0;fixtureSave($fresh);
        \XcVm\Core\Http\RequestManager::set(['id'=>'streams','draw'=>1,'start'=>0,'length'=>25]);
        (new \XcVm\Public\Controllers\Admin\TableController())->index();exit;
    }
    if(($_SERVER['HTTP_X_FIXTURE_LATE']??'')==='backend') {
        session_write_close();
        // Execute the actual catch body without opening a MAIN/TLS connection.
        $source=(string)file_get_contents(dirname(__DIR__).'/hosted-ui/full/router.php');
        $marker='}catch(\\Horus\\Ui\\Frontend\\AuthenticationExpired $e){';
        $start=strpos($source,$marker);$end=strpos($source,'}catch(Throwable $e){',$start);
        if($start===false||$end===false)throw new \RuntimeException('CATCH_BOUNDARY_CHANGED');
        $panelBase=$base='/TREND';eval(substr($source,$start+strlen($marker),$end-$start-strlen($marker)));exit;
    }
    $out=['accepted'=>true,'managed'=>ReadOnlyAdminSession::managed(),'during_boot_active'=>$during_boot_active??false,'module_active'=>$activeBeforeModule,
        'csrf'=>$_SESSION['csrf']??null,'prefs'=>$_SESSION['prefs']??null,'reseller'=>$_SESSION['reseller']??null,'ip'=>$_SESSION['ip']??null];
    session_write_close();fixtureOut($out);
}
