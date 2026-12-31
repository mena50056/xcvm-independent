<?php
declare(strict_types=1);

// The hosted fixture records the proxy calls, dispatching them through the real
// MAIN Services/Files policy and real igbinary FileCache in a separate process.
// A separate process keeps the GUI proxy and MAIN implementation class distinct.
namespace XcVm\Core\Cache {
    if (($argv[1] ?? '') === 'hosted') {
        final class FileCache {
            public static function getCache(string $key, ?int $maxAge = null): mixed {
                return \Horus\Ui\Frontend\Runtime::invoke(self::class, 'getCache', func_get_args())['result'];
            }
        }
    }
}
namespace Horus\Ui\Frontend {
    final class Runtime {
        public static array $calls = [];
        public static array $pipes = [];
        public static function invoke(string $class, string $method, array $args): array {
            self::$calls[] = [$class, $method, $args];
            \Horus\Ui\Wire::write(self::$pipes[0], ['class'=>$class, 'method'=>$method, 'args'=>$args]);
            $response = \Horus\Ui\Wire::read(self::$pipes[1]);
            if (isset($response['error'])) throw new \RuntimeException($response['error']);
            return $response['value'];
        }
    }
}
namespace {
    require dirname(__DIR__).'/panel/src/vendor/autoload.php';
    require dirname(__DIR__).'/runtime/ui-shared/Wire.php';
    use Horus\Ui\Frontend\Runtime;
    use Horus\Ui\Wire;
    use XcVm\Core\Bootstrap\BootState;
    use XcVm\Core\Bootstrap\Stage\HostVerificationStage;
    use XcVm\Core\Container\ServiceContainer;
    use XcVm\Core\Enum\BootContext;

