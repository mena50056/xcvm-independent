<?php
declare(strict_types=1);

/** Real approval writes are allowed only inside this driver's separate schema. */
$socket = (string) getenv('HORUS_CATALOG_TEST_SOCKET');
$database = (string) getenv('HORUS_CATALOG_TEST_DATABASE');
$directory = realpath(dirname($socket));
if ($database !== 'catalog_mirror_approval_qa' || !$directory || dirname($directory) !== realpath(sys_get_temp_dir())
    || !preg_match('/^catalog-mirror-mysql-[a-zA-Z0-9_-]+$/D', basename($directory))
    || basename($socket) !== 'mysql.sock' || is_link($socket) || !file_exists($socket)) {
    throw new RuntimeException('DISPOSABLE_APPROVAL_DATABASE_REQUIRED');
}
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\{Client, Store, Importer, TmdbArtwork, Engine, Normalizer};
$pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$checks = 0;
function approvalCheck(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
    echo 'PASS ' . $label . PHP_EOL;
}
function approvalRows(PDO $pdo, string $table): string {
    $rows = array_map('serialize', $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC));
    sort($rows, SORT_STRING); // Queue tables need not have an id column.
    return hash('sha256', serialize($rows));
}
function approvalBusiness(PDO $pdo): array {
    $out = [];
    foreach (['streams', 'streams_categories', 'streams_series', 'streams_episodes', 'bouquets', 'users', 'lines', 'servers', 'settings', 'signals', 'queue'] as $table) {
        $out[$table] = approvalRows($pdo, $table);
    }
    return $out;
}
function approvalReject(callable $operation, string $code, string $label): void {
    try { $operation(); }
    catch (RuntimeException $error) {
        approvalCheck($error->getMessage() === $code, $label);
        return;
    }
    throw new RuntimeException('Invalid approval was accepted: ' . $label);
}
function approvalFinish(Store $store, PDO $pdo, callable $clients, string $id): array {
    for ($tick = 0; $tick < 100; $tick++) {
        (new Engine($store, $pdo, $clients, static fn(): TmdbArtwork => new TmdbArtwork(null, ['tmdb_api_key' => '']), null, static fn(): bool => false))->work(1.0, 2);
        $job = $store->publicJob($store->rawJob($id));
        if (in_array($job['state'], ['awaiting_approval', 'succeeded', 'failed'], true)) return $job;
    }
    throw new RuntimeException('Approval fixture worker did not reach a stable checkpoint');
}
function approvalMap(PDO $pdo, string $uuid): array {
    $query = $pdo->prepare('SELECT kind,external_id,target_id FROM catalog_mirror_items WHERE source_uuid=? ORDER BY kind,external_id');
    $query->execute([$uuid]);
    $out = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $out[$row['kind'] . ':' . $row['external_id']] = (int) $row['target_id'];
    return $out;
}
function approvalCategory(PDO $pdo, int $id): array {
    $query = $pdo->prepare('SELECT category_name,cat_order,parent_id FROM streams_categories WHERE id=?');
    $query->execute([$id]);
    return $query->fetch(PDO::FETCH_ASSOC);
}

