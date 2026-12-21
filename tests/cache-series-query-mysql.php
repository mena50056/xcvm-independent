<?php
declare(strict_types=1);

/** Actual cache writer + SQL equivalence on a private synthetic MariaDB only. */
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';

function need(bool $value, string $code): void { if (!$value) throw new RuntimeException($code); }
$work = (string)getenv('HORUS_CACHE_QUERY_TEST_WORK');
$socket = (string)getenv('HORUS_CACHE_QUERY_TEST_SOCKET');
$rows = (int)(getenv('HORUS_CACHE_QUERY_TEST_ROWS') ?: '5000');
need(is_dir($work) && !is_link($work) && dirname($socket) === $work && basename($socket) === 'mysql.sock'
    && preg_match('/^cache-series-query-[A-Za-z0-9_-]+$/D', basename($work)) === 1, 'PRIVATE_TEST_WORKSPACE_REQUIRED');
need($rows >= 1000 && $rows <= 500000 && extension_loaded('pdo_mysql') && extension_loaded('igbinary'), 'TEST_RUNTIME_REQUIRED');
$pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=cache_series_query_qa;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
$pdo->exec('SET SESSION max_statement_time=30');
$pdo->exec('CREATE TABLE streams (id INT NOT NULL PRIMARY KEY, type INT NULL, KEY type_idx(type)) ENGINE=InnoDB');
$schema = (string)file_get_contents(dirname(__DIR__) . '/panel/src/bin/install/database.sql');
need(preg_match('/CREATE TABLE IF NOT EXISTS `streams_episodes` \(.*?\) ENGINE=[^;]+;/s', $schema, $match) === 1, 'ACTUAL_INSTALL_TABLE_REQUIRED');
$fresh = $match[0];
need(str_contains($fresh, 'KEY `idx_episode_cache_order` (`series_id`,`season_num`,`episode_num`,`stream_id`)'), 'INSTALL_INDEX_REQUIRED');
$legacy = preg_replace('/,\s*KEY `idx_episode_cache_order` \(`series_id`,`season_num`,`episode_num`,`stream_id`\)/', '', $fresh, 1, $removed);
need($removed === 1, 'REMOVE_ONLY_NEW_INDEX');
$pdo->exec($legacy);
$started = microtime(true);
$pdo->exec('INSERT INTO streams(id,type) SELECT seq,CASE WHEN MOD(seq,149)=0 THEN 0 WHEN MOD(seq,137)=0 THEN NULL WHEN MOD(seq,101)=0 THEN 2 ELSE 5 END FROM seq_1_to_' . $rows);
$pdo->exec('INSERT INTO streams VALUES(0,5)');
// Deliberately scrambled insertion order, NULL sort keys, invalid stream types,
// absent streams and 0/NULL references exercise the original membership rules.
$pdo->exec('INSERT INTO streams_episodes(id,series_id,season_num,episode_num,stream_id) SELECT seq,'
    . 'CASE WHEN MOD(seq,997)=0 THEN NULL WHEN MOD(seq,991)=0 THEN 0 ELSE 1+MOD(seq*7919,3000) END,'
    . 'CASE WHEN MOD(seq,983)=0 THEN NULL ELSE MOD(FLOOR(seq/20),20) END,'
    . 'CASE WHEN MOD(seq,977)=0 THEN NULL ELSE MOD(seq,20) END,'
    . 'CASE WHEN MOD(seq,1031)=0 THEN NULL WHEN MOD(seq,1049)=0 THEN 0 WHEN MOD(seq,1021)=0 THEN ' . ($rows + 10) . ' ELSE 1+MOD(seq*104729,' . $rows . ') END FROM seq_1_to_' . $rows);
$pdo->exec('INSERT INTO streams_episodes(series_id,season_num,episode_num,stream_id) VALUES'
    . '(1,1,1,1),(1,1,1,1),(2,1,1,1),(NULL,NULL,NULL,1),(0,0,0,1),'
    . '(1,1,1,NULL),(1,1,1,0),(1,1,1,' . ($rows + 100) . '),'
    . '(1,1,1,101),(1,1,1,137),(1,1,1,149)');
