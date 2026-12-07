<?php
declare(strict_types=1);

/** Real MySQL writes are allowed only inside the driver's disposable socket. */
$socket = (string) getenv('HORUS_CATALOG_TEST_SOCKET');
$database = (string) getenv('HORUS_CATALOG_TEST_DATABASE');
$directory = realpath(dirname($socket));
$temporaryRoot = realpath(sys_get_temp_dir());
if ($database !== 'catalog_mirror_qa' || !$directory || dirname($directory) !== $temporaryRoot
    || !preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D', basename($directory))
    || basename($socket) !== 'mysql.sock' || is_link($socket) || !file_exists($socket)) {
    throw new RuntimeException('DISPOSABLE_CATALOG_DATABASE_REQUIRED');
}
foreach (['NameRules', 'Selection', 'Normalizer', 'Client', 'Store', 'Importer', 'TmdbArtwork', 'Engine'] as $file) {
    require dirname(__DIR__) . '/panel/src/Domain/External/Mirror/' . $file . '.php';
}
use XcVm\Domain\External\Mirror\{Client, Store, Importer, TmdbArtwork, Engine, Normalizer};
$pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$checks = 0;
function check(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
    echo 'PASS ' . $label . PHP_EOL;
}
function rows(PDO $pdo, string $table): array { return $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC); }
function digest(PDO $pdo, string $table): string { return hash('sha256', serialize(rows($pdo, $table))); }
function counts(PDO $pdo): array {
    $out = [];
    foreach (['streams', 'streams_categories', 'streams_series', 'streams_episodes', 'bouquets', 'catalog_mirror_items'] as $table) {
        $out[$table] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }
    return $out;
}

$stateDirectory = $directory . '/mirror-state';
$store = new Store($stateDirectory);
$password = 'Private?Source/Pass#Test';
$source = $store->save(['name' => 'AZIPTV Mirror', 'url' => 'https://fixture.example',
    'username' => 'SOURCE_USER_TEST', 'password' => $password, 'refresh_minutes' => 0]);