    function generateError(string $code): never { throw new RuntimeException($code); }
    function hostCheck(bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
        $GLOBALS['checks']++;
    }
    if (!function_exists('igbinary_serialize')) throw new RuntimeException('IGBINARY_REQUIRED');
    $GLOBALS['checks'] = 0;
    $scope = $argv[1] ?? null;
    if ($scope === 'backend') {
        define('CACHE_TMP_PATH', $argv[2].'/');
        require dirname(__DIR__).'/runtime/ui-main/Files.php';
        require dirname(__DIR__).'/runtime/ui-main/Services.php';
        $files = new Horus\Ui\Main\Files(['tmp'=>$argv[2]]);
        $services = new Horus\Ui\Main\Services($files,'',dirname(__DIR__));
        while (($frame = Wire::read(STDIN)) !== null) {
            try { $result = ['value'=>$services->run('service.call',$frame)]; }
            catch (Throwable $error) { $result = ['error'=>$error->getMessage()]; }
            Wire::write(STDOUT,$result);
        }
        exit;
    }
    $cases = [
        'missing-settings'=>[null,null,'forbidden.invalid',false,1],
        'empty-settings'=>['',null,'forbidden.invalid',false,1],
        'corrupt-settings'=>['corrupt',null,'forbidden.invalid',false,1],
        'scalar-settings'=>[19,null,'forbidden.invalid',false,1],
        'disabled'=>[['verify_host'=>0],['allowed.invalid'],'forbidden.invalid',false,1],
        'no-flag'=>[[],['allowed.invalid'],'forbidden.invalid',false,1],
        'missing-domains'=>[['verify_host'=>1],null,'forbidden.invalid',false,2],
        'empty-domains'=>[['verify_host'=>1],'','forbidden.invalid',false,2],
        'corrupt-domains'=>[['verify_host'=>1],'corrupt','forbidden.invalid',false,2],
        'scalar-domains'=>[['verify_host'=>1],19,'forbidden.invalid',false,2],
        'no-domains'=>[['verify_host'=>1],[],'forbidden.invalid',false,2],
        'allowed'=>[['verify_host'=>1],['allowed.invalid'],'allowed.invalid',false,2],
        'forbidden'=>[['verify_host'=>1],['allowed.invalid'],'forbidden.invalid',true,2],
        'port-stripped'=>[['verify_host'=>1],['allowed.invalid'],' allowed.invalid:443 ',false,2],
        'case-preserved'=>[['verify_host'=>1],['allowed.invalid'],'ALLOWED.invalid',true,2],
        'ipv4'=>[['verify_host'=>1],['allowed.invalid'],'192.0.2.1:443',false,2],
        'ipv6-defined'=>[['verify_host'=>1],['allowed.invalid'],'2001:db8::1',false,2],
        'legacy-host'=>[['verify_host'=>1],['allowed.invalid'],'xc_vm',false,2],
        'legacy-loose-match'=>[['verify_host'=>1],[true],'anything.invalid',false,2],
        'old-cache'=>[['verify_host'=>1],['allowed.invalid'],'forbidden.invalid',true,2],
    ];
    if ($scope === null) {
        $total = 0;
        foreach (['native','hosted'] as $mode) foreach (array_keys($cases) as $case) {
            $process = proc_open([PHP_BINARY,__FILE__,$mode,$case],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('PROCESS_FAILED');
            fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
            if (proc_close($process) !== 0) throw new RuntimeException($mode.'/'.$case.': '.$out.' '.$err);
            $result = json_decode($out,true,32,JSON_THROW_ON_ERROR); hostCheck($result['accepted'] === true,'CHILD_FAILED'); $total += $result['checks'];
        }
        echo json_encode(['accepted'=>true,'scenarios'=>40,'checks'=>$total,'transport'=>'recording-proxy-real-MAIN-services-cache','database_or_network_used'=>false])."\n";
        exit;
    }
    if (!in_array($scope,['native','hosted'],true) || !isset($cases[$argv[2] ?? ''])) throw new RuntimeException('UNKNOWN_CASE');
    $GLOBALS['checks'] = 0;
    $case = $argv[2]; [$settings,$domains,$host,$denied,$expectedCalls] = $cases[$case];
    $directory = sys_get_temp_dir().'/horus-host-check-'.bin2hex(random_bytes(6)); mkdir($directory,0700);
    $process = null;
    register_shutdown_function(static function() use ($directory,&$process): void {
        if ($process !== null) {
            foreach (Runtime::$pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            proc_close($process);
        }
        foreach (glob($directory.'/*') ?: [] as $file) unlink($file);
        rmdir($directory);
    });
    foreach (['settings'=>$settings,'allowed_domains'=>$domains] as $name=>$value) {
        if ($value === null) continue;
        file_put_contents($directory.'/'.$name, is_string($value) ? $value : igbinary_serialize($value));
        if ($case === 'old-cache') touch($directory.'/'.$name,time()-86400*365);
    }
    if ($scope === 'hosted') {
        define('HORUS_FULL_UI',true);
        // No logged-in session is introduced: this is the existing prelogin
        // application capability; its MAIN file-root policy remains enforced.
        $_SESSION = [];
        $process = proc_open([PHP_BINARY,__FILE__,'backend',$directory],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],Runtime::$pipes);
        if (!is_resource($process)) throw new RuntimeException('BACKEND_PROCESS_FAILED');
        define('CACHE_TMP_PATH','horus-main://tmp/');
    } else define('CACHE_TMP_PATH',$directory.'/');
    (new HostVerificationStage())->run(new BootState(BootContext::Cli,[],ServiceContainer::getInstance()));
    hostCheck(Runtime::$calls === [],'CLI_MUST_SKIP_HOST_LOOKUPS');
    $_SERVER['HTTP_HOST'] = $host;
    if ($case === 'ipv6-defined') define('HOST',$host); // Preserve the existing pre-defined HOST branch.
    $state = new class(BootContext::Admin,[],ServiceContainer::getInstance()) extends BootState { public function isCli(): bool { return false; } };
    $error = null;
    try { (new HostVerificationStage())->run($state); } catch (RuntimeException $exception) { $error = $exception->getMessage(); }
    hostCheck($error === ($denied ? 'INVALID_HOST' : null),'HOST_DECISION_CHANGED');
    if ($scope === 'hosted') {
        hostCheck(count(Runtime::$calls) === $expectedCalls,'HOST_LOOKUP_NOT_BOUNDED');
        hostCheck(Runtime::$calls[0] === [\XcVm\Core\Cache\FileCache::class,'getCache',['settings']],'SETTINGS_MUST_HAVE_NO_TTL');
        if ($expectedCalls === 2) hostCheck(Runtime::$calls[1] === [\XcVm\Core\Cache\FileCache::class,'getCache',['allowed_domains']],'DOMAINS_MUST_HAVE_NO_TTL');
        hostCheck($_SESSION === [],'ANONYMOUS_CONTEXT_MUTATED');
        $deniedPath = false;
        try { Runtime::invoke(\XcVm\Core\Cache\FileCache::class,'getCache',['../private']); } catch (RuntimeException $exception) { $deniedPath = $exception->getMessage() === 'MAIN_DATA_PATH_DENIED'; }
        hostCheck($deniedPath,'EXISTING_MAIN_PATH_POLICY_BYPASSED');
    } else hostCheck(Runtime::$calls === [],'NATIVE_PATH_USED_PROXY');
    // The standard FileCache reader removes empty entries; native host
    // verification intentionally keeps its previous direct-read behavior.
    if ($case === 'empty-settings') hostCheck(is_file($directory.'/settings') === ($scope === 'native'),'CORRUPT_READER_BEHAVIOR');
    if ($case === 'empty-domains') hostCheck(is_file($directory.'/allowed_domains') === ($scope === 'native'),'CORRUPT_DOMAIN_READER_BEHAVIOR');
    echo json_encode(['accepted'=>true,'case'=>$case,'checks'=>$GLOBALS['checks']],JSON_THROW_ON_ERROR)."\n";
}