$state = $directory . '/approval-state';
$store = new Store($state);
$source = $store->save(['name' => 'Approval library', 'url' => 'https://fixture.example', 'username' => 'APPROVAL_USER', 'password' => 'APPROVAL_PRIVATE_SENTINEL', 'refresh_minutes' => 0]);
$sourceId = $source['id'];$uuid = $store->source($sourceId)['uuid'];
$catalog = [
    'get_live_categories' => [
        ['category_id' => '9', 'category_name' => 'Zulu Live', 'parent_id' => '2'],
        ['category_id' => '2', 'category_name' => 'Alpha Live'],
    ],
    'get_vod_categories' => [['category_id' => '4', 'category_name' => 'Original Movies 🎬']],
    'get_series_categories' => [['category_id' => '7', 'category_name' => 'Original Series']],
    'get_live_streams' => [
        ['stream_id' => '101', 'name' => 'Zulu channel', 'category_id' => '9'],
        ['stream_id' => '102', 'name' => 'Alpha channel', 'category_id' => '2'],
        ['stream_id' => '103', 'name' => 'Uncategorized channel'],
    ],
    'get_vod_streams' => [['stream_id' => '201', 'name' => 'Approval Movie', 'category_id' => '4']],
    'get_series' => [['series_id' => '301', 'name' => 'Approval Show', 'category_id' => '7']],
];
$clients = static function (array $credentials) use (&$catalog): Client {
    return new Client($credentials, static function (string $action) use (&$catalog): array {
        if ($action === '') return ['user_info' => ['auth' => 1, 'status' => 'Active', 'allowed_output_formats' => ['ts']]];
        if ($action === 'get_series_info') return ['episodes' => [1 => [['id' => '302', 'title' => 'Approval episode', 'episode_num' => 1]]]];
        return $catalog[$action];
    });
};
$baseline = approvalBusiness($pdo);
$jobId = $store->queue($sourceId, 'sync')['id'];
$held = approvalFinish($store, $pdo, $clients, $jobId);
approvalCheck($held['state'] === 'awaiting_approval' && $held['phase'] === 'review_categories', 'A new automatic copy waits for category approval after discovery');
approvalCheck(approvalBusiness($pdo) === $baseline && !$pdo->query("SHOW TABLES LIKE 'catalog_mirror_items'")->fetchColumn(), 'Pending discovery creates no business rows or ownership-table DDL');
$review = $store->categoryReview($jobId, 0, 100);
$token = $review['token'];
$keys = array_map(static fn(array $row): string => $row['kind'] . ':' . $row['id'], $review['items']);
approvalCheck($review['total'] === 5 && $review['pending'] === 5 && $keys === ['live:9', 'live:2', 'live:0', 'movie:4', 'series:7'], 'Review includes every content kind and synthetic zero category in original source order');
$page = $store->categoryReview($jobId, 1, 2);
approvalCheck($page['total'] === 5 && $page['pending'] === 5 && $page['token'] === $token && array_column($page['items'], 'id') === ['2', '0'], 'Review pagination keeps one immutable snapshot token and source ordering');
approvalCheck(!str_contains(Store::json($review), 'APPROVAL_PRIVATE_SENTINEL') && !str_contains(Store::json($review), 'APPROVAL_USER'), 'Category review exposes names without source credentials');
approvalCheck($store->queue($sourceId, 'sync')['id'] === $jobId, 'Repeated copy requests reuse the source job while approval is pending');
for ($tick = 0; $tick < 3; $tick++) approvalFinish($store, $pdo, $clients, $jobId);
approvalCheck(approvalBusiness($pdo) === $baseline, 'Repeated worker ticks cannot bypass an approval hold');

$initialItems = $review['items'];
foreach ([
    [[], false, 'forged-token', 'MIRROR_REVIEW_STALE', 'Forged review tokens are rejected'],
    [[['kind' => 'live', 'id' => '999', 'name' => 'Forged']], false, $token, 'MIRROR_REVIEW_DECISION', 'Unknown category identities are rejected'],
    [[['kind' => 'episode', 'id' => '302', 'name' => 'Wrong kind']], false, $token, 'MIRROR_REVIEW_DECISION', 'Noncategory record kinds cannot be approved'],
    [[['kind' => 'live', 'id' => '9', 'name' => ' ']], false, $token, 'MIRROR_CATEGORY_NAME', 'Whitespace-only category names are rejected'],
    [[['kind' => 'live', 'id' => '9', 'name' => "\xff"]], false, $token, 'MIRROR_CATEGORY_NAME', 'Malformed UTF-8 category names are rejected'],
    [[['kind' => 'live', 'id' => '9', 'name' => str_repeat('A', 256)]], false, $token, 'MIRROR_CATEGORY_NAME', 'Overlength category names are rejected'],
    [[['kind' => 'live', 'id' => '9', 'name' => 'One'], ['kind' => 'live', 'id' => '9', 'name' => 'Two']], false, $token, 'MIRROR_REVIEW_DECISION', 'Conflicting repeated identities are rejected atomically'],
    [[['kind' => 'live', 'id' => '9', 'name' => 'Valid first'], ['kind' => 'movie', 'id' => '4', 'name' => '']], true, $token, 'MIRROR_CATEGORY_NAME', 'Approve all cannot partially persist an invalid explicit batch'],
] as [$decisions, $all, $sentToken, $code, $label]) {
    approvalReject(static fn() => $store->approveCategories($jobId, $decisions, $all, $sentToken, $pdo), $code, $label);
    approvalCheck($store->categoryReview($jobId, 0, 100)['items'] === $initialItems && approvalBusiness($pdo) === $baseline, 'Rejected approval preserves decisions and business data: ' . $label);
}
$collation = $pdo->query("SHOW FULL COLUMNS FROM streams_categories WHERE Field='category_name'")->fetch(PDO::FETCH_ASSOC)['Collation'];
approvalCheck(is_string($collation) && (str_starts_with($collation, 'utf8mb3_') || str_starts_with($collation, 'utf8_')), 'Approval fixture exercises the actual legacy category-name charset');
approvalReject(static fn() => $store->approveCategories($jobId, [['kind' => 'live', 'id' => '9', 'name' => 'Unsupported 😀']], true, $token, $pdo), 'MIRROR_UNSUPPORTED_TEXT', 'Unrepresentable names fail before any approval decision or content is persisted');
approvalCheck($store->categoryReview($jobId, 0, 100)['items'] === $initialItems && approvalBusiness($pdo) === $baseline, 'Charset rejection leaves all category decisions pending');