$sourceId = $source['id'];
$sourceUuid = $store->source($sourceId)['uuid'];
$sourceArt = 'https://source-art-sentinel.invalid/private-picture.jpg';
$catalog = [
    'get_live_categories' => [
        ['category_id' => '9', 'category_name' => 'Zulu Live', 'parent_id' => '2'],
        ['category_id' => '2', 'category_name' => 'Alpha Live'],
    ],
    'get_vod_categories' => [
        ['category_id' => '9', 'category_name' => 'Zulu Movies'],
        ['category_id' => '1', 'category_name' => 'Alpha Movies'],
    ],
    'get_series_categories' => [
        ['category_id' => '9', 'category_name' => 'Zulu Series'],
        ['category_id' => '3', 'category_name' => 'Alpha Series'],
    ],
    'get_live_streams' => [
        ['stream_id' => '91', 'name' => 'Zulu News', 'category_id' => '9', 'num' => 900, 'stream_icon' => $sourceArt, 'epg_channel_id' => 'news.zulu'],
        ['stream_id' => '22', 'name' => 'Alpha News', 'category_id' => '2', 'num' => 1, 'stream_icon' => $sourceArt],
    ],
    'get_vod_streams' => [
        ['stream_id' => '91', 'name' => 'Zulu Movie', 'year' => 2020, 'tmdb_id' => 410, 'category_id' => '9', 'container_extension' => 'mkv', 'stream_icon' => $sourceArt, 'movie_image' => $sourceArt],
        ['stream_id' => '11', 'name' => 'Alpha Movie', 'year' => 2021, 'tmdb_id' => 420, 'category_id' => '1', 'container_extension' => 'mp4', 'stream_icon' => $sourceArt],
    ],
    'get_series' => [
        ['series_id' => '73', 'name' => 'Zulu Show', 'year' => 2022, 'tmdb_id' => 510, 'category_id' => '9', 'cover' => $sourceArt, 'backdrop_path' => [$sourceArt]],
        ['series_id' => '31', 'name' => 'Alpha Show', 'year' => 2023, 'tmdb_id' => 520, 'category_id' => '3', 'cover' => $sourceArt],
    ],
];
$seriesInfo = [
    '73' => ['cover' => $sourceArt, 'episodes' => [
        2 => [
            ['id' => '91', 'title' => 'Source Zulu S2E2', 'episode_num' => 2, 'container_extension' => 'mkv', 'info' => ['movie_image' => $sourceArt]],
            ['id' => '7301', 'title' => 'Source Zulu S2E1', 'episode_num' => 1, 'cover' => $sourceArt],
        ],
        1 => [['id' => '7311', 'title' => 'Source Zulu S1E1', 'episode_num' => 1, 'stream_icon' => $sourceArt]],
    ]],
    '31' => ['episodes' => [0 => [['id' => '3101', 'title' => 'Source Alpha Special', 'episode_num' => 1, 'cover' => $sourceArt]]]],
];
$tmdb = [];
foreach ([410 => ['Zulu Movie', 2020], 420 => ['Alpha Movie', 2021], 430 => ['New Movie', 2023]] as $id => [$title, $year]) {
    $tmdb['/movie/' . $id] = ['id' => $id, 'title' => $title, 'release_date' => $year . '-01-01',
        'poster_path' => '/movie' . $id . '.jpg', 'backdrop_path' => '/backdrop' . $id . '.jpg'];
}
foreach ([510 => ['Zulu Show', 2022], 520 => ['Alpha Show', 2023]] as $id => [$name, $year]) {
    $tmdb['/tv/' . $id] = ['id' => $id, 'name' => $name, 'first_air_date' => $year . '-01-01',
        'poster_path' => '/series' . $id . '.jpg', 'backdrop_path' => '/seriesBack' . $id . '.jpg'];
}
$tmdb['/tv/510/season/2'] = ['season_number' => 2, 'episodes' => [
    ['id' => 51021, 'season_number' => 2, 'episode_number' => 1, 'still_path' => '/episode51021.jpg'],
    ['id' => 51022, 'season_number' => 2, 'episode_number' => 2, 'still_path' => '/episode51022.jpg'],
]];
$tmdb['/tv/510/season/1'] = ['season_number' => 1, 'episodes' => [
    ['id' => 51011, 'season_number' => 1, 'episode_number' => 1, 'still_path' => '/episode51011.jpg'],
]];
$tmdb['/tv/520/season/0'] = ['season_number' => 0, 'episodes' => [
    ['id' => 52001, 'season_number' => 0, 'episode_number' => 1, 'still_path' => '/episode52001.jpg'],
]];
$apiCalls = [];
$artCalls = [];
$notifications = [];
$forceProxy = false;
$clients = static function (array $credentials) use (&$catalog, &$seriesInfo, &$apiCalls): Client {
    return new Client($credentials, static function (string $action, array $extra) use ($credentials, &$catalog, &$seriesInfo, &$apiCalls): array {
        $apiCalls[] = [$action, $extra];
        if ($credentials['username'] === 'OFFLINE_USER') throw new RuntimeException('Private source failure must never enter public job data');
        if ($action === '') return ['user_info' => ['auth' => 1, 'status' => 'Active']];
        if ($action === 'get_series_info') return $seriesInfo[(string) $extra['series_id']];
        if (!isset($catalog[$action])) throw new RuntimeException('Unexpected fixture action');
        return $catalog[$action];
    });
};
$artworks = static function () use (&$tmdb, &$artCalls): TmdbArtwork {
    return new TmdbArtwork(static function (string $path, array $parameters) use (&$tmdb, &$artCalls): ?array {
        $artCalls[] = [$path, $parameters];
        if (!array_key_exists($path, $tmdb)) throw new RuntimeException('Missing TMDB fixture');
        return $tmdb[$path];
    }, ['tmdb_api_key' => 'FIXTURE_KEY_NEVER_PUBLIC', 'tmdb_language' => 'en-US']);
};
$notify = static function (array $ids, ?int $bouquet) use (&$notifications): void { $notifications[] = [$ids, $bouquet]; };
$policy = static function () use (&$forceProxy): bool { return $forceProxy; };
$drain = static function (string $id, bool $allowFailure = false) use ($stateDirectory, $pdo, $clients, $artworks, $notify, $policy): array {
    for ($tick = 0; $tick < 100; $tick++) {
        // Reopen SQLite and reconstruct the engine on every tick to exercise checkpoints.
        $fresh = new Store($stateDirectory);
        $result = (new Engine($fresh, $pdo, $clients, $artworks, $notify, $policy))->work(1.0, 3);
        $job = $fresh->publicJob($fresh->rawJob($id));
        if ($job['state'] === 'awaiting_approval') {
            $review = $fresh->categoryReview($id);
            $fresh->approveCategories($id, [], true, $review['token'], $pdo);
            continue; // Explicit fixture administrator approval, never a production default.
        }
        if ($job['state'] === 'failed' && !$allowFailure) throw new RuntimeException('Fixture job failed: ' . $job['error']);
        if (in_array($job['state'], ['succeeded', 'failed'], true)) return $job;
        unset($result, $fresh);
    }
    throw new RuntimeException('Fixture worker did not complete its bounded checkpoints');
};

