<?php
declare(strict_types=1);

/** Runs after importer QA on the same disposable database, with real caches. */
$socket = (string) getenv('HORUS_CATALOG_TEST_SOCKET');
$database = (string) getenv('HORUS_CATALOG_TEST_DATABASE');
$directory = realpath(dirname($socket));
if ($database !== 'catalog_mirror_qa' || !$directory || dirname($directory) !== realpath(sys_get_temp_dir())
    || !preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D', basename($directory))
    || basename($socket) !== 'mysql.sock' || is_link($socket) || !file_exists($socket)) {
    throw new RuntimeException('DISPOSABLE_CATALOG_DATABASE_REQUIRED');
}
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
use XcVm\Core\Cache\FileCache;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Domain\External\Mirror\{Store, Importer, Client, TmdbArtwork, Engine, CacheInvalidator};

$cacheRoot = $directory . '/cache-fixture';
foreach (['cache', 'streams', 'series', 'config'] as $child) mkdir($cacheRoot . '/' . $child, 0700, true);
define('CACHE_TMP_PATH', $cacheRoot . '/cache/');
define('STREAMS_TMP_PATH', $cacheRoot . '/streams/');
define('SERIES_TMP_PATH', $cacheRoot . '/series/');
define('CONFIG_PATH', $cacheRoot . '/config/');
SettingsManager::set(['enable_cache' => 1]);
if (!function_exists('igbinary_serialize')) throw new RuntimeException('IGBINARY_REQUIRED_FOR_REAL_CACHE_QA');
$pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$reader = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$reader->exec('SET SESSION TRANSACTION READ ONLY');
final class CatalogCacheDatabase {
    public ?PDOStatement $result = null;
    public function __construct(private PDO $pdo) {}
    public function query(string $sql, mixed ...$parameters): bool {
        if (!preg_match('/^\s*SELECT\b/i', $sql)) throw new RuntimeException('CACHE_SQL_MUST_BE_READ_ONLY');
        $this->result = $this->pdo->prepare($sql);
        return $this->result->execute($parameters);
    }
}
$db = new CatalogCacheDatabase($reader);
$checks = 0;
function checkCache(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
    echo 'PASS ' . $label . PHP_EOL;
}
function cachedFile(string $path): array {
    if (!is_file($path)) throw new RuntimeException('Expected published cache file is absent');
    $value = igbinary_unserialize((string) file_get_contents($path));
    if (!is_array($value)) throw new RuntimeException('Expected an intact igbinary cache entry');
    return $value;
}
function protectedCacheRows(PDO $pdo): array {
    $out = [];
    foreach (['users', 'lines', 'settings', 'servers', 'streams_servers', 'signals', 'queue'] as $table) {
        $out[$table] = hash('sha256', serialize($pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC)));
    }
    return $out;
}
$pdo->exec("INSERT INTO streams(id,type,stream_display_name,stream_source,category_id,`order`) VALUES(899999,1,'Second unrelated channel','[]','[]',11)");
$protected = protectedCacheRows($pdo);
$unrelated = [];
foreach ([899999, 900001] as $id) $unrelated[$id] = $pdo->query('SELECT * FROM streams WHERE id=' . $id)->fetch(PDO::FETCH_ASSOC);
$cache = new FileCache(CACHE_TMP_PATH);
$cache->set('bouquets', [900001 => ['id' => 900001, 'streams' => [900001], 'channels' => [900001], 'series' => [900001]]]);
$cache->set('bouquet_map', [900001 => [900001]]);
$cache->set('channel_order', [899999, 900001]);
$cache->set('series_order', [900001]);
file_put_contents(STREAMS_TMP_PATH . 'stream_900001', 'UNRELATED_STREAM_CACHE_SENTINEL');
file_put_contents(SERIES_TMP_PATH . 'series_900001', 'UNRELATED_SERIES_CACHE_SENTINEL');
file_put_contents(CACHE_TMP_PATH . 'unrelated_cache', 'UNRELATED_GENERIC_CACHE_SENTINEL');