$decision = [['kind' => 'live', 'id' => '9', 'name' => 'AZIPTV Live']];
$partial = $store->approveCategories($jobId, $decision, false, $token, $pdo);
$partialReview = $store->categoryReview($jobId, 0, 100);
approvalCheck($partial['state'] === 'awaiting_approval' && $partialReview['pending'] === 4 && $partialReview['items'][0]['name'] === 'AZIPTV Live' && $partialReview['items'][0]['status'] === 'approved', 'A renamed partial approval saves only the decision and holds the complete library');
approvalCheck(approvalBusiness($pdo) === $baseline, 'Partial approval still publishes no categories, content or bouquet');
$store->approveCategories($jobId, $decision, false, $token, $pdo);
approvalCheck($store->categoryReview($jobId, 0, 100)['items'] === $partialReview['items'], 'An exact repeated partial approval is idempotent');
approvalReject(static fn() => $store->approveCategories($jobId, [['kind' => 'live', 'id' => '9', 'name' => 'Conflicting alias']], false, $token, $pdo), 'MIRROR_REVIEW_DECISION', 'Conflicting late approvals cannot overwrite an accepted name');
$released = $store->approveCategories($jobId, [['kind' => 'movie', 'id' => '4', 'name' => 'AZIPTV أفلام']], true, $token, $pdo);
approvalCheck($released['id'] === $jobId && $released['state'] === 'queued' && $store->categoryReview($jobId, 0, 100)['pending'] === 0, 'Approving remaining source names queues the same job without a replacement import');
$complete = approvalFinish($store, $pdo, $clients, $jobId);
approvalCheck($complete['state'] === 'succeeded', 'The fully approved library completes its original bounded job');
$map = approvalMap($pdo, $uuid);
$liveCategory = approvalCategory($pdo, $map['category_live:9']);
approvalCheck($liveCategory['category_name'] === 'AZIPTV Live' && (int) $liveCategory['cat_order'] === 1 && (int) $liveCategory['parent_id'] === $map['category_live:2']
    && approvalCategory($pdo, $map['category_movie:4'])['category_name'] === 'AZIPTV أفلام'
    && approvalCategory($pdo, $map['category_live:0'])['category_name'] === 'Uncategorized', 'Approved aliases retain source category order, parent relationships and zero-category identity');
approvalCheck($review['items'][3]['source_name'] === 'Original Movies 🎬' && approvalCategory($pdo, $map['category_movie:4'])['category_name'] === 'AZIPTV أفلام', 'An administrator can replace unsupported upstream emoji with a representable Arabic alias before legacy-schema import');
$afterComplete = approvalBusiness($pdo);
$store->approveCategories($jobId, $decision, false, $token, $pdo);
approvalCheck(approvalBusiness($pdo) === $afterComplete && approvalMap($pdo, $uuid) === $map, 'An exact duplicate approval after completion never reimports or duplicates content');
$sameId = $store->queue($sourceId, 'sync')['id'];
approvalCheck(approvalFinish($store, $pdo, $clients, $sameId)['state'] === 'succeeded' && approvalMap($pdo, $uuid) === $map
    && approvalCategory($pdo, $map['category_live:9'])['category_name'] === 'AZIPTV Live', 'An unchanged sync reuses approvals, local aliases and stable target IDs');