// Existing data is deliberately placed beyond source IDs to detect copied IDs.
$pdo->exec("INSERT INTO streams_categories(id,category_type,category_name,cat_order) VALUES(900001,'live','Existing category',77)");
$pdo->exec("INSERT INTO streams_series(id,title,category_id,cover) VALUES(900001,'Existing series','[]','https://existing.example/keep.jpg')");
$pdo->exec("INSERT INTO streams(id,type,stream_display_name,stream_source,stream_icon,category_id,`order`) VALUES(900001,1,'Existing channel','[]','https://existing.example/keep.jpg','[900001]',77)");
$pdo->exec("INSERT INTO streams_episodes(id,series_id,stream_id,season_num,episode_num) VALUES(900001,900001,900001,9,9)");
$pdo->exec("INSERT INTO bouquets(id,bouquet_name,bouquet_channels,bouquet_movies,bouquet_series) VALUES(900001,'Existing bouquet','[900001]','[]','[900001]')");
$protected = [];
foreach (['users', 'lines', 'settings', 'servers', 'access_codes', 'streams_servers', 'queue', 'signals', 'crontab'] as $table) $protected[$table] = digest($pdo, $table);
$existing = [];
foreach (['streams_categories', 'streams_series', 'streams', 'streams_episodes', 'bouquets'] as $table) {
    $existing[$table] = $pdo->query('SELECT * FROM `' . $table . '` WHERE id=900001')->fetch(PDO::FETCH_ASSOC);
}
$beforeRows = (int) $pdo->query('SELECT COUNT(*) FROM streams')->fetchColumn();
$preview = $store->queue($sourceId, 'preview');
$plan = $drain($preview['id']);
check($plan['state'] === 'succeeded' && $plan['counts'] === ['live' => 2, 'movie' => 2, 'series' => 2, 'episode' => 4, 'categories' => 6], 'Automatic discovery includes every catalog kind and all season episodes');
check((int) $pdo->query('SELECT COUNT(*) FROM streams')->fetchColumn() === $beforeRows && !$pdo->query("SHOW TABLES LIKE 'catalog_mirror_items'")->fetchColumn(), 'Preview creates no business records or ownership table');
check(!str_contains(Store::json($store->overview()), $password) && !str_contains(Store::json($store->overview()), 'SOURCE_USER_TEST'), 'Public source and preview data expose neither source password nor full username');
check(!str_contains(implode('', $store->db->query('SELECT data FROM records')->fetchAll(PDO::FETCH_COLUMN)), 'source-art-sentinel'), 'Private snapshots exclude all nested and top-level upstream picture fields');
$import = $store->queue($sourceId, 'import', $plan['plan']['token']);
check($store->queue($sourceId, 'import', $plan['plan']['token'])['id'] === $import['id'], 'Repeated import requests share the existing queued job');
$complete = $drain($import['id']);
check($complete['state'] === 'succeeded' && $complete['counts']['artwork_matched'] === 8, 'Approved worker chunks complete catalog and TMDB artwork enrichment automatically');
$writer = new Importer($pdo, $sourceUuid);
$mapped = static fn(string $kind, string $id): int => (int) $writer->mapping($kind, $id)['target_id'];
$bouquetId = $mapped('bouquet', '1');
$bouquet = $pdo->query('SELECT * FROM bouquets WHERE id=' . $bouquetId)->fetch(PDO::FETCH_ASSOC);
check($bouquet['bouquet_name'] === 'AZIPTV Mirror' && (int) $pdo->query('SELECT COUNT(*) FROM bouquets')->fetchColumn() === 2, 'One named bouquet is created automatically without changing an existing bouquet');
check(json_decode($bouquet['bouquet_channels'], true) === [$mapped('live', '91'), $mapped('live', '22')]
    && json_decode($bouquet['bouquet_movies'], true) === [$mapped('movie', '91'), $mapped('movie', '11')]
    && json_decode($bouquet['bouquet_series'], true) === [$mapped('series', '73'), $mapped('series', '31')], 'Bouquet arrays preserve the exact nonalphabetical source order for live, movies and series');