$fixtureSeconds = microtime(true) - $started;
$old = 'SELECT `stream_id`,`series_id`,`season_num`,`episode_num` FROM `streams_episodes` WHERE `stream_id` IN (SELECT `id` FROM `streams` WHERE `type`=5) ORDER BY `series_id`,`season_num`,`episode_num`,`stream_id`';
$newFallback = 'SELECT e.`stream_id`,e.`series_id`,e.`season_num`,e.`episode_num` FROM `streams_episodes` e STRAIGHT_JOIN `streams` s ON s.`id`=e.`stream_id` AND s.`type`=5 ORDER BY e.`series_id`,e.`season_num`,e.`episode_num`,e.`stream_id`';
$new = str_replace('`streams_episodes` e STRAIGHT_JOIN', '`streams_episodes` e FORCE INDEX (`idx_episode_cache_order`) STRAIGHT_JOIN', $newFallback);

function checksum(PDO $pdo, string $query): array {
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $hash = hash_init('sha256'); $count = 0; $started = microtime(true);
    $q = $pdo->query($query);
    while (($row = $q->fetch(PDO::FETCH_NUM)) !== false) {
        hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR) . "\n"); $count++;
    }
    $q->closeCursor();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    return ['rows' => $count, 'sha256' => hash_final($hash), 'seconds' => round(microtime(true) - $started, 4)];
}
function page(PDO $pdo, string $query, int $offset, int $count): array {
    $started = microtime(true); $q = $pdo->query($query . ' LIMIT ' . $offset . ',' . $count);
    $values = $q->fetchAll(PDO::FETCH_NUM); $q->closeCursor();
    return ['rows' => count($values), 'sha256' => hash('sha256', json_encode($values, JSON_THROW_ON_ERROR)), 'seconds' => round(microtime(true) - $started, 4)];
}
function indexDefinition(PDO $pdo, string $table): array {
    $q = $pdo->query('SHOW INDEX FROM `' . $table . '` WHERE Key_name="idx_episode_cache_order"');
    $rows = $q->fetchAll(PDO::FETCH_ASSOC); usort($rows, fn($a, $b) => $a['Seq_in_index'] <=> $b['Seq_in_index']);
    need(count($rows) === 4 && array_column($rows, 'Column_name') === ['series_id','season_num','episode_num','stream_id']
        && array_unique(array_column($rows, 'Non_unique')) === [1], 'NONUNIQUE_COMPOSITE_INDEX_REQUIRED');
    return array_column($rows, 'Column_name');
}
function hasFilesort(mixed $value): bool {
    if (!is_array($value)) return false;
    foreach ($value as $key => $item) if ($key === 'filesort' || hasFilesort($item)) return true;
    return false;
}

/** MariaDB10.6 JSON repeats sibling "table" keys; json_decode drops earlier ones.
 * Traditional EXPLAIN preserves every joined table as a structured result row.
 */
function traditionalFilesort(array $explain): bool {
    foreach ($explain as $row) {
        if (stripos((string)($row['Extra'] ?? ''), 'Using filesort') !== false) return true;
    }
    return false;
}
function coveringOrderUsed(array $explain): bool {
    if (traditionalFilesort($explain)) return false;
    $episodeRows = [];
    foreach ($explain as $row) {
        if (($row['table'] ?? null) === 'e') $episodeRows[] = $row;
    }
    return count($episodeRows) === 1 && ($episodeRows[0]['key'] ?? null) === 'idx_episode_cache_order'
        && in_array('using index', array_map(static fn($value) => strtolower(trim($value)), explode(';', (string)($episodeRows[0]['Extra'] ?? ''))), true);
}

foreach (['CACHE_TMP_PATH','SERIES_TMP_PATH','LINES_TMP_PATH'] as $constant) define($constant, $work . '/cache/');
mkdir($work . '/cache', 0700);

