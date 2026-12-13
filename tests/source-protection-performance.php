<?php
declare(strict_types=1);

/** Benchmark MAIN metadata sealing only; never fetch or relay media. */
use XcVm\Core\Util\AtomicFile;
use XcVm\Streaming\Codec\SourceProtection;

function requirePerformance(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function usagePerformance(): ?array {
	if (!function_exists('getrusage')) {
		return null;
	}
	$value = getrusage();
	return ['user' => (float) $value['ru_utime.tv_sec'] + $value['ru_utime.tv_usec'] / 1000000, 'system' => (float) $value['ru_stime.tv_sec'] + $value['ru_stime.tv_usec'] / 1000000];
}

function elapsedPerformance(int $started, ?array $usage, int $count): array {
	$wall = (hrtime(true) - $started) / 1000000000;
	$ended = usagePerformance();
	$user = $usage !== null && $ended !== null ? $ended['user'] - $usage['user'] : null;
	$system = $usage !== null && $ended !== null ? $ended['system'] - $usage['system'] : null;
	return ['wall_seconds' => round($wall, 6), 'cpu_user_seconds' => $user === null ? null : round($user, 6), 'cpu_system_seconds' => $system === null ? null : round($system, 6), 'cpu_total_seconds' => $user === null || $system === null ? null : round($user + $system, 6), 'milliseconds_per_descriptor' => round($wall * 1000 / $count, 6), 'descriptors_per_second' => $wall > 0 ? round($count / $wall, 2) : null];
}

function createPerformanceKey(?int $serverId): string {
	$directory = SourceProtection::directory($serverId);
	requirePerformance(is_dir($directory) || mkdir($directory, 0700, true), 'key directory creation');
	$key = random_bytes(32);
	$kid = substr(hash('sha256', $key), 0, 16);
	requirePerformance(file_put_contents($directory . '/' . $kid . '.key', $key, LOCK_EX) === 32, 'key write');
	requirePerformance(chmod($directory . '/' . $kid . '.key', 0600), 'key mode');
	requirePerformance(file_put_contents($directory . '/active', $kid . "\n", LOCK_EX) === 17, 'active write');
	requirePerformance(chmod($directory . '/active', 0600), 'active mode');
	requirePerformance((fileperms($directory) & 0777) === 0700, 'key directory mode');
	requirePerformance((fileperms($directory . '/' . $kid . '.key') & 0777) === 0600, 'key file mode');
	requirePerformance((fileperms($directory . '/active') & 0777) === 0600, 'active file mode');
	if (function_exists('sodium_memzero')) {
		sodium_memzero($key);
	}
	return $directory;
}

function cachePerformance(string $directory): array {
	$files = glob($directory . '/cache/*.uri') ?: [];
	sort($files, SORT_STRING);
	$out = [];
	foreach ($files as $file) {
		clearstatcache(true, $file);
		$stat = lstat($file);
		requirePerformance(is_array($stat) && ($stat['mode'] & 0777) === 0600 && !is_link($file), 'cache file mode');
		$out[$file] = [$stat['ino'], $stat['mtime'], $stat['size']];
	}
	return $out;
}

function descriptorPerformance(int $index): array {
	// Deliberately synthetic canaries. These values never leave this process.
	return [
		'url' => 'https://fixture.invalid/source-perf-user/source-perf-secret/' . $index . '.ts?token=synthetic-' . $index,
		'fetch' => ['headers' => "Authorization: Bearer synthetic-perf-header\r\nX-Fixture: " . $index . "\r\n", 'user_agent' => 'Synthetic performance agent', 'cookies' => 'fixture=synthetic-perf-cookie;path=/;domain=;', 'http_proxy' => 'http://fixture-user:synthetic-proxy-secret@127.0.0.1:19001'],
	];
}

function benchmarkPerformance(string $name, ?int $serverId, int $count): array {
	$directory = createPerformanceKey($serverId);
	$before = cachePerformance($directory);
	requirePerformance($before === [], 'cold cache must start empty');
	$hashes = [];
	$totalBytes = 0;
	$usage = usagePerformance();
	$started = hrtime(true);
	for ($i = 0; $i < $count; $i++) {
		$descriptor = descriptorPerformance($i);
		$token = SourceProtection::seal($descriptor['url'], $descriptor['fetch'], $serverId);
		requirePerformance(str_starts_with($token, 'horus://v1/') && !str_contains($token, 'fixture.invalid') && !str_contains($token, 'source-perf-secret') && !str_contains($token, 'synthetic-perf-header'), 'opaque ciphertext');
		$hashes[] = hash('sha256', $token, true);
		$totalBytes += strlen($token);
	}
	$cold = elapsedPerformance($started, $usage, $count);
	$cache = cachePerformance($directory);
	requirePerformance(count($cache) === $count, 'one cache record per descriptor');
	$usage = usagePerformance();
	$started = hrtime(true);
	for ($i = 0; $i < $count; $i++) {
		$descriptor = descriptorPerformance($i);
		$token = SourceProtection::seal($descriptor['url'], $descriptor['fetch'], $serverId);
		requirePerformance(hash_equals($hashes[$i], hash('sha256', $token, true)), 'warm ciphertext must stay identical');
	}
	$warm = elapsedPerformance($started, $usage, $count);
	$after = cachePerformance($directory);
	requirePerformance($after === $cache, 'warm sealing must not create or rewrite cache records');
	return ['case' => $name, 'count' => $count, 'cold' => $cold, 'warm' => $warm, 'total_cipher_uri_bytes' => $totalBytes, 'cache_files_after_cold' => count($cache), 'cache_files_after_warm' => count($after), 'identical_warm_tokens' => true, 'warm_cache_unchanged' => true];
}

function cleanupPerformance(string $directory, string $parent): void {
	// The benchmark deletes only the unique directory which it created itself.
	requirePerformance(dirname($directory) === $parent && str_starts_with(basename($directory), 'horus-source-perf-') && realpath($directory) === $directory && !is_link($directory), 'owned temporary directory');
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) {
		if ($file->isDir() && !$file->isLink()) {
			requirePerformance(rmdir($file->getPathname()), 'temporary directory cleanup');
		} else {
			requirePerformance(unlink($file->getPathname()), 'temporary file cleanup');
		}
	}
	requirePerformance(rmdir($directory), 'temporary root cleanup');
}

