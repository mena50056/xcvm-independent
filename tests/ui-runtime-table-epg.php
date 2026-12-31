<?php
declare(strict_types=1);

// Keep the real data-path policy and PHP stream wrapper. Only the transport is
// replaced: each recorded call is dispatched to the actual MAIN Files class.
namespace Horus\Ui\Frontend {
    final class Runtime {
        public static \Horus\Ui\Main\Files $files;
        public static array $calls = [];
        public static function call(string $operation, array $arguments = []): mixed {
            if (!in_array($operation, ['files.glob', 'files.stat'], true)) {
                throw new \RuntimeException('UNEXPECTED_RPC');
            }
            self::$calls[] = [$operation, $arguments];
            return self::$files->run($operation, $arguments);
        }
    }
}
namespace XcVm\Domain\Stream {
    final class CategoryService {
        public static function getAllByType(string $type): array { return []; }
    }
}
namespace {
    require dirname(__DIR__).'/panel/src/vendor/autoload.php';
    require dirname(__DIR__).'/runtime/ui-main/Files.php';
    require dirname(__DIR__).'/hosted-ui/full/Filesystem.php';

    use Horus\Ui\Frontend\Filesystem;
    use Horus\Ui\Frontend\Runtime;
    use Horus\Ui\Main\Files;
    use XcVm\Core\Config\SettingsManager;
    use XcVm\Core\Http\RequestManager;
    use XcVm\Public\Controllers\Admin\TableController;