$catalog['get_live_categories'][0]['category_name'] = 'Upstream renamed Live';
$beforeRename = approvalBusiness($pdo);
$renameId = $store->queue($sourceId, 'sync')['id'];
$renameHold = approvalFinish($store, $pdo, $clients, $renameId);
$renameReview = $store->categoryReview($renameId, 0, 100);
approvalCheck($renameHold['state'] === 'awaiting_approval' && $renameReview['pending'] === 1 && approvalBusiness($pdo) === $beforeRename
    && approvalCategory($pdo, $map['category_live:9'])['category_name'] === 'AZIPTV Live', 'An upstream category rename requires a new decision while its old approved name stays live');
approvalReject(static fn() => $store->approveCategories($renameId, [], true, $token, $pdo), 'MIRROR_REVIEW_STALE', 'A previous snapshot token cannot approve a changed source snapshot');
$store->approveCategories($renameId, [['kind' => 'live', 'id' => '9', 'name' => 'Approved updated Live']], false, $renameReview['token'], $pdo);
$store->fail($store->rawJob($renameId), 'MIRROR_QA_INTERRUPTED_BEFORE_CONTENT');
approvalCheck(approvalBusiness($pdo) === $beforeRename, 'An approved rename interrupted before SQL leaves the old published category intact');
$renameRetryId = $store->queue($sourceId, 'sync')['id'];
approvalCheck(approvalFinish($store, $pdo, $clients, $renameRetryId)['state'] === 'succeeded' && approvalMap($pdo, $uuid) === $map
    && approvalCategory($pdo, $map['category_live:9'])['category_name'] === 'Approved updated Live', 'A later sync reuses the newly approved alias after interruption instead of restoring the old SQL name or duplicating content');

$catalog['get_live_categories'][] = ['category_id' => '55', 'category_name' => 'New Live'];
$catalog['get_live_streams'][] = ['stream_id' => '104', 'name' => 'New hidden channel', 'category_id' => '55'];
$beforeAddition = approvalBusiness($pdo);
$additionId = $store->queue($sourceId, 'sync')['id'];
$additionHold = approvalFinish($store, $pdo, $clients, $additionId);
$additionReview = $store->categoryReview($additionId, 0, 100);
approvalCheck($additionHold['state'] === 'awaiting_approval' && $additionReview['pending'] === 1 && approvalBusiness($pdo) === $beforeAddition, 'A new upstream category and its channel remain unpublished until the category is approved');
$store->approveCategories($additionId, [], true, $additionReview['token'], $pdo);
approvalCheck(approvalFinish($store, $pdo, $clients, $additionId)['state'] === 'succeeded', 'A newly approved category resumes the same sync');
$map = approvalMap($pdo, $uuid);

// Source-only recovery retains UUID/key; the SQL ownership map must recover
// approved names without requiring the old private job database to be replayed.
$recovery = $directory . '/approval-recovery-state';mkdir($recovery, 0700);
foreach (['source.key', 'sources.recovery.json'] as $file) copy($state . '/' . $file, $recovery . '/' . $file);
$restored = new Store($recovery);
$recoveredId = $restored->queue($sourceId, 'sync')['id'];
approvalCheck($restored->source($sourceId)['uuid'] === $uuid && approvalFinish($restored, $pdo, $clients, $recoveredId)['state'] === 'succeeded'
    && approvalMap($pdo, $uuid) === $map && approvalCategory($pdo, $map['category_live:9'])['category_name'] === 'Approved updated Live', 'Paired source recovery reconstructs approved aliases from stable SQL mappings without duplicating targets');

