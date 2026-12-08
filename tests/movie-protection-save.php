<?php
declare(strict_types=1);

namespace XcVm\Core\Http {
    final class ApiClient {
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
        public function __construct(\PDO $pdo) { $this->dbh = $pdo; $this->connected = true; }
        public function reconnect() { throw new \RuntimeException('FIXTURE_MUST_NOT_RECONNECT_OUTSIDE_PRIVATE_SOCKET'); }
    };
    DatabaseFactory::set($db);
    MovieService::setDb($db);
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
    echo json_encode(['accepted' => true, 'checks' => $checks, 'actual_movie_service_and_sql' => true,
        'strict_numeric_columns' => true, 'private_socket_only' => true, 'production_touched' => false]) . PHP_EOL;
}
