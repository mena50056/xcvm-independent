<?php
declare(strict_types=1);

// Real single-content services with only their external boundaries replaced.
// Any SQL beyond the edit's row read fails immediately; there is no database,
// source request, worker, credential file or persistent state in this fixture.
namespace XcVm\Core\Auth {
    final class Authorization {
        public static function dropFfmpegArguments(array $data): array { return $data; }
        public static function check($kind, $permission): bool { return true; }
    }
}
namespace XcVm\Core\Validation {
    final class InputValidator {
        public static function validate($operation, $data): bool { return true; }
    }
}
namespace XcVm\Core\Util {
    final class AdminHelpers {
        public static function overwriteData($old, $posted): array { return array_replace($old, $posted); }
    }
}
namespace XcVm\Core\Database {
    final class QueryHelper {
        public static function verifyPostTable($table, $data): array { return array_replace($GLOBALS['proxy_fixture_row'], $data); }
    }
}
namespace XcVm\Domain\Server {
    final class ServerRepository {
        public static array $servers = [];
        public static function getAll(): array { return self::$servers; }
    }
}
namespace {
    require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
    use XcVm\Domain\Stream\DirectProxyConfig;
    use XcVm\Domain\Stream\StreamService;
    use XcVm\Domain\Vod\MovieService;
    use XcVm\Domain\Vod\EpisodeService;
    use XcVm\Domain\Server\ServerRepository;

    $checks = 0;
    function proxyCheck(bool $condition, string $message): void {
        global $checks;
        if (!$condition) throw new RuntimeException($message);
        $checks++;
    }
    $off = ['direct_source' => 0, 'direct_proxy' => 0, 'name' => 'unchanged'];
    proxyCheck(DirectProxyConfig::normalize($off) === $off, 'Disabled protection never enables direct source or changes other fields');
    proxyCheck(DirectProxyConfig::normalize(['direct_source' => 0, 'direct_proxy' => 1]) === ['direct_source' => 1, 'direct_proxy' => 1], 'Protection implies direct-source mode on the server');
    proxyCheck(DirectProxyConfig::validate($off, null, []) === null, 'Unprotected content does not require a relay server');
    $flags = ['direct_source' => 1, 'direct_proxy' => 1];
    $servers = [1 => ['id' => 1, 'enabled' => 1, 'server_type' => 0, 'timeshift_only' => 0, 'server_online' => 0],
                2 => ['id' => 2, 'enabled' => 1, 'server_type' => 0, 'timeshift_only' => 0, 'server_online' => 1]];
    $root = ['id' => 'source', 'parent' => '#'];
    $one = ['id' => '1', 'parent' => 'source'];
    proxyCheck(DirectProxyConfig::validate($flags, [$root, $one], $servers) === null, 'A selected enabled streaming server remains valid during a temporary outage');
    proxyCheck(DirectProxyConfig::validate($flags, [$one, ['id' => 2, 'parent' => 'source']], $servers) === null, 'Multiple explicitly selected streaming servers are retained');
    foreach ([null, [], [$root]] as $empty) proxyCheck(DirectProxyConfig::validate($flags, $empty, $servers) === 'direct_proxy_server_required', 'Protection without any assigned server is rejected');
    foreach ([
        [['id' => '999', 'parent' => 'source']],
        [['id' => '1', 'parent' => '2']],
        [$one, $one],
        [['id' => '01', 'parent' => 'source']],
        [['id' => '2147483648', 'parent' => 'source']],
        [['id' => true, 'parent' => 'source']],
        [['id' => ['1'], 'parent' => 'source']],
        [['id' => 'offline', 'parent' => '#']],
        ['not a node'],
    ] as $invalid) proxyCheck(DirectProxyConfig::validate($flags, $invalid, $servers) === 'direct_proxy_server_invalid', 'Unknown, nested, duplicate or malformed assignments cannot enable protection');
    foreach ([['enabled' => 0], ['server_type' => 1], ['timeshift_only' => 1]] as $ineligible) {
        $changed = $servers; $changed[1] = array_replace($changed[1], $ineligible);
        proxyCheck(DirectProxyConfig::validate($flags, [$one], $changed) === 'direct_proxy_server_invalid', 'Disabled, proxy-only or archive-only servers cannot relay this content');
    }

