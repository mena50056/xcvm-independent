<?php
declare(strict_types=1);

namespace XcVm\Core\Http {
    final class ApiClient {
        public static array $restartRequests = [];
        public static function request(array $data) {
            if (($data['action'] ?? null) === 'stream' && ($data['sub'] ?? null) === 'start' && ($data['async'] ?? null) === true) {
                self::$restartRequests[] = $data;
                return [];
            }
            throw new \RuntimeException('MOVIE_SAVE_FIXTURE_FORBIDS_NETWORK');
        }
        public static function __callStatic($name, $arguments) { throw new \RuntimeException('MOVIE_SAVE_FIXTURE_FORBIDS_NETWORK'); }
    }
}
namespace XcVm\Core\Util {
    final class ImageUtils {
        public static function __callStatic($name, $arguments) { throw new \RuntimeException('MOVIE_SAVE_FIXTURE_FORBIDS_IMAGE_DOWNLOAD'); }
    }
}
namespace {
    $socket = (string) getenv('HORUS_MOVIE_SAVE_SOCKET');
    $database = (string) getenv('HORUS_MOVIE_SAVE_DATABASE');
    $work = realpath((string) getenv('HORUS_MOVIE_SAVE_WORK'));
    if ($database !== 'movie_protection_save_qa' || !$work || dirname($work) !== realpath(sys_get_temp_dir())
        || !preg_match('/^movie-protection-mysql-[a-zA-Z0-9_-]+$/D', basename($work))
        || realpath(dirname($socket)) !== $work || basename($socket) !== 'mysql.sock'
        || is_link($socket) || !file_exists($socket)) throw new \RuntimeException('DISPOSABLE_MOVIE_SAVE_SOCKET_REQUIRED');
    require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
    use XcVm\Core\Config\ConstantsInitializer;
    use XcVm\Core\Config\SettingsManager;
    use XcVm\Core\Cluster\NodeFlows;
    use XcVm\Core\Database\DatabaseHandler;
    use XcVm\Core\Logging\FileLogger;
    use XcVm\Domain\Vod\MovieService;
    use XcVm\Domain\Stream\StreamService;
    use XcVm\Infrastructure\Database\DatabaseFactory;
    define('MAIN_HOME', dirname(__DIR__) . '/panel/src/');
    define('SERVER_ID', 1);
    ConstantsInitializer::initStatus();
    foreach (ConstantsInitializer::paths($work . '/fixture/') as $name => $value) {
        if (!defined($name)) define($name, $value);
        if (str_starts_with($value, $work . '/') && str_ends_with($value, '/')) @mkdir($value, 0700, true);
    }
    FileLogger::setLogFile($work . '/service.private.log');
    NodeFlows::usePath($work . '/no-agent-flows.json');
    $pdo = new \PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', 'root', '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    $db = new class($pdo) extends DatabaseHandler {
        public int $writes = 0;
        public function __construct(\PDO $pdo) { $this->dbh = $pdo; $this->connected = true; }
        public function query(string $query, mixed $buffered = false) {
            if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query)) $this->writes++;
            return parent::query(...func_get_args());
        }
        public function reconnect() { throw new \RuntimeException('FIXTURE_MUST_NOT_RECONNECT_OUTSIDE_PRIVATE_SOCKET'); }
    };
    DatabaseFactory::set($db);
    MovieService::setDb($db);
    StreamService::setDb($db);
    $rSettings = ['enable_cache' => 1, 'download_images' => 0, 'live_streaming_pass' => 'FIXTURE_ONLY', 'use_https' => 0];
    SettingsManager::set($rSettings);
    $rUserInfo = ['id' => 1, 'member_group_id' => 1];
    $rPermissions = ['is_admin' => 1, 'advanced' => []];
    $_FILES = [];
    if ((int) $pdo->query('SELECT COUNT(*) FROM servers WHERE id=1')->fetchColumn() !== 1) throw new \RuntimeException('INSTALLER_MAIN_SEED_REQUIRED');
    $pdo->exec("UPDATE servers SET server_name='Fixture MAIN',server_ip='127.0.0.1',server_type=0,is_main=1,enabled=1,timeshift_only=0,status=1,http_broadcast_port=8080,https_broadcast_port=8443,rtmp_port=1935,last_check_ago=0 WHERE id=1");
    $rServers = \XcVm\Domain\Server\ServerRepository::getAll(true);
    $pdo->exec("INSERT INTO streams_categories (id,category_type,category_name) VALUES (1,'movie','Fixture category')");
    $pdo->exec("INSERT INTO bouquets (id,bouquet_name,bouquet_channels,bouquet_movies,bouquet_series,bouquet_radios) VALUES (1,'Fixture bouquet','[]','[53]','[]','[]')");
    $pdo->prepare('INSERT INTO streams (id,type,stream_display_name,stream_source,target_container,rating,movie_properties,direct_source,direct_proxy,category_id,`order`) VALUES (53,2,?,?,?,?,?,1,0,?,53)')->execute(['Fixture Movie','["https://fixture.invalid/movie.mp4"]','mp4',7.25,'{"rating":7.25}','[1]']);
    file_put_contents(CACHE_TMP_PATH . 'bouquet_map', igbinary_serialize([53 => [1]]));
    $checks = 0;
    function movieSaveCheck(bool $condition, string $message): void {
        global $checks;
        if (!$condition) throw new \RuntimeException($message);
        $checks++; echo 'PASS ' . $message . PHP_EOL;
    }
    function movieRow(int $id): array {
        global $pdo;
        $query = $pdo->prepare('SELECT * FROM streams WHERE id=?'); $query->execute([$id]);
        return $query->fetch(\PDO::FETCH_ASSOC);
    }
    function saveMovie(array $input): array {
        global $db;
        $result = MovieService::process($input);
        if ($result['status'] !== STATUS_SUCCESS) {
            $code = method_exists($db, 'error') ? (string) $db->error() : '';
            preg_match('/SQLSTATE\[([A-Z0-9]+)\]/', $code, $match);
            throw new \RuntimeException('VALID_MOVIE_SAVE_FAILED_' . ($match[1] ?? (string) $result['status']));
        }
        return $result;
    }
    $base = ['stream_display_name' => 'Fixture Movie', 'stream_source' => 'https://fixture.invalid/movie.mp4',
        'target_container' => 'mp4', 'transcode_profile_id' => '0', 'year' => '2020', 'rating' => '',
        'category_id' => ['1'], 'bouquets' => ['1'], 'server_tree_data' => '[{"id":"source","parent":"#"},{"id":"1","parent":"source"}]',
        'tmdb_id' => '', 'movie_image' => '', 'backdrop_path' => '', 'release_date' => '', 'episode_run_time' => '',
        'youtube_trailer' => '', 'director' => '', 'cast' => '', 'plot' => '', 'country' => '', 'genre' => ''];
    $on = $base + ['edit' => 53, 'direct_source' => '1', 'direct_proxy' => '1'];
    $answer = saveMovie($on);
    $row = movieRow(53);
    movieSaveCheck((int) $answer['data']['insert_id'] === 53 && (int) $row['direct_proxy'] === 1 && (int) $row['direct_source'] === 1, 'Actual SQL edit enables protection on the existing movie without creating a replacement ID');
    movieSaveCheck((float) $row['rating'] === 7.25 && (float) json_decode($row['movie_properties'], true)['rating'] === 7.25, 'An empty edit rating preserves both the numeric SQL rating and movie metadata');
    $cache = igbinary_unserialize(file_get_contents(STREAMS_TMP_PATH . 'stream_53'));
    movieSaveCheck((int) $cache['info']['direct_proxy'] === 1 && isset($cache['servers'][1]), 'The actual saved protection and assigned MAIN are immediately present in the playback cache');
    movieSaveCheck((int) $pdo->query('SELECT COUNT(*) FROM streams_servers WHERE stream_id=53 AND server_id=1')->fetchColumn() === 1, 'A valid protected edit saves exactly one explicit relay assignment');
    $off = array_replace($base, ['edit' => 53, 'direct_source' => '1', 'rating' => '   ']);
    saveMovie($off); $row = movieRow(53); $cache = igbinary_unserialize(file_get_contents(STREAMS_TMP_PATH . 'stream_53'));
    movieSaveCheck((int) $row['direct_proxy'] === 0 && (int) $cache['info']['direct_proxy'] === 0 && (float) $row['rating'] === 7.25, 'Disabling protection succeeds with whitespace metadata and replaces the old protected cache');
    saveMovie(array_replace($on, ['rating' => '0']));
    movieSaveCheck((float) movieRow(53)['rating'] === 0.0, 'An intentional numeric zero rating is saved rather than replaced by the previous rating');

    // Force an actual atomic cache publication failure without changing a live
    // permission or mocking the service's successful SQL write. The next ID is
    // fixture-owned; a directory at that cache filename makes rename fail.
    $next = (int) $pdo->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='streams'")->fetchColumn();
    mkdir(STREAMS_TMP_PATH . 'stream_' . $next, 0700);
    $new = array_replace($base, ['stream_display_name' => 'Fixture New Movie', 'rating' => '5.5', 'direct_source' => '1', 'direct_proxy' => '1']);
    $failed = MovieService::process($new);
    movieSaveCheck($failed['status'] === STATUS_FAILURE && ($failed['data']['error'] ?? '') === 'direct_proxy_cache_failed' && (int) ($failed['data']['insert_id'] ?? 0) === $next, 'A real cache publication failure returns the newly saved movie ID for a safe retry');
    movieSaveCheck((int) $pdo->query('SELECT COUNT(*) FROM streams')->fetchColumn() === 2 && (float) movieRow($next)['rating'] === 5.5, 'Cache failure keeps exactly one saved new movie and its valid numeric metadata');
    rmdir(STREAMS_TMP_PATH . 'stream_' . $next);
    $retry = saveMovie(array_replace($new, ['edit' => $next, 'rating' => '']));
    movieSaveCheck((int) $retry['data']['insert_id'] === $next && (int) $pdo->query('SELECT COUNT(*) FROM streams')->fetchColumn() === 2, 'Retry updates the same saved movie instead of creating a duplicate');
    $cache = igbinary_unserialize(file_get_contents(STREAMS_TMP_PATH . 'stream_' . $next));
    movieSaveCheck((int) $cache['info']['direct_proxy'] === 1 && isset($cache['servers'][1]) && (float) movieRow($next)['rating'] === 5.5, 'Retry restores real protected playback cache while preserving the stored rating');
    movieSaveCheck((int) $pdo->query('SELECT COUNT(*) FROM streams_servers')->fetchColumn() === 2, 'Repeated saves never duplicate relay assignments');

    // Use the same real service, SQL schema and actual cache builder for mass
    // edits. The fixture has no agent and forbids network calls throughout.
    $pdo->exec("INSERT INTO servers (id,server_name,server_ip,server_type,is_main,enabled,timeshift_only,status) VALUES (2,'Fixture LB','127.0.0.2',0,0,1,0,1),(3,'Fixture disabled','127.0.0.3',0,0,0,0,1)");
    $rServers = \XcVm\Domain\Server\ServerRepository::getAll(true);
    foreach ([700 => 1, 701 => 5, 702 => 2] as $id => $type) {
        $pdo->prepare('INSERT INTO streams (id,type,stream_display_name,stream_source,target_container,direct_source,direct_proxy,category_id) VALUES (?,?,?,?,?,0,0,?)')
            ->execute([$id, $type, 'Fixture content ' . $id, '["https://fixture.invalid/content.mp4"]', 'mp4', '[1]']);
    }
    function bulkMovie(array $ids, array $options = []): array {
        return MovieService::massEdit(['streams' => json_encode($ids)] + $options);
    }
    function relayIDs(int $id): array {
        global $pdo;
        $q = $pdo->prepare('SELECT server_id FROM streams_servers WHERE stream_id=? ORDER BY server_id'); $q->execute([$id]);
        return array_map('intval', $q->fetchAll(\PDO::FETCH_COLUMN));
    }
    function movieCache(int $id): array {
        return igbinary_unserialize((string) file_get_contents(STREAMS_TMP_PATH . 'stream_' . $id));
    }
    function bulkSnapshot(): array {
        global $pdo;
        $state = [];
        foreach (['streams', 'streams_servers', 'streams_options', 'bouquets', 'signals'] as $table) {
            $state[$table] = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC);
        }
        foreach (glob(STREAMS_TMP_PATH . 'stream_*') ?: [] as $path) if (is_file($path)) $state['cache'][basename($path)] = hash_file('sha256', $path);
        return $state;
    }
    function rejectBulk(array $ids, array $options, string $error, string $message): void {
        global $db;
        $before = bulkSnapshot(); $writes = $db->writes;
        $answer = bulkMovie($ids, $options);
        movieSaveCheck($answer['status'] === STATUS_INVALID_INPUT && ($answer['data']['error'] ?? '') === $error
            && $db->writes === $writes && bulkSnapshot() === $before, $message);
    }
    $ids = [53, $next];
    $answer = bulkMovie($ids, ['c_direct_proxy' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && array_reduce($ids, fn($ok, $id) => $ok && (int) movieRow($id)['direct_proxy'] === 0 && (int) movieCache($id)['info']['direct_proxy'] === 0, true), 'Mass disable updates every selected movie and immediately removes protection from its playback cache');
    $beforeFlags = array_map(fn($id) => [(int) movieRow($id)['direct_source'], (int) movieRow($id)['direct_proxy']], $ids);
    $answer = bulkMovie($ids, ['c_read_native' => '1', 'read_native' => '1', 'direct_proxy' => '1', 'direct_source' => '1', 'server_tree_data' => 'not-json']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && array_map(fn($id) => [(int) movieRow($id)['direct_source'], (int) movieRow($id)['direct_proxy']], $ids) === $beforeFlags
        && (int) movieRow(53)['read_native'] === 1 && relayIDs(53) === [1], 'Unactivated policy and server fields are ignored while an unrelated activated field is changed');
    $answer = bulkMovie($ids, ['c_direct_source' => '1', 'c_direct_proxy' => '1', 'direct_proxy' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && array_reduce($ids, fn($ok, $id) => $ok && (int) movieRow($id)['direct_proxy'] === 1 && (int) movieRow($id)['direct_source'] === 1
        && (int) movieCache($id)['info']['direct_proxy'] === 1 && isset(movieCache($id)['servers'][1]), true), 'Mass protection enable forces Direct Link on and publishes the selected relay immediately');
    $answer = bulkMovie($ids, ['c_direct_source' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && array_reduce($ids, fn($ok, $id) => $ok && (int) movieRow($id)['direct_source'] === 0 && (int) movieRow($id)['direct_proxy'] === 0
        && (int) movieCache($id)['info']['direct_proxy'] === 0, true), 'Mass Direct Link disable also clears protection and refreshes stale protected caches');
    bulkMovie($ids, ['c_direct_proxy' => '1', 'direct_proxy' => '1']);
    $relay = fn(array $ids): string => json_encode(array_merge([['id' => 'source', 'parent' => '#']], array_map(fn($id) => ['id' => (string) $id, 'parent' => 'source'], $ids)));
    $answer = bulkMovie($ids, ['c_server_tree' => '1', 'server_type' => 'ADD', 'server_tree_data' => $relay([2])]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayIDs(53) === [1, 2] && relayIDs($next) === [1, 2]
        && isset(movieCache(53)['servers'][1], movieCache(53)['servers'][2]), 'Mass ADD preserves existing relays and publishes both selected relay assignments');
    $answer = bulkMovie($ids, ['c_server_tree' => '1', 'server_type' => 'DEL', 'server_tree_data' => $relay([1])]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayIDs(53) === [2] && relayIDs($next) === [2]
        && !isset(movieCache(53)['servers'][1]) && isset(movieCache(53)['servers'][2]), 'Mass DEL validates the final remaining relay and immediately removes deleted cache assignments');
    rejectBulk($ids, ['c_server_tree' => '1', 'server_type' => 'DEL', 'server_tree_data' => $relay([2])], 'direct_proxy_server_required', 'Deleting the last relay is rejected for the whole protected batch before any SQL write');
    rejectBulk($ids, ['c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $relay([])], 'direct_proxy_server_required', 'An empty SET cannot orphan protected movies or change existing data');
    rejectBulk($ids, ['c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $relay([3])], 'direct_proxy_server_invalid', 'A disabled final relay is rejected atomically before any SQL write');
    rejectBulk([53, 702], ['c_direct_proxy' => '1', 'direct_proxy' => '1'], 'direct_proxy_server_required', 'One movie without a relay prevents partial protection activation across the batch');
    foreach ([700, 701] as $notMovie) {
        $before = bulkSnapshot(); $writes = $db->writes;
        $answer = bulkMovie([53, $notMovie], ['c_direct_proxy' => '1']);
        movieSaveCheck($answer['status'] === STATUS_INVALID_INPUT && $db->writes === $writes && bulkSnapshot() === $before, 'Mass movies cannot modify a mixed selection containing another content type ' . $notMovie);
    }
    $answer = bulkMovie($ids, ['c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $relay([1])]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayIDs(53) === [1] && relayIDs($next) === [1]
        && isset(movieCache(53)['servers'][1]) && !isset(movieCache(53)['servers'][2]), 'Mass SET replaces final relays and immediately publishes the new relay cache');

    // Fail the second actual SQL UPDATE after the first has succeeded. A real
    // MariaDB trigger proves the first movie and deferred cache/signals roll back.
    $before = bulkSnapshot();
    $pdo->exec('CREATE TRIGGER fixture_mass_failure BEFORE UPDATE ON streams FOR EACH ROW BEGIN IF NEW.id=' . $next . " AND NEW.direct_proxy=0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FIXTURE_MASS_ROLLBACK'; END IF; END");
    try {
        $answer = bulkMovie($ids, ['c_direct_proxy' => '1']);
        movieSaveCheck($answer['status'] === STATUS_FAILURE && bulkSnapshot() === $before && !$pdo->inTransaction(), 'A real second-movie SQL failure rolls back the entire batch and emits no changed cache or signals');
    } finally {
        $pdo->exec('DROP TRIGGER fixture_mass_failure');
    }
    unlink(STREAMS_TMP_PATH . 'stream_53');
    mkdir(STREAMS_TMP_PATH . 'stream_53', 0700);
    try {
        $answer = bulkMovie($ids, ['c_direct_proxy' => '1']);
        movieSaveCheck($answer['status'] === STATUS_FAILURE && ($answer['data']['error'] ?? '') === 'direct_proxy_cache_failed'
            && array_map('intval', $answer['data']['stream_ids'] ?? []) === [53]
            && (int) movieRow(53)['direct_proxy'] === 0 && (int) movieRow($next)['direct_proxy'] === 0
            && !is_file(STREAMS_TMP_PATH . 'stream_53') && (int) movieCache($next)['info']['direct_proxy'] === 0,
            'A mass cache publication failure reports only failed IDs, keeps committed policy and never leaves an old playable protected cache');
    } finally {
        rmdir(STREAMS_TMP_PATH . 'stream_53');
    }
    $answer = bulkMovie($ids, ['c_direct_proxy' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && (int) movieCache(53)['info']['direct_proxy'] === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM streams WHERE type=2')->fetchColumn() === 3,
        'Retrying a failed bulk cache update refreshes the same movies without creating duplicates');

    // The same actual service/database boundary now covers live mass editing.
    // Origin URLs are synthetic; neither protection nor server edits start a
    // channel implicitly, and explicit restarts are recorded instead of sent.
    $pdo->exec("INSERT INTO streams (id,type,stream_display_name,stream_source,target_container,direct_source,direct_proxy,category_id) VALUES (703,1,'Fixture live second','[\"https://fixture.invalid/live.ts\"]','ts',0,0,'[1]'),(704,1,'Fixture module source','[\"fixturelive://channel\"]','ts',0,0,'[1]'),(705,1,'Fixture live orphan','[\"https://fixture.invalid/orphan.ts\"]','ts',0,0,'[1]')");
    $pdo->exec("UPDATE streams SET target_container='ts',stream_source='[\"https://fixture.invalid/live.ts\"]' WHERE id=700");
    $pdo->exec('INSERT INTO streams_servers (stream_id,server_id,parent_id,on_demand) VALUES (700,1,NULL,0),(703,1,NULL,0),(704,1,NULL,0)');
    function bulkStream(array $ids, array $options = []): array {
        return StreamService::massEdit(['streams' => json_encode($ids)] + $options);
    }
    function rejectBulkStream(array $ids, array $options, string $error, string $message): void {
        global $db;
        $before = bulkSnapshot(); $writes = $db->writes;
        $answer = bulkStream($ids, $options);
        movieSaveCheck($answer['status'] === STATUS_INVALID_INPUT && ($answer['data']['error'] ?? '') === $error
            && $db->writes === $writes && bulkSnapshot() === $before, $message);
    }
    function relayState(int $id): array {
        global $pdo;
        $q = $pdo->prepare('SELECT server_id,parent_id,on_demand FROM streams_servers WHERE stream_id=? ORDER BY server_id'); $q->execute([$id]);
        return array_map(fn($row) => ['id' => (int) $row['server_id'], 'parent' => $row['parent_id'] === null ? null : (int) $row['parent_id'], 'on_demand' => (int) $row['on_demand']], $q->fetchAll(\PDO::FETCH_ASSOC));
    }
    $liveIDs = [700, 703];
    $answer = bulkStream($liveIDs, ['c_direct_proxy' => '1', 'direct_proxy' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && array_reduce($liveIDs, fn($ok, $id) => $ok && (int) movieRow($id)['direct_proxy'] === 1 && (int) movieRow($id)['direct_source'] === 1
        && (int) movieCache($id)['info']['direct_proxy'] === 1 && isset(movieCache($id)['servers'][1]), true), 'Live mass protection enable forces Direct Link and immediately publishes the assigned relay');
    $answer = bulkStream($liveIDs, ['c_read_native' => '1', 'read_native' => '1', 'direct_proxy' => '0', 'server_tree_data' => 'not-json', 'on_demand' => ['2']]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && (int) movieRow(700)['direct_proxy'] === 1 && (int) movieRow(703)['direct_proxy'] === 1
        && (int) movieRow(700)['read_native'] === 1 && relayState(700) === [['id' => 1, 'parent' => null, 'on_demand' => 0]], 'Live unrelated edits ignore unactivated protection, server tree and On Demand controls');
    $answer = bulkStream($liveIDs, ['c_direct_proxy' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && array_reduce($liveIDs, fn($ok, $id) => $ok && (int) movieRow($id)['direct_proxy'] === 0
        && (int) movieCache($id)['info']['direct_proxy'] === 0, true), 'Live mass protection disable immediately replaces every protected playback cache');
    bulkStream($liveIDs, ['c_direct_proxy' => '1', 'direct_proxy' => '1']);
    $answer = bulkStream($liveIDs, ['c_direct_source' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && array_reduce($liveIDs, fn($ok, $id) => $ok && (int) movieRow($id)['direct_source'] === 0 && (int) movieRow($id)['direct_proxy'] === 0
        && (int) movieCache($id)['info']['direct_proxy'] === 0, true), 'Live Direct Link disable also clears protection and refreshes its cached policy');
    bulkStream($liveIDs, ['c_direct_proxy' => '1', 'direct_proxy' => '1']);
    $answer = bulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'ADD', 'server_tree_data' => $relay([2])]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayIDs(700) === [1, 2] && relayIDs(703) === [1, 2]
        && isset(movieCache(700)['servers'][1], movieCache(700)['servers'][2]), 'Live protected ADD preserves existing relays and immediately caches the final assignments');
    $answer = bulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'DEL', 'server_tree_data' => $relay([1])]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayIDs(700) === [2] && relayIDs(703) === [2]
        && !isset(movieCache(700)['servers'][1]) && isset(movieCache(700)['servers'][2]), 'Live protected DEL keeps the remaining relay and removes stale cache assignments');
    rejectBulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'DEL', 'server_tree_data' => $relay([2])], 'direct_proxy_server_required', 'Live DEL cannot remove the last protected relay and writes nothing');
    rejectBulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $relay([])], 'direct_proxy_server_required', 'Live empty SET rejects the whole protected batch before writes');
    rejectBulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $relay([3])], 'direct_proxy_server_invalid', 'Live protected SET rejects a disabled relay before writes');
    rejectBulkStream([700, 705], ['c_direct_proxy' => '1', 'direct_proxy' => '1'], 'direct_proxy_server_required', 'One unassigned live channel prevents partial activation of the whole batch');
    rejectBulkStream([700, 53], ['c_direct_proxy' => '1'], 'direct_proxy_streams_only', 'Live mass edits reject a mixed movie selection without changing any selected row');
    rejectBulkStream([700, 701], ['c_direct_proxy' => '1'], 'direct_proxy_streams_only', 'Live mass edits reject a mixed episode selection before any SQL write');
    $answer = bulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $relay([1])]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayIDs(700) === [1] && relayIDs(703) === [1]
        && isset(movieCache(700)['servers'][1]) && !isset(movieCache(700)['servers'][2]), 'Live protected SET publishes the explicitly selected replacement relay');

    $before = bulkSnapshot();
    $pdo->exec("CREATE TRIGGER fixture_live_mass_failure BEFORE UPDATE ON streams FOR EACH ROW BEGIN IF NEW.id=703 AND NEW.direct_proxy=0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FIXTURE_LIVE_ROLLBACK'; END IF; END");
    try {
        $answer = bulkStream($liveIDs, ['c_direct_proxy' => '1']);
        movieSaveCheck($answer['status'] === STATUS_FAILURE && ($answer['data']['error'] ?? '') === 'direct_proxy_save_failed'
            && bulkSnapshot() === $before && !$pdo->inTransaction(), 'A real second-channel SQL failure rolls back the whole live batch with no cache or queued signals');
    } finally { $pdo->exec('DROP TRIGGER fixture_live_mass_failure'); }
    unlink(STREAMS_TMP_PATH . 'stream_700'); mkdir(STREAMS_TMP_PATH . 'stream_700', 0700);
    try {
        $answer = bulkStream($liveIDs, ['c_direct_proxy' => '1']);
        movieSaveCheck($answer['status'] === STATUS_FAILURE && ($answer['data']['error'] ?? '') === 'direct_proxy_cache_failed'
            && array_map('intval', $answer['data']['stream_ids'] ?? []) === [700]
            && (int) movieRow(700)['direct_proxy'] === 0 && (int) movieRow(703)['direct_proxy'] === 0
            && !is_file(STREAMS_TMP_PATH . 'stream_700') && (int) movieCache(703)['info']['direct_proxy'] === 0,
            'Live cache publication failure reports committed policy and only failed channel IDs without keeping stale playable entries');
    } finally { rmdir(STREAMS_TMP_PATH . 'stream_700'); }
    $answer = bulkStream($liveIDs, ['c_direct_proxy' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && (int) movieCache(700)['info']['direct_proxy'] === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM streams WHERE type=1')->fetchColumn() === 4, 'A repeated live disable repairs its cache without duplicating channels');

    $nested = json_encode([['id' => 'source', 'parent' => '#'], ['id' => '1', 'parent' => 'source'], ['id' => '2', 'parent' => '1']]);
    $answer = bulkStream($liveIDs, ['c_direct_source' => '1', 'c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $nested, 'on_demand' => ['2']]);
    $nestedState = [['id' => 1, 'parent' => null, 'on_demand' => 0], ['id' => 2, 'parent' => 1, 'on_demand' => 1]];
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === $nestedState && relayState(703) === $nestedState
        && (int) movieRow(700)['direct_proxy'] === 0, 'Ordinary unprotected live edits retain hierarchical relay parents and posted On Demand settings');
    $answer = bulkStream($liveIDs, ['c_allow_record' => '1', 'allow_record' => '1', 'server_tree_data' => $relay([1]), 'on_demand' => []]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === $nestedState && (int) movieRow(700)['allow_record'] === 1,
        'Unactivated live server and On Demand inputs cannot flatten an existing hierarchy');
    $pdo->exec('UPDATE streams_servers SET on_demand=1 WHERE stream_id IN (700,703) AND server_id=1');
    $answer = bulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'ADD', 'server_tree_data' => $relay([1]), 'on_demand' => [], 'direct_proxy_add_main_only' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === [['id' => 1, 'parent' => null, 'on_demand' => 1], ['id' => 2, 'parent' => 1, 'on_demand' => 1]],
        'The explicit MAIN-only marker preserves an ordinary nested LB parent and existing On Demand settings without activating protection');
    $answer = bulkStream($liveIDs, ['c_server_tree' => '1', 'server_type' => 'ADD', 'server_tree_data' => $relay([1]), 'on_demand' => []]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === $nestedState,
        'Manual unprotected ADD still updates selected MAIN attributes while preserving the nested LB topology');
    rejectBulkStream($liveIDs, ['c_direct_proxy' => '1', 'direct_proxy' => '1'], 'direct_proxy_server_invalid', 'Protected live activation rejects an unchanged nested topology before writes');
    $answer = bulkStream($liveIDs, ['c_direct_proxy' => '1', 'direct_proxy' => '1', 'c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $relay([1, 2]), 'on_demand' => ['2']]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === [['id' => 1, 'parent' => null, 'on_demand' => 0], ['id' => 2, 'parent' => null, 'on_demand' => 1]]
        && (int) movieCache(700)['info']['direct_proxy'] === 1, 'Explicit live SET may flatten final relays while enabling protection, retaining requested On Demand settings');

    $pdo->exec('UPDATE streams_servers SET on_demand=1 WHERE stream_id IN (700,703) AND server_id=1');
    $protectedAttrs = [['id' => 1, 'parent' => null, 'on_demand' => 1], ['id' => 2, 'parent' => null, 'on_demand' => 1]];
    $mainIntent = ['c_server_tree' => '1', 'server_type' => 'ADD', 'server_tree_data' => $relay([1]), 'on_demand' => [], 'direct_proxy_add_main_only' => '1'];
    $answer = bulkStream($liveIDs, $mainIntent);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === $protectedAttrs && relayState(703) === $protectedAttrs
        && (int) movieCache(700)['servers'][1]['on_demand'] === 1,
        'The explicit MAIN-only ADD marker preserves existing MAIN and LB attributes, including On Demand, in SQL and playback cache');
    foreach ([['server_tree_data' => $relay([2])], ['server_type' => 'SET'], ['server_type' => 'DEL'], ['on_demand' => ['1']]] as $spoofed) {
        rejectBulkStream($liveIDs, array_replace($mainIntent, $spoofed), 'direct_proxy_server_invalid', 'Malformed or spoofed activated MAIN-only marker combinations are rejected before any SQL write');
    }
    $answer = bulkStream($liveIDs, ['direct_proxy_add_main_only' => '1', 'c_allow_record' => '1', 'allow_record' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === $protectedAttrs, 'An inactive MAIN marker does not activate or rewrite server assignments');
    $manualAdd = $mainIntent; unset($manualAdd['direct_proxy_add_main_only']);
    $answer = bulkStream($liveIDs, $manualAdd);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && relayState(700) === [['id' => 1, 'parent' => null, 'on_demand' => 0], ['id' => 2, 'parent' => null, 'on_demand' => 1]]
        && (int) movieCache(700)['servers'][1]['on_demand'] === 0,
        'Ordinary manual ADD without the MAIN-only marker still applies posted attributes to selected existing nodes');

    \XcVm\Core\Module\SourceDriverRegistry::register(new class implements \XcVm\Core\Module\SourceDriverInterface {
        public function schemes(): array { return ['fixturelive']; }
        public function binary(): string { return 'fixture-no-execution'; }
        public function buildArgv(array $ctx): array { throw new \RuntimeException('FIXTURE_DRIVER_MUST_NOT_START'); }
        public function available(int $streamId, string $url): bool { throw new \RuntimeException('FIXTURE_DRIVER_MUST_NOT_PROBE'); }
    });
    rejectBulkStream([700, 704], ['c_direct_proxy' => '1', 'direct_proxy' => '1'], 'source_driver_no_direct', 'Source-driver live channels still refuse direct/protected batch activation before any write');
    rejectBulkStream([704], ['c_llod' => '1', 'llod' => '2'], 'source_driver_no_llod2', 'Source-driver live channels retain the LLOD v2 incompatibility guard');
    rejectBulkStream([704], ['c_server_tree' => '1', 'server_type' => 'ADD', 'server_tree_data' => $relay([2])], 'source_driver_main_only', 'Source-driver live channels cannot feed an LB directly from the origin');
    $answer = bulkStream([704], ['c_llod' => '1', 'llod' => '1', 'c_server_tree' => '1', 'server_type' => 'SET', 'server_tree_data' => $nested, 'on_demand' => ['2']]);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && (int) movieRow(704)['llod'] === 1 && relayState(704) === $nestedState,
        'Source-driver channels still accept MAIN with an LB child and supported LLOD v1');
    movieSaveCheck(\XcVm\Core\Http\ApiClient::$restartRequests === [], 'Policy and topology edits never restart live channels implicitly');
    $answer = bulkStream($liveIDs, ['c_read_native' => '1', 'read_native' => '1', 'restart_on_edit' => '1']);
    movieSaveCheck($answer['status'] === STATUS_SUCCESS && count(\XcVm\Core\Http\ApiClient::$restartRequests) === 1
        && \XcVm\Core\Http\ApiClient::$restartRequests[0]['stream_ids'] === $liveIDs, 'Only an explicit restart control queues the selected live IDs; no network is contacted by the fixture');
    echo json_encode(['accepted' => true, 'checks' => $checks, 'actual_movie_service_and_sql' => true,
        'actual_mass_movie_service_and_sql' => true, 'transactional_bulk_failure' => true,
        'actual_mass_stream_service_and_sql' => true, 'live_topology_and_driver_guards' => true,
        'strict_numeric_columns' => true, 'private_socket_only' => true, 'production_touched' => false]) . PHP_EOL;
}
