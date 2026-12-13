<?php
declare(strict_types=1);

/** Read-only MAIN assignment preflight. JSON contains counts, never provider data. */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL);
$options = getopt('', ['app-root:', 'server-id:', 'output:']);
$serverId = filter_var($options['server-id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
$root = isset($options['app-root']) && is_string($options['app-root']) ? realpath($options['app-root']) : false;
if ($root === false || $serverId === false || $serverId === null) {
	fwrite(STDERR, "HORUS_SOURCE_AUDIT_ARGUMENTS\n");
	exit(2);
}
$source = is_file($root . '/bootstrap.php') ? $root : $root . '/panel/src';
if (!is_file($source . '/bootstrap.php') || !is_file($source . '/vendor/autoload.php')) {
	fwrite(STDERR, "HORUS_SOURCE_AUDIT_APPLICATION\n");
	exit(2);
}
$database = null;
// Also suppress output if an older database bootstrap exits instead of throwing.
ob_start(static fn(string $buffer): string => '');
try {
	require_once $source . '/bootstrap.php';
	XC_Bootstrap::boot(\XcVm\Core\Enum\BootContext::Minimal);
	$database = \XcVm\Infrastructure\Database\DatabaseFactory::open();
	if (!$database->query('START TRANSACTION READ ONLY;')) {
		throw new RuntimeException('HORUS_SOURCE_AUDIT_DATABASE');
	}
	if (!$database->query('SELECT `id`, `is_main` FROM `servers` WHERE `id` = ?;', $serverId) || !($server = $database->get_row())) {
		throw new RuntimeException('HORUS_SOURCE_AUDIT_SERVER');
	}
	// MAIN can deliver Direct Link records without a streams_servers assignment.
	// Its local strict viewer policy is global, so those records must block the
	// preflight too; never report ready then break an unassigned direct library.
	$sql = 'SELECT DISTINCT s.`id`, s.`type`, t.`type_key`, s.`stream_source`, s.`direct_source`, s.`direct_proxy`, s.`custom_ffmpeg`, s.`llod` FROM `streams` s INNER JOIN `streams_types` t ON t.`type_id` = s.`type` LEFT JOIN `streams_servers` ss ON ss.`stream_id` = s.`id` WHERE ss.`server_id` = ? OR s.`tv_archive_server_id` = ? OR s.`vframes_server_id` = ? OR (? = 1 AND (s.`direct_source` = 1 OR s.`direct_proxy` = 1)) ORDER BY s.`id`;';
	if (!$database->query($sql, $serverId, $serverId, $serverId, !empty($server['is_main']) ? 1 : 0)) {
		throw new RuntimeException('HORUS_SOURCE_AUDIT_DATABASE');
	}
	$rows = $database->get_raw_rows();
	if (!is_array($rows)) {
		throw new RuntimeException('HORUS_SOURCE_AUDIT_DATABASE');
	}
	$report = \XcVm\Streaming\Codec\SourceProtection::readiness($rows, $serverId);
	$report['generated_at'] = time();
	$database->query('ROLLBACK;');
	$database->close_mysql();
	$database = null;
	ob_end_clean();
	$json = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
	if (isset($options['output'])) {
		$output = $options['output'];
		if (!is_string($output) || !str_starts_with($output, '/') || realpath(dirname($output)) !== dirname($output) || is_link($output)) {
			throw new RuntimeException('HORUS_SOURCE_AUDIT_OUTPUT');
		}
		if (!\XcVm\Core\Util\AtomicFile::write($output, $json, 0600)) {
			throw new RuntimeException('HORUS_SOURCE_AUDIT_OUTPUT');
		}
	}
	echo $json;
	exit($report['source_protection_ready'] ? 0 : 3);
} catch (Throwable $error) {
	if ($database !== null) {
		try {
			$database->query('ROLLBACK;');
			$database->close_mysql();
		} catch (Throwable $ignored) {
		}
	}
	if (ob_get_level() > 0) {
		ob_end_clean();
	}
	// PDO/kernel exceptions may contain connection data. None is printed here.
	fwrite(STDERR, "HORUS_SOURCE_AUDIT_FAILED\n");
	exit(1);
}