$stateDirectory = $directory . '/mirror-real-cache-state';
$store = new Store($stateDirectory);
$source = $store->save(['name' => 'Cache QA mirror', 'url' => 'https://fixture.example', 'username' => 'CACHE_QA_USER', 'password' => 'CACHE_QA_PRIVATE', 'refresh_minutes' => 0]);
$sourceId = $source['id'];$uuid = $store->source($sourceId)['uuid'];
$marker = 'https://source-cache-art-sentinel.invalid/image.jpg';
$catalog = [
    'get_live_categories' => [['category_id' => '9', 'category_name' => 'Cache live']],
    'get_vod_categories' => [['category_id' => '9', 'category_name' => 'Cache movies']],
    'get_series_categories' => [['category_id' => '9', 'category_name' => 'Cache series']],
    'get_live_streams' => [
        ['stream_id' => '8', 'name' => 'Zulu cache live', 'category_id' => '9', 'stream_icon' => $marker],
        ['stream_id' => '2', 'name' => 'Alpha cache live', 'category_id' => '9', 'stream_icon' => $marker],
    ],
    'get_vod_streams' => [['stream_id' => '8', 'name' => 'Cache Movie', 'year' => 2020, 'tmdb_id' => 88, 'category_id' => '9', 'stream_icon' => $marker]],
    'get_series' => [['series_id' => '9', 'name' => 'Cache Show', 'year' => 2021, 'tmdb_id' => 99, 'category_id' => '9', 'cover' => $marker]],
];
$episodes = [2 => [
    ['id' => '22', 'title' => 'Cache S2E2', 'episode_num' => 2, 'info' => ['movie_image' => $marker]],
    ['id' => '21', 'title' => 'Cache S2E1', 'episode_num' => 1, 'cover' => $marker],
], 1 => [['id' => '11', 'title' => 'Cache S1E1', 'episode_num' => 1, 'cover' => $marker]]];
$tmdb = [
    '/movie/88' => ['id' => 88, 'title' => 'Cache Movie', 'release_date' => '2020-01-01', 'poster_path' => '/cacheMovie.jpg', 'backdrop_path' => '/cacheMovieBack.jpg'],
    '/tv/99' => ['id' => 99, 'name' => 'Cache Show', 'first_air_date' => '2021-01-01', 'poster_path' => '/cacheShow.jpg', 'backdrop_path' => '/cacheShowBack.jpg'],
    '/tv/99/season/2' => ['season_number' => 2, 'episodes' => [
        ['id' => 9921, 'episode_number' => 1, 'season_number' => 2, 'still_path' => '/cacheE21.jpg'],
        ['id' => 9922, 'episode_number' => 2, 'season_number' => 2, 'still_path' => '/cacheE22.jpg'],
    ]],
    '/tv/99/season/1' => ['season_number' => 1, 'episodes' => [
        ['id' => 9911, 'episode_number' => 1, 'season_number' => 1, 'still_path' => '/cacheE11.jpg'],
    ]],
];
$target = static function (string $kind, string $id) use ($pdo, $uuid): int {
    $query = $pdo->prepare('SELECT target_id FROM catalog_mirror_items WHERE source_uuid=? AND kind=? AND external_id=?');
    $query->execute([$uuid, $kind, $id]);$value = $query->fetchColumn();
    if (!$value) throw new RuntimeException('Expected mirror fixture mapping');
    return (int) $value;
};
$clients = static function (array $credentials) use (&$catalog, &$episodes): Client {
    return new Client($credentials, static function (string $action) use (&$catalog, &$episodes): array {
        if ($action === '') return ['user_info' => ['auth' => 1, 'status' => 'Active', 'allowed_output_formats' => ['ts']]];
        if ($action === 'get_series_info') return ['episodes' => $episodes];
        return $catalog[$action];
    });
};
$preArtVerified = false;
$artworks = static function () use (&$tmdb, &$preArtVerified, $target): TmdbArtwork {
    if (!$preArtVerified) {
        $bouquet = $target('bouquet', '1');
        foreach ([['live', '8'], ['live', '2'], ['movie', '8'], ['episode', '22'], ['episode', '21'], ['episode', '11']] as [$kind, $external]) {
            $entry = cachedFile(STREAMS_TMP_PATH . 'stream_' . $target($kind, $external));
            if (!in_array($bouquet, array_map('intval', $entry['bouquets']), true)) throw new RuntimeException('Catalog cache was not ready before TMDB enrichment');
        }
        $preArtVerified = true;
        checkCache(true, 'Initial stream caches have their newly created bouquet before artwork begins');
    }
    return new TmdbArtwork(static fn(string $path): ?array => $tmdb[$path] ?? null, ['tmdb_api_key' => 'CACHE_FIXTURE_TMDB_KEY']);
};
$currentJob = '';
$fault = false;
$faultPath = null;
$notify = static function (array $ids, ?int $bouquet, array $series = []) use ($reader, $db, $store, &$currentJob, &$fault, &$faultPath): void {
    if ($fault && $ids && in_array($store->rawJob($currentJob)['phase'], ['catalog_cache', 'final_cache'], true)) {
        $fault = false;$faultPath = STREAMS_TMP_PATH . 'stream_' . (int) $ids[0];
        if (is_file($faultPath)) unlink($faultPath);
        mkdir($faultPath, 0700);
    }
    CacheInvalidator::refresh($reader, $db, $ids, $bouquet, $series);
};
$drain = static function (string $jobId, bool $allowFailure = false) use ($stateDirectory, $pdo, $clients, $artworks, $notify, &$currentJob): array {
    $currentJob = $jobId;
    for ($tick = 0; $tick < 120; $tick++) {
        $fresh = new Store($stateDirectory);
        (new Engine($fresh, $pdo, $clients, $artworks, $notify, static fn(): bool => false))->work(1.0, 2);
        $job = $fresh->publicJob($fresh->rawJob($jobId));
        if ($job['state'] === 'awaiting_approval') {
            $review = $fresh->categoryReview($jobId);
            $fresh->approveCategories($jobId, [], true, $review['token'], $pdo);
            continue; // Fixture administrator deliberately approves these source names.
        }
        if ($job['state'] === 'failed' && !$allowFailure) throw new RuntimeException('Real cache fixture failed: ' . $job['error']);
        if (in_array($job['state'], ['succeeded', 'failed'], true)) return $job;
    }
    throw new RuntimeException('Real cache fixture checkpoints did not finish');
};