/** Run production's private writer, including its actual cached SHOW INDEX probe. */
function actualWriter(PDO $pdo, string $old, array $offsets, bool $expectHint): array {
    $db = new class($pdo) {
        public array $queries = []; private array $rows = [];
        public function __construct(private PDO $pdo) {}
        public function query(string $query): bool { $this->queries[] = $query; $this->rows = $this->pdo->query($query)->fetchAll(PDO::FETCH_ASSOC); return true; }
        public function get_rows(): array { return $this->rows; }
    };
    $GLOBALS['db'] = $db;
    $job = new \XcVm\Cli\CronJobs\CacheEngineCronJob();
    (new ReflectionProperty($job, 'rSplit'))->setValue($job, 37);
    $method = new ReflectionMethod($job, 'generateSeries');
    $checks = []; $metadataReads = 0;
    foreach ($offsets as $offset) {
        $expectedMap = []; $expectedEpisodes = [];
        foreach ($pdo->query($old . ' LIMIT ' . $offset . ',103')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['stream_id'] && $row['series_id']) {
                $expectedMap[(int)$row['stream_id']] = (int)$row['series_id'];
                $expectedEpisodes[$row['series_id']][$row['season_num']][] = ['episode_num' => $row['episode_num'], 'stream_id' => $row['stream_id']];
            }
        }
        $db->queries = []; $method->invoke($job, $offset, 103);
        $dataQueries = array_values(array_filter($db->queries, fn($query) => str_starts_with(ltrim($query), 'SELECT ')));
        $metadataQueries = array_values(array_filter($db->queries, fn($query) => preg_match('/^SHOW\s+INDEX\b/i', ltrim($query)) === 1));
        need(count($db->queries) === count($dataQueries) + count($metadataQueries) && count($dataQueries) === 3, 'ACTUAL_WRITER_UNEXPECTED_QUERIES');
        foreach ($dataQueries as $query) {
            need(str_contains($query, 'STRAIGHT_JOIN'), 'ACTUAL_WRITER_MUST_USE_JOIN');
            $forced = preg_match('/\bFORCE\s+INDEX\s*\(\s*`?idx_episode_cache_order`?\s*\)/i', $query) === 1;
            need($forced === $expectHint, 'ACTUAL_WRITER_INDEX_HINT_MUST_MATCH_VALIDATED_METADATA');
        }
        $metadataReads += count($metadataQueries);
        need(igbinary_unserialize((string)file_get_contents(SERIES_TMP_PATH . 'series_map_' . $offset)) === $expectedMap, 'ACTUAL_SERIES_MAP_CHANGED');
        need(igbinary_unserialize((string)file_get_contents(SERIES_TMP_PATH . 'series_episodes_' . $offset)) === $expectedEpisodes, 'ACTUAL_EPISODE_CACHE_CHANGED');
        $checks[] = ['offset' => $offset, 'count' => 103, 'internal_pages' => 3, 'forced_valid_index' => $expectHint, 'serialized_outputs_equal' => true];
    }
    need($metadataReads === 1, 'INDEX_METADATA_MUST_BE_CACHED_ONCE_PER_WORKER');
    return ['checks' => $checks, 'index_metadata_reads_for_worker' => $metadataReads, 'forced_valid_index' => $expectHint];
}

