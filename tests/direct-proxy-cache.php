<?php
declare(strict_types=1);

namespace XcVm\Core\Config {
    final class SettingsManager {
        public static bool $cache = true;
        public static function get($name) { return self::$cache; }
    }
}
namespace XcVm\Core\Cache {
    final class FileCache {
        public static bool $fail = false;
        public static function writeAtomic($path, $bytes): bool {
            return !self::$fail && \XcVm\Core\Util\AtomicFile::write($path, $bytes, 0644);
        }
    }
}
namespace XcVm\Domain\Bouquet {
    final class BouquetService {
        public static $bouquets = [7];
        public static function getMapEntry($id) { return self::$bouquets; }
    }
}
namespace {
    require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
    use XcVm\Core\Cache\FileCache;
    use XcVm\Core\Config\SettingsManager;
    use XcVm\Domain\Bouquet\BouquetService;
    use XcVm\Domain\Stream\DirectProxyConfig;
    if (!function_exists('igbinary_serialize')) throw new RuntimeException('IGBINARY_TEST_RUNTIME_REQUIRED');
    $directory = sys_get_temp_dir() . '/direct-proxy-cache-' . bin2hex(random_bytes(8)) . '/';
    mkdir($directory, 0700);
    define('STREAMS_TMP_PATH', $directory);
    $checks = 0;
    function proxyCacheCheck(bool $condition, string $message): void {
        global $checks;
        if (!$condition) throw new RuntimeException($message);
        $checks++;
    }
    $db = new class {
        public $result;
        public array $queries = [];
        public array $rows = [['id' => 5, 'direct_source' => 1, 'direct_proxy' => 1, 'stream_source' => '["https://fixture.invalid/a.mp4"]']];
        public array $servers = [['stream_id' => 5, 'server_id' => 2, 'parent_id' => null]];
        public function query($sql): bool {
            $this->queries[] = $sql;
            if (!str_starts_with($sql, 'SELECT ')) throw new RuntimeException('CACHE_REFRESH_MUST_NOT_WRITE_SQL');
            $rows = str_contains($sql, 'FROM `streams_servers`') ? $this->servers : $this->rows;
            $this->result = new class($rows) {
                public function __construct(private array $rows) {}
                public function rowCount(): int { return count($this->rows); }
                public function fetchAll($mode): array { return $this->rows; }
            };
            return true;
        }
    };
    $seed = static function() use ($directory): void { file_put_contents($directory . 'stream_5', igbinary_serialize(['info' => ['direct_source' => 1, 'direct_proxy' => 0]])); };
    file_put_contents($directory . 'stream_6', 'unrelated-cache');
    try {
        $seed();
        proxyCacheCheck(DirectProxyConfig::refresh($db, 5), 'A protected save publishes the real per-stream cache immediately');
        $entry = igbinary_unserialize(file_get_contents($directory . 'stream_5'));
        proxyCacheCheck($entry['info']['direct_proxy'] === 1 && $entry['servers'][2]['stream_id'] === 5 && $entry['bouquets'] === [7], 'The cache contains the saved policy, assigned relay server and existing bouquets');
        foreach (['missing-row', 'wrong-row', 'missing-relay', 'bad-bouquets', 'write-failure'] as $failure) {
            $seed(); $db->rows[0]['id'] = 5; $db->servers = [['stream_id' => 5, 'server_id' => 2]]; BouquetService::$bouquets = [7]; FileCache::$fail = false;
            if ($failure === 'missing-row') $db->rows = [];
            if ($failure === 'wrong-row') $db->rows[0]['id'] = 9;
            if ($failure === 'missing-relay') $db->servers = [];
            if ($failure === 'bad-bouquets') BouquetService::$bouquets = null;
            if ($failure === 'write-failure') FileCache::$fail = true;
            proxyCacheCheck(!DirectProxyConfig::refresh($db, 5), 'Cache refresh reports ' . $failure . ' rather than claiming protection is active');
            proxyCacheCheck(!file_exists($directory . 'stream_5') && file_get_contents($directory . 'stream_6') === 'unrelated-cache', 'A failed refresh removes only the stale unprotected entry: ' . $failure);
            $db->rows = [['id' => 5, 'direct_source' => 1, 'direct_proxy' => 1]];
        }
        FileCache::$fail = false; BouquetService::$bouquets = [7]; $db->servers = []; $db->rows[0]['direct_proxy'] = 0;
        proxyCacheCheck(DirectProxyConfig::refresh($db, 5) && igbinary_unserialize(file_get_contents($directory . 'stream_5'))['info']['direct_proxy'] === 0, 'Turning protection off also replaces its previous protected cache entry');
        $seed(); SettingsManager::$cache = false; $before = count($db->queries);
        proxyCacheCheck(DirectProxyConfig::refresh($db, 5) && !file_exists($directory . 'stream_5') && count($db->queries) === $before, 'With cache disabled, old playback policy is removed without a SQL read');
        proxyCacheCheck(!DirectProxyConfig::refresh($db, 0) && file_get_contents($directory . 'stream_6') === 'unrelated-cache', 'Invalid content IDs cannot refresh or remove unrelated entries');
        echo 'PASS: ' . $checks . " immediate proxy-policy cache publication and stale-redirect failure checks\n";
    } finally {
        foreach (glob($directory . '*') ?: [] as $path) if (is_file($path)) unlink($path);
        rmdir($directory);
    }
}