// Simulate a pre-upgrade partially imported job. The first category has a
// committed mapping, but the remaining categories have never been approved.
$legacy = new Store($directory . '/approval-legacy-state');
$legacySource = $legacy->save(['name' => 'Legacy partial library', 'url' => 'https://fixture.example', 'username' => 'LEGACY_USER', 'password' => 'LEGACY_PRIVATE', 'refresh_minutes' => 0]);
$legacyUuid = $legacy->source($legacySource['id'])['uuid'];
$preview = approvalFinish($legacy, $pdo, $clients, $legacy->queue($legacySource['id'], 'preview')['id']);
$legacyWriter = new Importer($pdo, $legacyUuid);
$legacyClient = new Client($legacy->secret($legacy->source($legacySource['id'])));
$legacyCategoryId = $legacyWriter->upsert(Normalizer::category('live', $catalog['get_live_categories'][0], 1), $legacyClient);
$query = $pdo->prepare('UPDATE streams_categories SET category_name=? WHERE id=?');$query->execute(['Legacy approved alias', $legacyCategoryId]);
$legacyJobId = $legacy->queue($legacySource['id'], 'import', $preview['plan']['token'])['id'];
$legacyCursor = ['kind' => 0, 'offset' => 1];
$legacy->change($legacyJobId, ['state' => 'running', 'phase' => 'content', 'cursor' => $legacyCursor, 'done' => 1]);
$beforeLegacy = approvalBusiness($pdo);
$legacyHold = approvalFinish($legacy, $pdo, $clients, $legacyJobId);
$legacyReview = $legacy->categoryReview($legacyJobId, 0, 100);
approvalCheck($legacyHold['state'] === 'awaiting_approval' && $legacyReview['pending'] === $legacyReview['total'] - 1
    && $legacyReview['items'][0]['status'] === 'approved' && $legacyReview['items'][0]['name'] === 'Legacy approved alias'
    && approvalBusiness($pdo) === $beforeLegacy, 'A legacy content-phase job seeds only committed mapped categories and holds every unmapped category before further SQL writes');
$legacy->approveCategories($legacyJobId, [['kind' => 'movie', 'id' => '4', 'name' => 'Legacy Movies']], true, $legacyReview['token'], $pdo);
approvalCheck(json_decode($legacy->rawJob($legacyJobId)['cursor'], true) === $legacyCursor, 'Approving a legacy job preserves its original content cursor');
approvalCheck(approvalFinish($legacy, $pdo, $clients, $legacyJobId)['state'] === 'succeeded'
    && approvalMap($pdo, $legacyUuid)['category_live:9'] === $legacyCategoryId
    && approvalCategory($pdo, $legacyCategoryId)['category_name'] === 'Legacy approved alias', 'A legacy partial import resumes without replacing its approved target or alias');

$staleStore = new Store($directory . '/approval-stale-state');
$staleSource = $staleStore->save(['name' => 'Stale library', 'url' => 'https://fixture.example', 'username' => 'STALE_USER', 'password' => 'STALE_PRIVATE', 'refresh_minutes' => 0]);
$staleId = $staleStore->queue($staleSource['id'], 'sync')['id'];
approvalCheck(approvalFinish($staleStore, $pdo, $clients, $staleId)['state'] === 'awaiting_approval', 'A separate source cannot reuse another source category approvals');
$staleReview = $staleStore->categoryReview($staleId);
$staleStore->db->exec('UPDATE sources SET revision=revision+1 WHERE id=' . (int) $staleSource['id']);
$beforeStale = approvalBusiness($pdo);
approvalReject(static fn() => $staleStore->approveCategories($staleId, [], true, $staleReview['token'], $pdo), 'MIRROR_REVIEW_STALE', 'An edited source revision invalidates its earlier approval snapshot');
approvalCheck(approvalBusiness($pdo) === $beforeStale && (int) $staleStore->db->query('SELECT COUNT(*) FROM category_approvals')->fetchColumn() === 0, 'A stale revision cannot commit approvals or business changes');
foreach (['users', 'lines', 'servers', 'settings', 'signals', 'queue'] as $table) approvalCheck(approvalRows($pdo, $table) === $baseline[$table], 'Approval workflows preserve unrelated ' . $table . ' data');
echo json_encode(['approval_checks' => $checks, 'private_socket_only' => true, 'production_touched' => false,
    'category_gate_before_business_writes' => true, 'original_order_and_ids_verified' => true]) . PHP_EOL;
