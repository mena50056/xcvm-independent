<?php

namespace XcVm\Streaming\Codec;

use RuntimeException;
use XcVm\Core\Process\ProcessRunner;
use XcVm\Core\Util\StreamUtils;

/**
 * Node-bound source descriptors consumed inside the protected libavformat build.
 *
 * Opt-in is an `active` key id file, never a database migration. MAIN has a
 * separate nodes/<id> key directory for each protected LB. The database remains
 * the administrator's original source; runtime commands and replicas contain
 * only authenticated ciphertext. This is concealment, not protection from root
 * on the machine which decrypts the descriptor.
 */
final class SourceProtection {
	private const SECRET_ARGUMENTS = ['user_agent', 'headers', 'cookie', 'proxy'];
	private const MAX_DESCRIPTOR = 32768;
	private static array $keys = [];
	private static array $capabilities = [];

	/** No active marker means existing behaviour, including existing processes. */
	public static function enabled(?int $serverId = null): bool {
		return @lstat(self::directory($serverId) . '/active') !== false;
	}

	public static function isProtected(string $url): bool {
		return str_starts_with(strtolower($url), 'horus:');
	}

	/** The key directory is configuration, not a secret command-line argument. */
	public static function directory(?int $serverId = null): string {
		$base = getenv('HORUS_SOURCE_KEY_DIR');
		$base = is_string($base) && $base !== '' ? rtrim($base, '/') : '/etc/horus/source-keys';
		if ($base === '' || $base[0] !== '/' || str_contains($base, "\0")) {
			throw new RuntimeException('HORUS_SOURCE_KEY_DIRECTORY');
		}
		if ($serverId !== null && $serverId > 0 && (!defined('SERVER_ID') || $serverId !== (int) SERVER_ID)) {
			return $base . '/nodes/' . $serverId;
		}
		return $base;
	}

