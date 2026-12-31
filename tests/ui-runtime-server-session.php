<?php
declare(strict_types=1);

// Execute the real endpoints and real guards with a real PHP file session.
// Stop at the first telemetry/data dependency, never contacting a MAIN or DB.
namespace XcVm\Core\Auth {
    final class Authorization {
        public static function check(string $type, string $key): bool {
            $GLOBALS['checked_permissions'][] = [$type, $key];
            return $GLOBALS['allowed'];
        }
    }
}
namespace XcVm\Streaming\Health {
    final class ProcessChecker { public static function getWatchdog(int $id): array { \fixtureDependency(); return []; } }
}
namespace XcVm\Core\Http {
    final class RequestManager {
        public static function has(string $key): bool { return false; }
        public static function get(string $key): mixed { return 1; }
    }
}

namespace {
    final class DependencyReached extends RuntimeException {}
    function fixtureDependency(): never {
        $GLOBALS['dependency_reached'] = true;
        if (session_status() !== PHP_SESSION_NONE) throw new RuntimeException('SESSION_LOCK_RETAINED');
        $handle = fopen($GLOBALS['session_file'], 'r+');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) throw new RuntimeException('SESSION_FILE_STILL_LOCKED');
        $GLOBALS['unlocked'] = true;
        $GLOBALS['persisted'] = str_contains(stream_get_contents($handle), 'authenticated_fixture');
        flock($handle, LOCK_UN); fclose($handle);
        throw new DependencyReached();
    }
    if (!isset($argv[1])) {
        $checks = 0;
        foreach (['serverView','serverStats'] as $action) {
            foreach (['allowed', 'permission-denied', 'xhr-denied'] as $mode) {
                $process = proc_open([PHP_BINARY, __FILE__, $action, $mode], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
                if (!is_resource($process)) throw new RuntimeException('PROCESS_FAILED');
                fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
                if (proc_close($process) !== 0) throw new RuntimeException($action.': '.$stderr.' '.$stdout);
                $marker = strpos($stdout, 'FIXTURE:');
                $result = json_decode(substr($stdout, $marker + 8), true, 32, JSON_THROW_ON_ERROR);
                $expected = $mode === 'allowed';
                if ($result['reached'] !== $expected || $result['released'] !== $expected || $result['persisted'] !== $expected) throw new RuntimeException('SESSION_RELEASE_POLICY');
                if ($result['permission_checked'] !== ($mode !== 'xhr-denied')) throw new RuntimeException('GUARD_ORDER_CHANGED');
                if (!$result['actor_preserved'] || $result['session_active_at_exit'] === $expected) throw new RuntimeException('UNAUTHORIZED_SESSION_CHANGED');
                $checks += 6;
            }
        }
        echo json_encode(['accepted'=>true,'scenarios'=>6,'checks'=>$checks,'network_or_database_used'=>false])."\n";
        exit;
    }
    $action = $argv[1]; $mode = $argv[2] ?? '';
    if (!in_array($action,['serverView','serverStats'],true) || !in_array($mode,['allowed','permission-denied','xhr-denied'],true)) throw new RuntimeException('INVALID_CASE');
    $directory = sys_get_temp_dir().'/horus-stats-session-'.bin2hex(random_bytes(6)); mkdir($directory,0700);
    ini_set('session.save_path',$directory); ini_set('session.use_cookies','0'); session_id(bin2hex(random_bytes(16))); session_start();
    $_SESSION['actor'] = 'authenticated_fixture';
    $GLOBALS['session_file'] = $directory.'/sess_'.session_id();
    $GLOBALS['allowed'] = $mode !== 'permission-denied';
    $GLOBALS['checked_permissions'] = []; $GLOBALS['dependency_reached'] = false; $GLOBALS['unlocked'] = false; $GLOBALS['persisted'] = false;
    $_SERVER['HTTP_X_REQUESTED_WITH'] = $mode === 'xhr-denied' ? '' : 'XMLHttpRequest';
    $rServers = [1=>['id'=>1,'gpu_info'=>'[]','watchdog_data'=>'{}','connections'=>0,'users'=>0]];
    $rProxyServers = [];
    $db = new class { public function query(mixed ...$args): never { fixtureDependency(); } };
    register_shutdown_function(static function() use ($directory): void {
        $result = ['reached'=>$GLOBALS['dependency_reached'],'released'=>$GLOBALS['unlocked'],'persisted'=>$GLOBALS['persisted'],'permission_checked'=>count($GLOBALS['checked_permissions']) > 0,'actor_preserved'=>($_SESSION['actor']??null)==='authenticated_fixture','session_active_at_exit'=>session_status()===PHP_SESSION_ACTIVE];
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        foreach (glob($directory.'/*') ?: [] as $file) unlink($file);
        rmdir($directory);
        echo 'FIXTURE:'.json_encode($result);
    });
    require dirname(__DIR__).'/panel/src/Public/Controllers/Admin/Ajax/BaseAjaxController.php';
    require dirname(__DIR__).'/panel/src/Public/Controllers/Admin/Ajax/ServerAjaxController.php';
    try { (new \XcVm\Public\Controllers\Admin\Ajax\ServerAjaxController())->{$action}(); }
    catch (DependencyReached) {}
}