if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux') {
	fwrite(STDERR, "HORUS_SOURCE_PERFORMANCE_REQUIRES_LINUX_CLI\n");
	exit(2);
}
$options = getopt('', ['count:', 'output:']);
$count = filter_var($options['count'] ?? 1000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
if ($count === false) {
	fwrite(STDERR, "HORUS_SOURCE_PERFORMANCE_ARGUMENTS\n");
	exit(2);
}
$oldDirectory = getenv('HORUS_SOURCE_KEY_DIR');
$oldMask = umask(0077);
$parent = realpath(sys_get_temp_dir());
$temporary = null;
try {
	require_once dirname(__DIR__) . '/panel/src/vendor/autoload.php';
	requirePerformance(is_string($parent) && $parent !== '' && function_exists('openssl_encrypt'), 'local benchmark environment');
	$temporary = $parent . '/horus-source-perf-' . bin2hex(random_bytes(12));
	requirePerformance(mkdir($temporary, 0700), 'private temporary root');
	putenv('HORUS_SOURCE_KEY_DIR=' . $temporary);
	if (!defined('SERVER_ID')) {
		define('SERVER_ID', 1);
	}
	$cases = [benchmarkPerformance('MAIN_local_source_descriptors', null, $count), benchmarkPerformance('MAIN_seals_for_LB_target', 22, $count)];
	$report = ['accepted' => true, 'production_access' => false, 'external_fetches' => 0, 'database_connections' => 0, 'media_relay_bytes' => 0, 'measurement_scope' => 'MAIN source metadata sealing and stable ciphertext cache only; excludes media delivery, FFmpeg and database work', 'php_version' => PHP_VERSION, 'count_per_case' => $count, 'cases' => $cases, 'temporary_fixture_removed' => false];
	cleanupPerformance($temporary, $parent);
	$temporary = null;
	$report['temporary_fixture_removed'] = true;
	$json = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
	if (isset($options['output'])) {
		$output = $options['output'];
		requirePerformance(is_string($output) && str_starts_with($output, '/') && realpath(dirname($output)) === dirname($output) && !is_link($output), 'private output path');
		requirePerformance(AtomicFile::write($output, $json, 0600), 'private output write');
	}
	echo $json;
} catch (Throwable $error) {
	// Diagnostic payloads intentionally contain neither sources nor key material.
	fwrite(STDERR, "HORUS_SOURCE_PERFORMANCE_FAILED\n");
	$status = 1;
} finally {
	putenv($oldDirectory === false ? 'HORUS_SOURCE_KEY_DIR' : 'HORUS_SOURCE_KEY_DIR=' . $oldDirectory);
	if ($temporary !== null && is_string($parent)) {
		try {
			cleanupPerformance($temporary, $parent);
		} catch (Throwable $ignored) {
			$status = 1;
		}
	}
	umask($oldMask);
}
exit($status ?? 0);