$plan = $drain($store->queue($sourceId, 'preview')['id']);
$job = $drain($store->queue($sourceId, 'import', $plan['plan']['token'])['id']);
checkCache($job['state'] === 'succeeded' && $preArtVerified, 'An import succeeds only after real catalog, artwork and final-cache phases');
$bouquet = $target('bouquet', '1');$live = $target('live', '8');$otherLive = $target('live', '2');$movie = $target('movie', '8');$show = $target('series', '9');
$e22 = $target('episode', '22');$e21 = $target('episode', '21');$e11 = $target('episode', '11');
$bouquets = $cache->get('bouquets');$map = $cache->get('bouquet_map');
checkCache($bouquets[$bouquet]['channels'] === [$live, $otherLive] && $bouquets[$bouquet]['movies'] === [$movie] && $bouquets[$bouquet]['series'] === [$show], 'Actual bouquet cache contains the new source membership and original ordering');
checkCache(in_array($bouquet, array_map('intval', $map[$live]), true) && in_array($bouquet, array_map('intval', $map[$e22]), true), 'Whole-map cache links both live channels and series episodes to the imported bouquet');
checkCache(in_array($bouquet, array_map('intval', BouquetService::getMapEntry($live)), true), 'The normal sharded bouquet reader can authorize the imported channel');
$movieCache = cachedFile(STREAMS_TMP_PATH . 'stream_' . $movie);
checkCache($movieCache['info']['stream_icon'] === 'https://image.tmdb.org/t/p/w500/cacheMovie.jpg'
    && json_decode($movieCache['info']['movie_properties'], true)['movie_image'] === 'https://image.tmdb.org/t/p/w500/cacheMovie.jpg', 'Actual stream cache publishes TMDB movie art after enrichment');
$liveCache = cachedFile(STREAMS_TMP_PATH . 'stream_' . $live);
checkCache($liveCache['info']['stream_icon'] === '' && $liveCache['servers'] === [], 'Cached live channels stay logo-free DirectSource entries without producer runtimes');
$episodeCache = cachedFile(STREAMS_TMP_PATH . 'stream_' . $e22);
checkCache($episodeCache['info']['stream_icon'] === 'https://image.tmdb.org/t/p/w780/cacheE22.jpg', 'Episode stream cache contains the matching TMDB still after enrichment');
$seriesCache = cachedFile(SERIES_TMP_PATH . 'series_' . $show);
checkCache($seriesCache['cover'] === 'https://image.tmdb.org/t/p/w500/cacheShow.jpg', 'Series cover cache is refreshed with TMDB artwork');
$episodesCache = cachedFile(SERIES_TMP_PATH . 'episodes_' . $show);
checkCache(array_keys($episodesCache) === [2, 1] && array_column($episodesCache[2], 'stream_id') === [$e22, $e21] && array_column($episodesCache[1], 'stream_id') === [$e11], 'Actual episode cache preserves source season and episode order after numeric SQL sorting');
$seriesMap = cachedFile(SERIES_TMP_PATH . 'series_map');$seriesCategories = cachedFile(SERIES_TMP_PATH . 'series_categories');
checkCache((int) $seriesMap[$e22] === $show && $seriesCategories[$show] === [$target('category_series', '9')], 'Global series lookup caches include the new episode and category mappings');
$oldOrder = array_values(array_intersect($cache->get('channel_order'), [899999, 900001]));
checkCache($oldOrder === [899999, 900001], 'Publishing source ordering preserves unrelated pre-existing channel order');
checkCache(file_get_contents(STREAMS_TMP_PATH . 'stream_900001') === 'UNRELATED_STREAM_CACHE_SENTINEL'
    && file_get_contents(SERIES_TMP_PATH . 'series_900001') === 'UNRELATED_SERIES_CACHE_SENTINEL'
    && file_get_contents(CACHE_TMP_PATH . 'unrelated_cache') === 'UNRELATED_GENERIC_CACHE_SENTINEL', 'Owned cache refresh leaves unrelated stream, series and generic files untouched');