check(count(array_unique([$mapped('live', '91'), $mapped('movie', '91'), $mapped('episode', '91')])) === 3, 'Identical upstream IDs in different media kinds map to distinct generated stream IDs');
check(count(array_unique([$mapped('category_live', '9'), $mapped('category_movie', '9'), $mapped('category_series', '9')])) === 3, 'Category IDs are isolated between live, movie and series source namespaces');
$categoryQuery = $pdo->prepare('SELECT cat_order,parent_id FROM streams_categories WHERE id=?');
$categoryQuery->execute([$mapped('category_live', '9')]);$child = $categoryQuery->fetch(PDO::FETCH_ASSOC);
check((int) $child['cat_order'] === 1 && (int) $child['parent_id'] === $mapped('category_live', '2'), 'Child-first category order and its remapped parent relationship both survive import');
$live = $pdo->query('SELECT * FROM streams WHERE id=' . $mapped('live', '91'))->fetch(PDO::FETCH_ASSOC);
check($live['stream_icon'] === '' && (int) $live['direct_source'] === 1 && (int) $live['direct_proxy'] === 0
    && (int) $live['enable_transcode'] === 0 && (int) $live['allow_record'] === 0, 'Live records remain logo-free DirectSource entries without transcode or recording tasks');
$url = json_decode($live['stream_source'], true)[0];
check($url === 'https://fixture.example/live/SOURCE_USER_TEST/' . rawurlencode($password) . '/91.ts', 'Playback URLs preserve the correct upstream kind and safely encode source credentials');
$movie = $pdo->query('SELECT * FROM streams WHERE id=' . $mapped('movie', '91'))->fetch(PDO::FETCH_ASSOC);
$show = $pdo->query('SELECT * FROM streams_series WHERE id=' . $mapped('series', '73'))->fetch(PDO::FETCH_ASSOC);
$episode = $pdo->query('SELECT * FROM streams WHERE id=' . $mapped('episode', '91'))->fetch(PDO::FETCH_ASSOC);
check($movie['stream_display_name'] === 'Zulu Movie' && $movie['stream_icon'] === 'https://image.tmdb.org/t/p/w500/movie410.jpg'
    && $show['title'] === 'Zulu Show' && $show['cover'] === 'https://image.tmdb.org/t/p/w500/series510.jpg', 'TMDB art enriches films and shows while source names stay unchanged');
check($episode['stream_icon'] === 'https://image.tmdb.org/t/p/w780/episode51022.jpg'
    && json_decode($episode['movie_properties'], true)['tmdb_id'] === 51022, 'Episode still and episode TMDB identity match the source season and episode numbers');
$relations = $pdo->query('SELECT e.* FROM streams_episodes e JOIN catalog_mirror_items m ON m.relation_id=e.id WHERE m.source_uuid=' . $pdo->quote($sourceUuid) . ' ORDER BY m.position')->fetchAll(PDO::FETCH_ASSOC);
check(array_map(static fn($row) => [(int) $row['season_num'], (int) $row['episode_num']], $relations) === [[2, 2], [2, 1], [1, 1], [0, 1]], 'Source episode and season order is retained independently of episode-number sorting');
foreach (['streams', 'streams_series', 'streams_categories', 'streams_episodes', 'bouquets'] as $table) check(!str_contains(Store::json(rows($pdo, $table)), 'source-art-sentinel'), 'No source image URL is stored in target ' . $table);
$identityBefore = [];
foreach ($pdo->query('SELECT kind,external_id,target_id,relation_id FROM catalog_mirror_items WHERE source_uuid=' . $pdo->quote($sourceUuid))->fetchAll(PDO::FETCH_ASSOC) as $row) $identityBefore[$row['kind'] . ':' . $row['external_id']] = [(int) $row['target_id'], $row['relation_id'] === null ? null : (int) $row['relation_id']];
$firstCounts = counts($pdo);
$again = $drain($store->queue($sourceId, 'sync')['id']);
check($again['state'] === 'succeeded' && counts($pdo) === $firstCounts, 'A complete second sync produces no duplicate targets, mappings, episodes or bouquets');