    $case = $argv[1] ?? null;
    if ($case === null) {
        $checks = 0;
        foreach (['hosted-paths', 'hosted-table', 'native-table', 'api-table', 'denied-table'] as $scenario) {
            $process = proc_open([PHP_BINARY, __FILE__, $scenario], [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes);
            if (!is_resource($process)) throw new RuntimeException('FIXTURE_PROCESS');
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            if (proc_close($process) !== 0) throw new RuntimeException($scenario.': '.$stdout.' '.$stderr);
            $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
            if (empty($result['accepted'])) throw new RuntimeException('FIXTURE_RESULT');
            $checks += $result['checks'];
        }
        echo json_encode(['accepted'=>true, 'scenarios'=>5, 'checks'=>$checks, 'transport'=>'in-process real MAIN file policy', 'sparse_page_rpc_before'=>20, 'sparse_page_rpc_after'=>1], JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    if (!in_array($case, ['hosted-paths', 'hosted-table', 'native-table', 'api-table', 'denied-table'], true)) throw new RuntimeException('FIXTURE_CASE');
    $checks = 0;
    $check = static function (bool $ok, string $reason) use (&$checks): void {
        if (!$ok) throw new RuntimeException($reason);
        $checks++;
    };
    $root = sys_get_temp_dir().'/horus-table-epg-'.bin2hex(random_bytes(6));
    mkdir($root, 0700); mkdir($root.'/content', 0700); mkdir($root.'/content/epg', 0700); mkdir($root.'/private', 0700);
    file_put_contents($root.'/private/key', 'fixture-secret');
    $remove = static function (string $path) use (&$remove): void {
        if (is_link($path) || !is_dir($path)) { @unlink($path); return; }
        foreach (scandir($path) as $name) if ($name !== '.' && $name !== '..') $remove($path.'/'.$name);
        @rmdir($path);
    };
    register_shutdown_function(static function () use ($root, $remove): void { $remove($root); });
    if ($case !== 'native-table') define('HORUS_FULL_UI', true);
    define('EPG_PATH', $case === 'native-table' ? $root.'/content/epg/' : 'horus-main://content/epg/');
    Runtime::$files = new Files(['content'=>$root.'/content']);
    Filesystem::register();
    $method = new ReflectionMethod(TableController::class, 'streamEpgFiles');
    $call = static function (array $rows) use ($method): array { clearstatcache(); Runtime::$calls = []; return $method->invoke(null, $rows); };
    $count = static fn(string $operation): int => count(array_filter(Runtime::$calls, static fn(array $entry): bool => $entry[0] === $operation));

    if ($case === 'hosted-paths') {
        $check($call([]) === [] && Runtime::$calls === [], 'EMPTY_PAGE_NO_RPC');
        $emptyRows = array_map(static fn(int $id): array => ['id'=>$id], range(100,119));
        Runtime::$calls = [];
        foreach ($emptyRows as $row) $check(!file_exists(EPG_PATH.'stream_'.$row['id']), 'ORIGINAL_MISSING_FILE');
        $check($count('files.stat') === 20, 'ORIGINAL_SPARSE_PAGE_RPC');
        $check($call($emptyRows) === [] && $count('files.glob') === 1 && $count('files.stat') === 0, 'BATCHED_SPARSE_PAGE_RPC');
        $check(Runtime::$calls[0][1]['flags'] === GLOB_BRACE, 'BRACE_FLAGS_END_TO_END');
        $check($call([['id'=>100]]) === [] && Runtime::$calls[0][1]['path'] === EPG_PATH.'stream_100' && Runtime::$calls[0][1]['flags'] === 0, 'SINGLE_ID_LITERAL_PATTERN');
        $invalid = [['id'=>'../private/key'], ['id'=>'1,stream_9'], ['id'=>'{1,9}'], ['id'=>0], ['id'=>-1], ['id'=>'01'], ['id'=>'2147483648'], ['id'=>null], []];
        $check($call($invalid) === [] && Runtime::$calls === [], 'INVALID_IDS_NEVER_BECOME_PATHS');
        $chunkRows = array_map(static fn(int $id): array => ['id'=>(string)$id], range(1000,2000));
        $chunkRows[] = ['id'=>1000];
        $check($call($chunkRows) === [] && $count('files.glob') === 3 && $count('files.stat') === 0, 'BOUNDED_UNIQUE_CHUNKS');
        foreach (Runtime::$calls as [, $arguments]) $check(substr_count($arguments['path'], ',') <= 499, 'CHUNK_MAX_500');

        file_put_contents($root.'/content/epg/stream_1', 'epg');
        mkdir($root.'/content/epg/stream_4', 0700);
        symlink($root.'/content/epg/stream_1', $root.'/content/epg/stream_5');
        file_put_contents($root.'/content/epg/stream_99', 'not requested');
        $available = $call([['id'=>'1'], ['id'=>1], ['id'=>2], ['id'=>4], ['id'=>5]]);
        $check($available === [1=>true, 4=>true, 5=>true], 'EXISTENCE_INCLUDES_DIRECTORIES_AND_IN_ROOT_LINKS');
        $check($count('files.glob') === 1 && $count('files.stat') === 3, 'ONLY_MATCHED_FILES_ARE_STAT_ED');
        $check(!isset($available[99]), 'UNREQUESTED_FILE_NOT_LISTED');
        foreach (['horus-main://private/key', EPG_PATH.'../private/key', 'file:///etc/passwd', 'horus-main://content/epg/../../private/*'] as $path) {
            $denied = false;
            try { Runtime::$files->run('files.glob', ['path'=>$path, 'flags'=>GLOB_BRACE]); } catch (InvalidArgumentException) { $denied = true; }
            $check($denied, 'GLOB_PATH_POLICY_UNCHANGED');
        }
        foreach ([7=>$root.'/content/epg/missing', 8=>$root.'/private/key'] as $id=>$target) {
            symlink($target, $root.'/content/epg/stream_'.$id);
            $oldError = $newError = null;
            clearstatcache();
            try { file_exists(EPG_PATH.'stream_'.$id); } catch (InvalidArgumentException $error) { $oldError = $error->getMessage(); }
            try { $call([['id'=>$id]]); } catch (InvalidArgumentException $error) { $newError = $error->getMessage(); }
            $check($oldError === 'MAIN_DATA_PATH_DENIED' && $newError === $oldError, 'BROKEN_OR_PROTECTED_LINK_POLICY_UNCHANGED');
        }
        echo json_encode(['accepted'=>true, 'case'=>$case, 'checks'=>$checks], JSON_THROW_ON_ERROR)."\n";
        exit;
    }

    file_put_contents($root.'/content/epg/stream_1', 'epg');
    mkdir($root.'/content/epg/stream_4', 0700);
    $row = ['type'=>1, 'stream_icon'=>'', 'adaptive_link'=>null, 'title_sync'=>null, 'cchannel_rsources'=>'[]', 'stream_source'=>'[]', 'stream_display_name'=>'Fixture', 'tv_archive_duration'=>0, 'tv_archive_server_id'=>0, 'server_id'=>null, 'notes'=>'', 'direct_source'=>1, 'direct_proxy'=>0, 'pid'=>null, 'monitor_pid'=>null, 'stream_status'=>0, 'stream_started'=>null, 'stream_info'=>null, 'current_source'=>null, 'bitrate'=>null, 'progress_info'=>null, 'cc_info'=>null, 'on_demand'=>0, 'category_id'=>'[]', 'server_name'=>null, 'clients'=>0, 'epg_id'=>null, 'parent_id'=>null];
    $rows = [array_merge($row, ['id'=>1, 'channel_id'=>null]), array_merge($row, ['id'=>2, 'channel_id'=>'pending-channel']), array_merge($row, ['id'=>3, 'channel_id'=>null]), array_merge($row, ['id'=>4, 'channel_id'=>null])];
    $db = new class($rows) {
        public int $queries = 0;
        private array $result = [];
        public function __construct(private array $rows) {}
        public function query(string $query, mixed ...$arguments): void {
            $this->queries++;
            if (str_starts_with($query, 'SELECT COUNT(*) AS `count`')) $this->result = [['count'=>count($this->rows)]];
            elseif (str_starts_with($query, 'SELECT `streams`.`id`')) $this->result = $this->rows;
            elseif (str_contains($query, 'COUNT(`server_stream_id`)') || str_contains($query, 'FROM `streams_logs`')) $this->result = [];
            else throw new RuntimeException('UNEXPECTED_DATABASE_QUERY');
        }
        public function num_rows(): int { return count($this->result); }
        public function get_rows(): array { return $this->result; }
        public function get_row(): array { return $this->result[0]; }
    };
    $rSettings = ['streams_grouped'=>0, 'fails_per_time'=>86400, 'redis_handler'=>0, 'show_images'=>0, 'hide_failures'=>1];
    SettingsManager::set($rSettings); RequestManager::set(['order'=>[['column'=>2, 'dir'=>'asc']]]);
    $rServers = [];
    $rUserInfo = ['id'=>1, 'member_group_id'=>2];
    $rPermissions = ['is_admin'=>1, 'advanced'=>$case === 'denied-table' ? ['movies'] : ['streams']];
    $api = $case === 'api-table';
    Runtime::$calls = [];
    ob_start();
    register_shutdown_function(static function () use (&$checks, $check, $case, $api, $db, $count): void {
        $output = ob_get_clean();
        if ($case === 'denied-table') {
            $check($output === '' && $db->queries === 0 && Runtime::$calls === [], 'PERMISSIONS_DENIED_BEFORE_QUERY_OR_RPC');
        } else {
            $data = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
            $check(count($data['data']) === 4, 'TABLE_ROWS_PRESERVED');
            if ($api) {
                $check(Runtime::$calls === [] && !array_key_exists('stream_source', $data['data'][0]), 'API_NO_NEW_FILESYSTEM_WORK');
            } else {
                $check(array_column($data['data'], 'epg') === ['available', 'pending', 'none', 'available'], 'TABLE_EPG_SEMANTICS_WITH_OR_WITHOUT_CHANNEL_ID');
                $check($case === 'native-table' ? Runtime::$calls === [] : $count('files.glob') === 1 && $count('files.stat') === 2, 'NATIVE_BRANCH_UNCHANGED_OR_HOSTED_BATCHED');
            }
        }
        echo json_encode(['accepted'=>true, 'case'=>$case, 'checks'=>$checks], JSON_THROW_ON_ERROR)."\n";
    });
    $table = new ReflectionMethod(TableController::class, 'handleStreams');
    $table->invoke(new TableController(), ['recordsTotal'=>0, 'recordsFiltered'=>0, 'data'=>[]], 0, 20, $api);
    throw new RuntimeException('TABLE_HANDLER_DID_NOT_EXIT');
}