checkCache((bool) $reader->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY), 'Catalog publication restores the normal buffered MySQL connection');
$reader->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
CacheInvalidator::refresh($reader, $db, [], $bouquet);
checkCache(!$reader->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY), 'Catalog publication also preserves a caller that already uses unbuffered reads');
$reader->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
$priorMapHash = hash_file('sha256', CACHE_TMP_PATH . 'bouquet_map');
$pdo->exec('RENAME TABLE bouquets TO cache_fixture_hidden_bouquets');
$readFailed = false;
try { CacheInvalidator::refresh($reader, $db, [], $bouquet); }
catch (PDOException) { $readFailed = true; }
finally { $pdo->exec('RENAME TABLE cache_fixture_hidden_bouquets TO bouquets'); }
checkCache($readFailed && $reader->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)
    && hash_file('sha256', CACHE_TMP_PATH . 'bouquet_map') === $priorMapHash,
    'A failed catalog read restores the connection and keeps the previously published map intact');

// A stable incremental sync correctly performs no publication. Change one
// source-owned field before simulating a real atomic-rename failure in its
// durable publication pass; the next job must recover the pending intent.
$catalog['get_live_streams'][0]['epg_channel_id'] = 'cache.repaired.epg';
$fault = true;
$failed = $drain($store->queue($sourceId, 'sync')['id'], true);
checkCache($failed['state'] === 'failed' && in_array($failed['phase'], ['catalog_cache', 'final_cache'], true) && $failed['error'] === 'MIRROR_CACHE_FAILED', 'A real cache publication failure cannot mark the import successful');
if (!$faultPath || !is_dir($faultPath) || dirname($faultPath) !== rtrim(STREAMS_TMP_PATH, '/')) throw new RuntimeException('Expected isolated cache fault directory');
rmdir($faultPath);
$retry = $drain($store->queue($sourceId, 'sync')['id']);
checkCache($retry['state'] === 'succeeded' && is_file($faultPath), 'A later sync repairs an interrupted cache publication before reporting success');
$repairedCache = cachedFile($faultPath);
checkCache($repairedCache['info']['channel_id'] === 'cache.repaired.epg'
    && (new Importer($pdo, $uuid, $failed['id']))->pendingChanges() === [], 'A new job publishes its predecessor committed change and acknowledges the recovered intent');
$mappingCount = (int) $pdo->query('SELECT COUNT(*) FROM catalog_mirror_items WHERE source_uuid=' . $pdo->quote($uuid))->fetchColumn();
checkCache($mappingCount === 11, 'Cache-failure recovery reuses every target and ownership mapping');

$catalog['get_live_streams'] = array_reverse($catalog['get_live_streams']);
$episodes = [1 => $episodes[1], 2 => array_reverse($episodes[2])];
$updated = $drain($store->queue($sourceId, 'sync')['id']);
$freshBouquets = $cache->get('bouquets');$episodesCache = cachedFile(SERIES_TMP_PATH . 'episodes_' . $show);
checkCache($updated['state'] === 'succeeded' && $freshBouquets[$bouquet]['channels'] === [$otherLive, $live]
    && array_keys($episodesCache) === [1, 2] && array_column($episodesCache[2], 'stream_id') === [$e21, $e22], 'A subsequent sync refreshes real bouquet and episode caches to the new source order');
checkCache(array_values(array_intersect($cache->get('channel_order'), [899999, 900001])) === [899999, 900001], 'Source reordering still preserves unrelated cached channel order');