// Reorder every collection, rename live content, add records and remove one
// source entry. Removed content is retained in MySQL for administrator review.
$catalog['get_live_categories'] = array_reverse($catalog['get_live_categories']);
$catalog['get_vod_categories'] = array_reverse($catalog['get_vod_categories']);
$catalog['get_series_categories'] = array_reverse($catalog['get_series_categories']);
$catalog['get_live_streams'] = [
    ['stream_id' => '63', 'name' => 'New News', 'category_id' => '9', 'stream_icon' => $sourceArt],
    ['stream_id' => '91', 'name' => 'Zulu News renamed', 'category_id' => '9', 'stream_icon' => $sourceArt],
];
$catalog['get_vod_streams'] = [$catalog['get_vod_streams'][1], $catalog['get_vod_streams'][0],
    ['stream_id' => '63', 'name' => 'New Movie', 'year' => 2023, 'tmdb_id' => 430, 'category_id' => '9', 'stream_icon' => $sourceArt]];
$catalog['get_series'] = array_reverse($catalog['get_series']);
$saved = $store->save(['id' => $sourceId, 'name' => 'AZIPTV Renamed', 'url' => 'https://fixture.example', 'username' => '', 'password' => '', 'refresh_minutes' => 0]);
check($store->secret($store->source($sourceId))['password'] === $password, 'Editing a source with a blank password preserves its encrypted secret');
$changed = $drain($store->queue($sourceId, 'sync')['id']);
check($changed['state'] === 'succeeded', 'Source additions, edits and reorder complete in a subsequent automatic sync');
foreach ($identityBefore as $key => $ids) {
    [$kind, $external] = explode(':', $key, 2);$current = $writer->mapping($kind, $external);
    check([(int) $current['target_id'], $current['relation_id'] === null ? null : (int) $current['relation_id']] === $ids, 'Stable local ownership survives sync for ' . $key);
}
$bouquet = $pdo->query('SELECT * FROM bouquets WHERE id=' . $bouquetId)->fetch(PDO::FETCH_ASSOC);
check($bouquet['bouquet_name'] === 'AZIPTV Renamed' && json_decode($bouquet['bouquet_channels'], true) === [$mapped('live', '63'), $mapped('live', '91')]
    && json_decode($bouquet['bouquet_movies'], true) === [$mapped('movie', '11'), $mapped('movie', '91'), $mapped('movie', '63')]
    && json_decode($bouquet['bouquet_series'], true) === [$mapped('series', '31'), $mapped('series', '73')], 'Sync updates the same bouquet name and exact source list ordering');
check((bool) $pdo->query('SELECT 1 FROM streams WHERE id=' . $mapped('live', '22'))->fetchColumn(), 'A source removal never deletes an imported content record');

// Fail after target INSERT but before ownership mapping INSERT. Both target and
// episode relationship must roll back, making the same item safe to retry.
$client = new Client($store->secret($store->source($sourceId)));
$pdo->exec("CREATE TRIGGER catalog_mirror_qa_mapping_failure BEFORE INSERT ON catalog_mirror_items FOR EACH ROW BEGIN IF NEW.external_id IN ('999991','999992') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='MIRROR_QA_INJECTED_FAILURE'; END IF; END");
try {
    $before = counts($pdo);
    foreach (['live' => '999991', 'episode' => '999992'] as $kind => $id) {
        $item = $kind === 'live' ? Normalizer::item('live', ['stream_id' => $id, 'name' => 'Rollback live', 'category_id' => '9'], 99)
            : Normalizer::episode(['id' => $id, 'title' => 'Rollback episode', 'episode_num' => 9], Normalizer::item('series', $catalog['get_series'][1], 2), 2, 99);
        try { $writer->upsert($item, $client);throw new LogicException('Mapping failure was ignored'); }
        catch (PDOException) { check(counts($pdo) === $before && $writer->mapping($kind, $id) === null, 'An interrupted ' . $kind . ' mapping rolls back its target and relationship atomically'); }
    }
} finally { $pdo->exec('DROP TRIGGER catalog_mirror_qa_mapping_failure'); }
$retry = Normalizer::item('live', ['stream_id' => '999991', 'name' => 'Retry live', 'category_id' => '9'], 99);
$retriedId = $writer->upsert($retry, $client);
check($writer->upsert($retry, $client) === $retriedId, 'An interrupted item retries idempotently after its failing condition is removed');