	/**
	 * Seal the resolved source and secret fetch options together. Cache the random
	 * ciphertext by a keyed descriptor fingerprint: repeated R2 resyncs must not
	 * generate fresh tokens/ETags or restart an unchanged producer.
	 *
	 * @param array{headers?:string,user_agent?:string,cookies?:string,http_proxy?:string} $fetch
	 */
	public static function seal(string $url, array $fetch = [], ?int $serverId = null, ?string $extension = null): string {
		// Mounted media and local subtitles are not network-origin descriptors.
		// Keep the same local-file bypass as input() and formattedInput().
		if (self::localSource($url)) {
			return $url;
		}
		if (self::isProtected($url)) {
			self::validateToken($url, $serverId);
			return $url;
		}
		if (!self::enabled($serverId)) {
			return $url;
		}
		if (!preg_match('#^https?://#i', $url) || !filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\x00-\x20\x7f]/', $url)) {
			throw new RuntimeException('HORUS_SOURCE_UNSUPPORTED');
		}
		[$kid, $key, $directory] = self::activeKey($serverId);
		$plain = 'HRS1';
		foreach ([1 => $url, 2 => $fetch['headers'] ?? '', 3 => $fetch['user_agent'] ?? '', 4 => $fetch['cookies'] ?? '', 5 => $fetch['http_proxy'] ?? ''] as $tag => $value) {
			if (!is_string($value) || strlen($value) > 32768 || str_contains($value, "\0")) {
				throw new RuntimeException('HORUS_SOURCE_DESCRIPTOR');
			}
			if ($value !== '') {
				$plain .= chr($tag) . pack('N', strlen($value)) . $value;
			}
		}
		if (strlen($plain) > self::MAX_DESCRIPTOR) {
			throw new RuntimeException('HORUS_SOURCE_DESCRIPTOR');
		}
		$extension ??= pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION);
		$extension = preg_match('/^[a-zA-Z0-9]{1,8}\z/', $extension) ? strtolower($extension) : 'ts';
		$cacheDir = $directory . '/cache';
		if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700) && !is_dir($cacheDir)) {
			throw new RuntimeException('HORUS_SOURCE_CACHE');
		}
		self::checkDirectory($cacheDir);
		$name = $cacheDir . '/' . $kid . '-' . hash_hmac('sha256', $extension . "\0" . $plain, $key) . '.uri';
		$handle = @fopen($name, 'x+b');
		if (is_resource($handle)) {
			@chmod($name, 0600);
		} else {
			self::checkFile($name);
			$handle = @fopen($name, 'r+b');
		}
		if (!is_resource($handle) || !flock($handle, LOCK_EX)) {
			if (is_resource($handle)) {
				fclose($handle);
			}
			throw new RuntimeException('HORUS_SOURCE_CACHE');
		}
		try {
			$opened = fstat($handle);
			$named = self::checkFile($name);
			if (!is_array($opened) || $opened['ino'] !== $named['ino'] || $opened['dev'] !== $named['dev']) {
				throw new RuntimeException('HORUS_SOURCE_CACHE');
			}
			$kept = stream_get_contents($handle);
			if (is_string($kept) && $kept !== '') {
				self::validateToken($kept, $serverId);
				return $kept;
			}
			$nonce = random_bytes(12);
			$tag = '';
			$cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'horus:v1:' . $kid, 16);
			if (!is_string($cipher) || strlen($tag) !== 16) {
				throw new RuntimeException('HORUS_SOURCE_CRYPTO');
			}
			$token = 'horus://v1/' . $kid . '/' . rtrim(strtr(base64_encode($nonce . $cipher . $tag), '+/', '-_'), '=') . '/source.' . $extension;
			if (fwrite($handle, $token) !== strlen($token) || !fflush($handle)) {
				throw new RuntimeException('HORUS_SOURCE_CACHE');
			}
			return $token;
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	/** Prepare a source and retain only non-secret configured fetch arguments. */
	public static function input(string $url, array $arguments, ?int $serverId = null): array {
		if (self::localSource($url) || (!self::enabled($serverId) && !self::isProtected($url))) {
			return ['url' => $url, 'arguments' => $arguments, 'protected' => false];
		}
		$keyed = array_column($arguments, null, 'argument_key');
		foreach ($arguments as $argument) {
			if (!in_array($argument['argument_key'] ?? '', self::SECRET_ARGUMENTS, true) && preg_match('/(?:^|\s)-(?:headers|cookies|user_agent|http_proxy|referer)(?:\s|\z)/', (string) ($argument['argument_cmd'] ?? ''))) {
				throw new RuntimeException('HORUS_SOURCE_UNSUPPORTED_FETCH_OPTION');
			}
		}
		$fetch = [
			'headers' => (string) ($keyed['headers']['value'] ?? ''),
			'user_agent' => (string) ($keyed['user_agent']['value'] ?? $keyed['user_agent']['argument_default_value'] ?? ''),
			'cookies' => empty($keyed['cookie']['value']) ? '' : StreamUtils::fixCookie((string) $keyed['cookie']['value']),
			'http_proxy' => empty($keyed['proxy']['value']) ? '' : StreamUtils::proxyURL((string) $keyed['proxy']['value']),
		];
		if (self::isProtected($url) && array_filter($fetch, static fn(string $value): bool => $value !== '') !== []) {
			throw new RuntimeException('HORUS_SOURCE_EXTERNAL_CREDENTIALS');
		}
		return [
			'url' => self::seal($url, $fetch, $serverId),
			'arguments' => array_values(array_filter($arguments, static fn(array $argument): bool => !in_array($argument['argument_key'] ?? '', self::SECRET_ARGUMENTS, true))),
			'protected' => true,
		];
	}

	/** Seal the public FFprobe helper's already-formatted, shell-quoted options. */
	public static function formattedInput(string $url, array $formatted, ?int $serverId = null): array {
		if (self::localSource($url) || (!self::enabled($serverId) && !self::isProtected($url))) {
			return ['url' => $url, 'options' => implode(' ', $formatted), 'protected' => false];
		}
		$tokens = self::tokens(implode(' ', $formatted));
		$fetch = [];
		$remaining = [];
		$keys = ['-headers' => 'headers', '-user_agent' => 'user_agent', '-cookies' => 'cookies', '-http_proxy' => 'http_proxy'];
		for ($i = 0; $i < count($tokens); $i++) {
			$option = $tokens[$i];
			if (isset($keys[$option]) || $option === '-referer') {
				if (!isset($tokens[$i + 1])) {
					throw new RuntimeException('HORUS_SOURCE_FETCH_OPTIONS');
				}
				$value = $tokens[++$i];
				if ($option === '-referer') {
					$fetch['headers'] = ($fetch['headers'] ?? '') . 'Referer: ' . $value . "\r\n";
				} else {
					$fetch[$keys[$option]] = $value;
				}
			} else {
				$remaining[] = escapeshellarg($option);
			}
		}
		if (self::isProtected($url) && array_filter($fetch, static fn(string $value): bool => $value !== '') !== []) {
			throw new RuntimeException('HORUS_SOURCE_EXTERNAL_CREDENTIALS');
		}
		return ['url' => self::seal($url, $fetch, $serverId), 'options' => implode(' ', $remaining), 'protected' => true];
	}

	/** Protect a fanout proxy config; its HTTP credentials must not stay outside. */
	public static function sourceConfig(array $source, ?int $serverId = null): array {
		$urls = (array) ($source['urls'] ?? []);
		$protected = self::enabled($serverId) || array_filter($urls, static fn($url): bool => is_string($url) && self::isProtected($url)) !== [];
		if (!$protected) {
			return $source;
		}
		$headers = $source['headers'] ?? '';
		if (is_array($headers)) {
			if (array_filter($headers, static fn($header): bool => !is_string($header)) !== []) {
				throw new RuntimeException('HORUS_SOURCE_FETCH_OPTIONS');
			}
			$headers = $headers === [] ? '' : implode("\r\n", $headers) . "\r\n";
		}
		if (!is_string($headers)) {
			throw new RuntimeException('HORUS_SOURCE_FETCH_OPTIONS');
		}
		$fetch = ['headers' => $headers, 'user_agent' => (string) ($source['ua'] ?? ''), 'cookies' => empty($source['cookie']) ? '' : StreamUtils::fixCookie((string) $source['cookie']), 'http_proxy' => empty($source['proxy']) ? '' : StreamUtils::proxyURL((string) $source['proxy'])];
		$source['urls'] = array_map(static fn(string $url): string => self::isProtected($url) ? self::seal($url, [], $serverId) : self::seal($url, $fetch, $serverId), $urls);
		foreach (['ua', 'cookie', 'proxy'] as $name) {
			$source[$name] = '';
		}
		$source['headers'] = [];
		return $source;
	}

	/** R2 data keeps only node-bound descriptors for remote HTTP(S) inputs. */
	public static function record(array $record, int $serverId): array {
		if (!self::enabled($serverId)) {
			return $record;
		}
		$row = $record['stream'];
		$arguments = (array) ($record['options'] ?? []);
		try {
			self::assertStreamSupported($row, $serverId);
		} catch (RuntimeException $error) {
			// A later unsupported assignment must not leak its input, nor stop
			// every other stream in the node's replica page from synchronizing.
			$record['stream']['stream_source'] = '[]';
			$record['stream']['custom_ffmpeg'] = '';
			$record['stream']['external_push'] = '[]';
			$record['options'] = array_values(array_filter($arguments, static fn(array $argument): bool => !in_array($argument['argument_key'] ?? '', self::SECRET_ARGUMENTS, true)));
			$record['runtime'] = ['kind' => 'other', 'source' => null];
			error_log($error->getMessage() === 'SOURCE_PROTECTION_REQUIRES_RELAY' ? 'SOURCE_PROTECTION_REQUIRES_RELAY' : 'HORUS_SOURCE_MODE_UNSUPPORTED');
			return $record;
		}
		$urls = json_decode((string) ($row['stream_source'] ?? '[]'), true, 32, JSON_THROW_ON_ERROR);
		if (!is_array($urls) || !array_is_list($urls)) {
			throw new RuntimeException('HORUS_SOURCE_DESCRIPTOR');
		}
		foreach ($urls as &$url) {
			if (!is_string($url)) {
				throw new RuntimeException('HORUS_SOURCE_DESCRIPTOR');
			}
			// Local VOD/mounted paths are not provider URLs and need no network protocol.
			if (str_starts_with($url, '/') || str_starts_with($url, 's:')) {
				continue;
			}
			$url = self::input($url, $arguments, $serverId)['url'];
		}
		unset($url);
		$record['stream']['stream_source'] = json_encode($urls, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$record['stream']['external_push'] = '[]';
		$record['options'] = array_values(array_filter($arguments, static fn(array $argument): bool => !in_array($argument['argument_key'] ?? '', self::SECRET_ARGUMENTS, true)));
		if (is_array($record['runtime']['source'] ?? null)) {
			$record['runtime']['source'] = self::sourceConfig($record['runtime']['source'], $serverId);
		}
		return $record;
	}

	/** Explicit activation audit: never silently convert a direct source to relay. */
	public static function readiness(array $rows, int $serverId): array {
		$counts = ['assigned' => count($rows), 'direct_redirect' => 0, 'direct_proxy' => 0, 'local_sources' => 0, 'unsupported_schemes' => 0, 'custom_commands' => 0, 'created_channels' => 0, 'php_loopback' => 0, 'resolver_sources' => 0];
		foreach ($rows as $row) {
			$counts['direct_redirect'] += !empty($row['direct_source']) && empty($row['direct_proxy']) ? 1 : 0;
			$counts['direct_proxy'] += !empty($row['direct_proxy']) ? 1 : 0;
			$counts['custom_commands'] += !empty($row['custom_ffmpeg']) ? 1 : 0;
			$counts['created_channels'] += (int) ($row['type'] ?? 0) === 3 || ($row['type_key'] ?? '') === 'created_live' ? 1 : 0;
			$counts['php_loopback'] += (int) ($row['llod'] ?? 0) === 2 ? 1 : 0;
			$urls = json_decode((string) ($row['stream_source'] ?? '[]'), true);
			if (!is_array($urls) || !array_is_list($urls)) {
				$counts['unsupported_schemes']++;
				continue;
			}
			foreach ($urls as $url) {
				if (!is_string($url)) {
					$counts['unsupported_schemes']++;
				} elseif (str_starts_with($url, '/') || str_starts_with($url, 's:')) {
					$counts['local_sources']++;
				} elseif (!self::isProtected($url) && !preg_match('#^https?://#i', $url)) {
					$counts['unsupported_schemes']++;
				} elseif (StreamUtils::needsResolver($url)) {
					$counts['resolver_sources']++;
				}
			}
		}
		$blocked = array_sum(array_diff_key($counts, ['assigned' => true, 'local_sources' => true]));
		return ['schema' => 'horus-source-audit-v1', 'server_id' => $serverId, 'source_protection_ready' => $blocked === 0, 'counts' => $counts];
	}

	public static function assertStreamSupported(array $row, ?int $serverId = null): void {
		if (!self::enabled($serverId)) {
			return;
		}
		if (!empty($row['direct_source']) || !empty($row['direct_proxy'])) {
			throw new RuntimeException('SOURCE_PROTECTION_REQUIRES_RELAY');
		}
		$audit = self::readiness([$row], $serverId ?? (defined('SERVER_ID') ? (int) SERVER_ID : 0));
		if (!$audit['source_protection_ready']) {
			throw new RuntimeException('HORUS_SOURCE_MODE_UNSUPPORTED');
		}
	}

	/** FFprobe metadata is diagnostic output, not a source-recovery endpoint. */
	public static function probeResult(mixed $value): mixed {
		if (is_array($value)) {
			foreach ($value as $key => $entry) {
				$value[$key] = self::probeResult($entry);
			}
			return $value;
		}
		if (is_string($value)) {
			return preg_replace('#(?:https?|rtmps?|rtsp|udp)://[^\s<>"\x27]+#i', '[protected source]', $value);
		}
		return $value;
	}

	/** Parse only shell quoting; no expansion or command execution occurs. */
	private static function tokens(string $text): array {
		$tokens = [];
		$token = null;
		$quote = '';
		for ($i = 0, $length = strlen($text); $i < $length; $i++) {
			$c = $text[$i];
			if ($quote === "'") {
				if ($c === "'") {
					$quote = '';
				} else {
					$token .= $c;
				}
			} elseif ($quote === '"') {
				if ($c === '"') {
					$quote = '';
				} elseif ($c === '\\' && $i + 1 < $length && str_contains('"\\$`', $text[$i + 1])) {
					$token .= $text[++$i];
				} else {
					$token .= $c;
				}
			} elseif ($c === "'" || $c === '"') {
				$quote = $c;
				$token = (string) $token;
			} elseif ($c === '\\' && $i + 1 < $length) {
				$token .= $text[++$i];
			} elseif (ctype_space($c)) {
				if ($token !== null) {
					$tokens[] = $token;
					$token = null;
				}
			} else {
				$token .= $c;
			}
		}
		if ($quote !== '') {
			throw new RuntimeException('HORUS_SOURCE_FETCH_OPTIONS');
		}
		if ($token !== null) {
			$tokens[] = $token;
		}
		return $tokens;
	}

	private static function localSource(string $url): bool {
		return str_starts_with($url, '/') || (str_starts_with($url, 's:') && preg_match('/^s:[1-9][0-9]*:\//', $url));
	}

	/** Safe diagnostic reference, never include a URL/hash of provider secrets. */
	public static function diagnostic(string $source, ?int $serverId = null): string {
		return self::enabled($serverId) || self::isProtected($source) ? '[protected source]' : $source;
	}

	/** Ask the actual executable; a missing custom build may never downgrade. */
	public static function requireBinary(string $binary): void {
		if ($binary === '' || !is_file($binary) || !is_executable($binary)) {
			throw new RuntimeException('HORUS_SOURCE_BINARY_REQUIRED');
		}
		$stat = @stat($binary);
		$identity = $binary . ':' . ($stat['ino'] ?? '') . ':' . ($stat['mtime'] ?? '') . ':' . ($stat['size'] ?? '');
		if (!array_key_exists($identity, self::$capabilities)) {
			[$code, $output] = ProcessRunner::capture(['timeout', '5', $binary, '-hide_banner', '-protocols']);
			self::$capabilities[$identity] = $code === 0
				&& preg_match('/\bInput:\s*(.*?)(?:\bOutput:|\z)/s', $output, $inputProtocols) === 1
				&& preg_match('/(?:^|\n)\s*horus\s*(?:\n|$)/', $inputProtocols[1]) === 1;
		}
		if (!self::$capabilities[$identity]) {
			throw new RuntimeException('HORUS_SOURCE_PROTOCOL_REQUIRED');
		}
	}

	/** Validate syntax/key availability without ever exporting the plaintext. */
	public static function validateToken(string $url, ?int $serverId = null): void {
		if (strlen($url) >= 65536 || !preg_match('#^horus://v1/([0-9a-f]{16})/([A-Za-z0-9_-]{40,})/source\.[a-z0-9]{1,12}\z#', $url, $match)) {
			throw new RuntimeException('HORUS_SOURCE_TOKEN');
		}
		$bytes = base64_decode(strtr($match[2], '-_', '+/') . str_repeat('=', (4 - strlen($match[2]) % 4) % 4), true);
		if (!is_string($bytes) || strlen($bytes) < 38 || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $match[2]) {
			throw new RuntimeException('HORUS_SOURCE_TOKEN');
		}
		$key = self::readKey(self::directory($serverId), $match[1]);
		$plain = openssl_decrypt(substr($bytes, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, -16), 'horus:v1:' . $match[1]);
		if (!is_string($plain) || !str_starts_with($plain, 'HRS1')) {
			throw new RuntimeException('HORUS_SOURCE_AUTHENTICATION');
		}
	}

	/** @return array{string,string,string} */
	private static function activeKey(?int $serverId): array {
		$directory = self::directory($serverId);
		self::checkDirectory($directory);
		$kid = self::readPrivate($directory . '/active', 17);
		if (!is_string($kid) || !preg_match('/^[0-9a-f]{16}\n?\z/', $kid)) {
			throw new RuntimeException('HORUS_SOURCE_ACTIVE_KEY');
		}
		$kid = rtrim($kid, "\n");
		return [$kid, self::readKey($directory, $kid), $directory];
	}

	private static function readKey(string $directory, string $kid): string {
		self::checkDirectory($directory);
		$file = $directory . '/' . $kid . '.key';
		$stat = self::checkFile($file);
		$identity = $file . ':' . $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['ctime'] . ':' . $stat['size'];
		if (!isset(self::$keys[$identity])) {
			$key = self::readPrivate($file, 32);
			if (!is_string($key) || strlen($key) !== 32) {
				throw new RuntimeException('HORUS_SOURCE_KEY');
			}
			self::$keys[$identity] = $key;
		}
		return self::$keys[$identity];
	}

	/** Bounded reads verify the opened inode instead of trusting a path-only stat. */
	private static function readPrivate(string $path, int $limit): string {
		$before = self::checkFile($path);
		if ($before['size'] > $limit) {
			throw new RuntimeException('HORUS_SOURCE_KEY');
		}
		$handle = @fopen($path, 'rb');
		if (!is_resource($handle)) {
			throw new RuntimeException('HORUS_SOURCE_KEY');
		}
		try {
			$opened = fstat($handle);
			if (!is_array($opened) || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']
				|| $opened['size'] !== $before['size'] || $opened['mode'] !== $before['mode'] || $opened['uid'] !== $before['uid']) {
				throw new RuntimeException('HORUS_SOURCE_KEY');
			}
			$value = stream_get_contents($handle, $limit + 1);
			if (!is_string($value) || strlen($value) !== $opened['size'] || strlen($value) > $limit) {
				throw new RuntimeException('HORUS_SOURCE_KEY');
			}
			return $value;
		} finally {
			fclose($handle);
		}
	}

	private static function checkDirectory(string $path): void {
		$stat = @lstat($path);
		$euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
		if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0040000 || ($stat['mode'] & 0077) !== 0 || ($euid !== null && $stat['uid'] !== 0 && $stat['uid'] !== $euid) || realpath($path) !== $path) {
			throw new RuntimeException('HORUS_SOURCE_KEY_DIRECTORY');
		}
	}

	private static function checkFile(string $path): array {
		$stat = @lstat($path);
		$euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
		if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000 || !in_array($stat['mode'] & 0777, [0400, 0600], true) || ($euid !== null && $stat['uid'] !== 0 && $stat['uid'] !== $euid) || realpath($path) !== $path) {
			throw new RuntimeException('HORUS_SOURCE_KEY_PERMISSIONS');
		}
		return $stat;
	}
}