// Transport backoff must not commit an empty replacement image, a new artwork
// fingerprint, or an advanced offset for the deferred movie. Fresh workers
// honor the SQLite checkpoint without constructing another HTTP request.
foreach (['TMDB_RATE_LIMIT', 'TMDB_UNAVAILABLE', 'TMDB_INVALID_RESPONSE', 'TMDB_REQUEST_FAILED', 'TMDB_AUTH'] as $transportFailure) {
    $pdo->exec('UPDATE catalog_mirror_items SET artwork_hash="" WHERE source_uuid=' . $pdo->quote($uuid) . ' AND kind="movie" AND external_id="8"');
    $artBefore = $pdo->query('SELECT artwork_hash,artwork_state,artwork_at FROM catalog_mirror_items WHERE source_uuid=' . $pdo->quote($uuid) . ' AND kind="movie" AND external_id="8"')->fetch(PDO::FETCH_ASSOC);
    $imageBefore = $pdo->query('SELECT stream_icon,movie_properties FROM streams WHERE id=' . $movie)->fetch(PDO::FETCH_ASSOC);
    $attempts = 0;$failing = true;
    $retryArtworks = static function () use (&$attempts, &$failing, &$tmdb, $transportFailure): TmdbArtwork {
        return new TmdbArtwork(static function (string $path) use (&$attempts, &$failing, &$tmdb, $transportFailure): ?array {
            $attempts++;if ($failing) throw new RuntimeException($transportFailure);return $tmdb[$path] ?? null;
        }, ['tmdb_api_key' => 'RETRY_FIXTURE_KEY']);
    };
    $queued = $store->queue($sourceId, 'sync');$retryJobId = $queued['id'];
    $tickRetry = static function () use ($stateDirectory, $pdo, $clients, $retryArtworks, $notify): array {
        $fresh = new Store($stateDirectory);return (new Engine($fresh, $pdo, $clients, $retryArtworks, $notify, static fn(): bool => false))->work(1.0, 2);
    };
    for ($tick = 0; $tick < 120; $tick++) {
        $result = $tickRetry();$raw = $store->rawJob($retryJobId);
        if (isset($result['deferred_until']) || $raw['state'] === 'failed') break;
    }
    $cursor = json_decode($raw['cursor'], true);
    checkCache($attempts === 1 && $cursor['kind'] === 1 && $cursor['offset'] === 0
        && $pdo->query('SELECT artwork_hash,artwork_state,artwork_at FROM catalog_mirror_items WHERE source_uuid=' . $pdo->quote($uuid) . ' AND kind="movie" AND external_id="8"')->fetch(PDO::FETCH_ASSOC) === $artBefore
        && $pdo->query('SELECT stream_icon,movie_properties FROM streams WHERE id=' . $movie)->fetch(PDO::FETCH_ASSOC) === $imageBefore,
        'A ' . $transportFailure . ' preserves the same movie offset, old artwork and fingerprint');
    if ($transportFailure === 'TMDB_AUTH') {
        checkCache($raw['state'] === 'failed' && $raw['error'] === 'MIRROR_TMDB_AUTH' && !isset($cursor['artwork_retry_at']), 'Invalid TMDB credentials stop with an explicit operator error instead of an endless deferred loop');
        $failing = false;$retryJobId = $store->queue($sourceId, 'sync')['id'];
    } else {
        checkCache($raw['state'] === 'running' && $cursor['artwork_retry_at'] >= time() + 29 && $result['deferred_until'] === $cursor['artwork_retry_at'], 'A transient artwork error persists its bounded retry timestamp');
        $waiting = $tickRetry();
        checkCache($attempts === 1 && $waiting['deferred_until'] === $cursor['artwork_retry_at'] && $store->rawJob($retryJobId)['cursor'] === $raw['cursor'], 'A fresh worker before the retry time performs no HTTP request or cursor advance');
        $cursor['artwork_retry_at'] = time() - 1;$store->change($retryJobId, ['cursor' => $cursor]);$failing = false;
    }
    for ($tick = 0; $tick < 120; $tick++) {$tickRetry();$raw = $store->rawJob($retryJobId);if (in_array($raw['state'], ['succeeded', 'failed'], true)) break;}
    checkCache($raw['state'] === 'succeeded' && $attempts >= 2 && $pdo->query('SELECT artwork_state FROM catalog_mirror_items WHERE source_uuid=' . $pdo->quote($uuid) . ' AND kind="movie" AND external_id="8"')->fetchColumn() === 'matched', 'A repaired TMDB transport resumes and successfully publishes the deferred artwork');
}
foreach ($unrelated as $id => $row) checkCache($pdo->query('SELECT * FROM streams WHERE id=' . $id)->fetch(PDO::FETCH_ASSOC) === $row, 'Cache publication never rewrites unrelated channel ' . $id);
checkCache(protectedCacheRows($pdo) === $protected, 'Cache-enabled jobs leave users, services, settings and task tables unchanged');
echo json_encode(['real_cache_checks' => $checks, 'private_socket_only' => true, 'cache_enabled' => true,
    'production_touched' => false]) . PHP_EOL;