foreach ($existing as $table => $row) check($pdo->query('SELECT * FROM `' . $table . '` WHERE id=900001')->fetch(PDO::FETCH_ASSOC) === $row, 'Unrelated pre-existing ' . $table . ' data is unchanged');
foreach ($protected as $table => $hash) check(digest($pdo, $table) === $hash, 'Import never changes protected ' . $table . ' data');
check(!str_contains(Store::json($store->overview()), $password) && !str_contains(Store::json($store->overview()), rawurlencode($password))
    && !str_contains((string) file_get_contents($stateDirectory . '/sources.recovery.json'), $password), 'Public state and recovery metadata never reveal source credentials in clear text');

$forceProxy = true;
$blockedSource = $store->save(['name' => 'Proxy protected source', 'url' => 'https://fixture.example', 'username' => 'PROXY_USER', 'password' => $password, 'refresh_minutes' => 0]);
$blockedPlan = $drain($store->queue($blockedSource['id'], 'preview')['id']);
$before = counts($pdo);
$blocked = $drain($store->queue($blockedSource['id'], 'import', $blockedPlan['plan']['token'])['id'], true);
check($blocked['state'] === 'failed' && $blocked['error'] === 'MIRROR_PROXY_REQUIRED' && counts($pdo) === $before, 'A forced-proxy policy blocks direct-source import before any business write');
$forceProxy = false;
$offline = $store->save(['name' => 'Offline source', 'url' => 'https://fixture.example', 'username' => 'OFFLINE_USER', 'password' => $password, 'refresh_minutes' => 0]);
$failed = $drain($store->queue($offline['id'], 'preview')['id'], true);
check($failed['state'] === 'failed' && $failed['error'] === 'MIRROR_JOB_FAILED' && counts($pdo) === $before, 'An unavailable upstream produces a sanitized failure and preserves existing content');

if ((string) getenv('HORUS_CATALOG_TEST_BULK') === '10000') {
    $bulk = new Importer($pdo, str_repeat('b', 32));
    $bulk->upsert(Normalizer::category('live', ['category_id' => '9', 'category_name' => 'Bulk category'], 1), $client);
    $started = microtime(true);$first = null;$last = null;
    for ($position = 1; $position <= 10000; $position++) {
        $id = $bulk->upsert(Normalizer::item('live', ['stream_id' => (string) (90000000 + $position), 'name' => 'Bulk ' . $position, 'category_id' => '9'], $position), $client);
        $first ??= $id;$last = $id;
    }
    $total = (int) $pdo->query("SELECT COUNT(*) FROM catalog_mirror_items WHERE source_uuid='" . str_repeat('b', 32) . "' AND kind='live'")->fetchColumn();
    check($total === 10000 && $first !== $last, 'Ten thousand live records retain distinct target ownership');
    for ($position = 1; $position <= 10000; $position += 101) $bulk->upsert(Normalizer::item('live', ['stream_id' => (string) (90000000 + $position), 'name' => 'Bulk ' . $position, 'category_id' => '9'], $position), $client);
    check((int) $pdo->query("SELECT COUNT(*) FROM catalog_mirror_items WHERE source_uuid='" . str_repeat('b', 32) . "' AND kind='live'")->fetchColumn() === 10000, 'Bulk retry does not duplicate any source identity');
    echo json_encode(['bulk_rows' => 10000, 'seconds' => round(microtime(true) - $started, 3)]) . PHP_EOL;
}
echo json_encode(['checks' => $checks, 'full_automatic_catalog' => true, 'source_order_verified' => true,
    'tmdb_only_artwork' => true, 'atomic_mapping_rollback' => true, 'production_touched' => false]) . PHP_EOL;