$beforePlan = json_decode((string)$pdo->query('EXPLAIN FORMAT=JSON ' . $old . ' LIMIT 0,10000')->fetchColumn(), true, 128, JSON_THROW_ON_ERROR);
$beforeChecksum = checksum($pdo, $old);
// Correctness without the index matters during upgrade and on older installs.
$withoutIndexChecksum = checksum($pdo, $newFallback);
need($beforeChecksum['rows'] === $withoutIndexChecksum['rows'] && $beforeChecksum['sha256'] === $withoutIndexChecksum['sha256'], 'MISSING_INDEX_CHANGED_MEMBERSHIP_OR_ORDER');
$offsets = array_unique([0, 37, intdiv($beforeChecksum['rows'], 2), max(0, $beforeChecksum['rows'] - 10000), $beforeChecksum['rows'] - 2, $beforeChecksum['rows'] + 1]);
$beforePages = [];
foreach ($offsets as $offset) $beforePages[$offset] = page($pdo, $old, $offset, 10000);
$writerWithoutIndex = actualWriter($pdo, $old, [0, 36], false);
$migration = (string)file_get_contents(dirname(__DIR__) . '/panel/src/migrations/database/up/102_add_episode_cache_order_index.sql');
$migrationStarted = microtime(true); $pdo->exec($migration); $firstIndex = indexDefinition($pdo, 'streams_episodes');
$pdo->exec($migration); $secondIndex = indexDefinition($pdo, 'streams_episodes');
need($firstIndex === $secondIndex, 'MIGRATION_NOT_IDEMPOTENT');
$migrationSeconds = microtime(true) - $migrationStarted;
$pdo->exec(str_replace('`streams_episodes`', '`streams_episodes_fresh`', $fresh));
$freshMigration = str_replace('`streams_episodes`', '`streams_episodes_fresh`', $migration);
$pdo->exec($freshMigration); $pdo->exec($freshMigration); indexDefinition($pdo, 'streams_episodes_fresh');
$afterPlanRaw = (string)$pdo->query('EXPLAIN FORMAT=JSON ' . $new . ' LIMIT 0,10000')->fetchColumn();
$afterPlan = json_decode($afterPlanRaw, true, 128, JSON_THROW_ON_ERROR);
$afterTraditional = $pdo->query('EXPLAIN ' . $new . ' LIMIT 0,10000')->fetchAll(PDO::FETCH_ASSOC);
if (!coveringOrderUsed($afterTraditional)) {
    // Only synthetic fixture identifiers and the actual server/optimizer plan.
    // Preserve the performance requirement while making CI failures actionable.
    fwrite(STDERR, json_encode(['diagnostic' => 'COVERING_ORDER_NOT_USED', 'server_version' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        'query' => $new . ' LIMIT 0,10000', 'index' => $pdo->query('SHOW INDEX FROM `streams_episodes`')->fetchAll(PDO::FETCH_ASSOC),
        'explain' => $afterPlan, 'raw_explain_json' => $afterPlanRaw,
        'traditional_explain' => $afterTraditional], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
}
need(coveringOrderUsed($afterTraditional), 'COVERING_ORDER_NOT_USED');
// Negative cases use the real plan rows: a sort in either table, the wrong
// episode index, or a noncovering episode scan must still reject the plan.
foreach (array_keys($afterTraditional) as $rowIndex) {
    $bad = $afterTraditional; $bad[$rowIndex]['Extra'] .= '; Using filesort';
    need(!coveringOrderUsed($bad), 'FILESORT_ASSERTION_MUST_CHECK_EVERY_TABLE');
}
foreach ($afterTraditional as $rowIndex => $row) {
    if (($row['table'] ?? null) !== 'e') continue;
    $bad = $afterTraditional; $bad[$rowIndex]['key'] = 'PRIMARY';
    need(!coveringOrderUsed($bad), 'WRONG_EPISODE_INDEX_MUST_REJECT');
    $bad = $afterTraditional; $bad[$rowIndex]['Extra'] = 'Using where';
    need(!coveringOrderUsed($bad), 'NONCOVERING_EPISODE_INDEX_MUST_REJECT');
    $bad[$rowIndex]['Extra'] = 'Using index condition';
    need(!coveringOrderUsed($bad), 'INDEX_CONDITION_IS_NOT_COVERING');
}
$afterChecksum = checksum($pdo, $new);
need($afterChecksum['rows'] === $beforeChecksum['rows'] && $afterChecksum['sha256'] === $beforeChecksum['sha256'], 'FULL_SEQUENCE_CHANGED');
$pages = [];
foreach ($offsets as $offset) {
    $value = page($pdo, $new, $offset, 10000);
    need($value['rows'] === $beforePages[$offset]['rows'] && $value['sha256'] === $beforePages[$offset]['sha256'], 'PAGE_BOUNDARY_CHANGED');
    $pages[] = ['offset' => $offset, 'count' => 10000, 'equivalent' => true, 'baseline' => $beforePages[$offset], 'indexed' => $value];
}

$writerWithIndex = actualWriter($pdo, $old, array_values(array_unique([0, 36, max(0, $beforeChecksum['rows'] - 50), $beforeChecksum['rows'] + 1])), true);
$report = ['accepted' => true, 'real_database' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'synthetic_stream_rows' => $rows + 1,
    'synthetic_episode_rows' => $rows + 11, 'fixture_seconds' => round($fixtureSeconds, 4),
    'nullable_sort_keys_dangling_streams_type_zero_null_non_episode_and_duplicates_included' => true,
    'missing_index_correct' => true, 'migration_new_then_repeat_passed' => true, 'fresh_install_existing_index_repeat_passed' => true,
    'migration_seconds' => round($migrationSeconds, 4), 'index_columns' => $firstIndex,
    'full_sequence_baseline' => $beforeChecksum, 'full_sequence_indexed' => $afterChecksum,
    'baseline_plan_has_filesort' => hasFilesort($beforePlan), 'indexed_plan_has_filesort' => traditionalFilesort($afterTraditional),
    'indexed_covering_order_proven_by_traditional_explain' => coveringOrderUsed($afterTraditional),
    'bad_filesort_wrong_key_and_noncovering_plan_rejected' => true,
    'baseline_explain' => $beforePlan, 'indexed_explain' => $afterPlan,
    'indexed_explain_raw_json' => $afterPlanRaw, 'indexed_traditional_explain' => $afterTraditional, 'pages' => $pages,
    'actual_generateSeries_without_index' => $writerWithoutIndex, 'actual_generateSeries_with_valid_index' => $writerWithIndex,
    'timing_assertion' => 'none; measured values are descriptive for this isolated host', 'production_contacted' => false];
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
