<?php
declare(strict_types=1);

namespace XcVm\Core\Config {
    final class SettingsManager {
        public static array $settings = ['channel_number_type' => 'manual'];
        public static function get(string $name): mixed { return self::$settings[$name] ?? null; }
    }
}
namespace XcVm\Domain\Bouquet {
    final class ResellerBouquetPolicy {
        public static array $calls = [];
        public static function hasCustomOrder(mixed $user): bool { return is_array($user) && ($user['custom_order'] ?? false) === true; }
        public static function ids(mixed $value): array { return json_decode((string) $value, true, 8, JSON_THROW_ON_ERROR); }
        public static function order(array $ids, array $preferred): array {
            self::$calls[] = [$ids, $preferred];
            $result = [];
            foreach (array_merge($preferred, $ids) as $id) if (in_array($id, $ids, true) && !in_array($id, $result, true)) $result[] = $id;
            return $result;
        }
    }
    final class BouquetService {
        public static function getAll(): array { return [9 => ['streams' => [3, 1, 999], 'series' => [2, 3, 999]], 8 => ['streams' => [2], 'series' => [1]]]; }
    }
}
namespace {
    require dirname(__DIR__).'/panel/src/Domain/Stream/StreamSorter.php';
    use XcVm\Core\Config\SettingsManager;
    use XcVm\Domain\Bouquet\ResellerBouquetPolicy;
    use XcVm\Domain\Stream\StreamSorter;

    if (!function_exists('igbinary_serialize')) { function igbinary_serialize(mixed $value): string { return serialize($value); } }
    if (!function_exists('igbinary_unserialize')) { function igbinary_unserialize(string $value): mixed { return unserialize($value); } }
    $checks = 0;
    function check(bool $ok, string $label): void {
        global $checks;
        if (!$ok) throw new RuntimeException('TREND_STREAM_ORDER: '.$label);
        $checks++;
        echo 'PASS '.$label.PHP_EOL;
    }
    $directory = sys_get_temp_dir().'/trend-stream-order-'.bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) throw new RuntimeException('DISPOSABLE_CACHE_UNAVAILABLE');
    define('CACHE_TMP_PATH', $directory.'/');
    $cleanup = static function () use ($directory): void {
        if (!is_dir($directory)) return;
        if (dirname($directory) !== sys_get_temp_dir() || !str_starts_with(basename($directory), 'trend-stream-order-')) throw new RuntimeException('UNEXPECTED_FIXTURE_PATH');
        foreach (['channel_order', 'series_order'] as $name) if (is_file($directory.'/'.$name)) unlink($directory.'/'.$name);
        rmdir($directory);
    };
    register_shutdown_function($cleanup);
    try {
        foreach (['sortChannels' => 'channel_order', 'sortSeries' => 'series_order'] as $method => $cache) {
            $sort = static fn(array $ids, mixed $user = null): array => StreamSorter::$method($ids, $user);
            check($sort([10, 20, 30]) === [10, 20, 30], $method.' without a cache preserves admitted IDs');
            $cases = [
                [[30, 999, 10, 20], [10, 20, 30], [30, 10, 20], 'a complete cache applies its order and cannot add unauthorized IDs'],
                [[30, 999, 10], [10, 20, 30, 40], [30, 10, 20, 40], 'a partial cache appends every newly admitted ID in original order'],
                [[888, 999], [10, 20, 30], [10, 20, 30], 'an unrelated stale cache returns IDs rather than array_flip indexes'],
                [[], [10, 20, 30], [10, 20, 30], 'an empty cache preserves the original IDs'],
                [false, [10, 20, 30], [10, 20, 30], 'a non-array cache preserves the original IDs'],
                [[30, 10, 30, 999], [10, 20, 10, 30, 20, 40], [30, 10, 20, 40], 'matching cache order and missing IDs each appear only once'],
                [[888], [10, 20, 10], [10, 20, 10], 'no matching cached position preserves existing duplicate semantics'],
                [[40, 30, 20, 10], [10, '20', 30, '40'], ['40', 30, '20', 10], 'reordering preserves the original ID value types'],
                [[888], [5 => 10, 9 => '20', 11 => 30], [5 => 10, 9 => '20', 11 => 30], 'no overlap preserves a keyed input shape'],
                [[30], [5 => 10, 9 => '20', 11 => 30], [30, 10, '20'], 'actual reordering produces an ID list without losing keyed input values'],
                [[30, 10, 20], [], [], 'an empty admitted list cannot gain rights from cached positions'],
            ];
            foreach ($cases as [$order, $ids, $expected, $label]) {
                file_put_contents(CACHE_TMP_PATH.$cache, igbinary_serialize($order));
                check($sort($ids) === $expected, $method.' '.$label);
            }
            file_put_contents(CACHE_TMP_PATH.$cache, igbinary_serialize([3, 1, 2]));
            $customer = ['custom_order' => true, 'bouquet' => '[9,8]'];
            $expected = $method === 'sortChannels' ? [3, 1, 2] : [2, 3, 1];
            check($sort([1, 2, 3], $customer) === $expected, $method.' retains the custom bouquet policy before consulting the cache');
            check(count(ResellerBouquetPolicy::$calls) === ($method === 'sortChannels' ? 1 : 2), $method.' invokes the existing bouquet-order policy exactly once');
        }
        SettingsManager::$settings['channel_number_type'] = 'bouquet';
        check(StreamSorter::sortChannels([10, 20, 30]) === [10, 20, 30], 'Bouquet channel numbering keeps its existing cache bypass');
        check(count(glob($directory.'/*') ?: []) === 2, 'All cache fixtures stay in the disposable local directory');
    } finally { $cleanup(); }
    echo json_encode(['trend_stream_order_passed' => true, 'checks' => $checks, 'production_contacted' => false], JSON_THROW_ON_ERROR).PHP_EOL;
}