    proxyCheck(DirectProxyConfig::finalServers([2, 1]) === [2, 1], 'An inactive bulk server field preserves saved relay order');
    proxyCheck(DirectProxyConfig::finalServers([2, 1], [$root, $one], 'ADD') === [2, 1], 'ADD does not duplicate or replace an existing relay');
    proxyCheck(DirectProxyConfig::finalServers([2], [$one], 'ADD') === [2, 1], 'ADD retains saved LBs before explicitly added relays');
    proxyCheck(DirectProxyConfig::finalServers([2, 1], [$root, $one], 'SET') === [1], 'SET uses only the explicitly selected final relays');
    proxyCheck(DirectProxyConfig::finalServers([2, 1], [$one], 'DEL') === [2], 'DEL removes only selected relays');
    proxyCheck(DirectProxyConfig::finalServers([1], [$one], 'DEL') === [], 'Removing the last relay produces an empty final assignment for eligibility validation');
    foreach ([['BAD', [$one]], ['SET', null], ['ADD', [$one, $one]],
              ['SET', [['id' => '2', 'parent' => '1']]], ['DEL', [['id' => true, 'parent' => 'source']]],
              ['SET', [['id' => '01', 'parent' => 'source']]], ['ADD', ['not a node']]] as [$mode, $tree]) {
        try {
            DirectProxyConfig::finalServers([1], $tree, $mode);
            throw new RuntimeException('MALFORMED_BULK_ASSIGNMENT_ACCEPTED');
        } catch (\InvalidArgumentException $error) {
            proxyCheck($error->getMessage() === 'direct_proxy_server_invalid', 'Malformed bulk operations fail closed before changing assignments');
        }
    }

    define('STATUS_INVALID_INPUT', 428);
    final class DirectProxySpyDb extends \XcVm\Core\Database\DatabaseHandler {
        public array $queries = [];
        public function __construct() {}
        public function query(string $query, mixed $buffered = false) {
            $this->queries[] = $query;
            if (!preg_match('/^SELECT \* FROM `streams` WHERE `id` = \?;$/D', $query)) throw new RuntimeException('SQL_BEFORE_PROTECTION_VALIDATION');
            return true;
        }
        public function get_raw_row(): ?array { return $GLOBALS['proxy_fixture_row']; }
    }
    $GLOBALS['proxy_fixture_row'] = ['id' => 53, 'type' => 2, 'direct_source' => 0, 'direct_proxy' => 0,
        'stream_source' => '["https://fixture.invalid/movie.mp4"]', 'stream_display_name' => 'Fixture', 'transcode_profile_id' => 0, 'year' => 2020];
    $before = $GLOBALS['proxy_fixture_row'];
    $rSettings = [];
    $input = ['edit' => 53, 'direct_proxy' => '1', 'stream_display_name' => 'Fixture', 'stream_source' => 'https://fixture.invalid/movie.mp4',
        'year' => '2020', 'transcode_profile_id' => 0, 'series' => 7, 'season_num' => 1, 'episode' => 1];
    foreach ([StreamService::class, MovieService::class, EpisodeService::class] as $service) {
        foreach ([['[]', $servers, 'direct_proxy_server_required'],
                  ['not-json', $servers, 'direct_proxy_server_required'],
                  ['[{"id":"1","parent":"source"}]', [], 'direct_proxy_server_invalid'],
                  ['[{"id":"1","parent":"2"}]', $servers, 'direct_proxy_server_invalid']] as [$tree, $available, $error]) {
            $db = new DirectProxySpyDb(); $service::setDb($db); ServerRepository::$servers = $available;
            $result = $service::process($input + ['server_tree_data' => $tree]);
            proxyCheck($result === ['status' => STATUS_INVALID_INPUT, 'data' => ['error' => $error]], $service . ' returns an explicit protection/server error');
            proxyCheck(count($db->queries) === 1 && $GLOBALS['proxy_fixture_row'] === $before, $service . ' rejects invalid protection before any SQL write or other content change');
        }
    }
    echo 'PASS: ' . $checks . " per-content proxy normalization, bulk final assignments, server eligibility and actual-service prewrite checks\n";
}
