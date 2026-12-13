<?php

use PHPUnit\Framework\TestCase;
use XcVm\Domain\Stream\StreamCacheBuilder;
use XcVm\Domain\Stream\StreamProcess;
use XcVm\Streaming\Codec\SourceProtection;

/** Synthetic provider inputs, real OpenSSL, filesystem ACLs and command builders. */
final class SourceProtectionTest extends TestCase {
	private string $directory;
	private string|false $oldDirectory;
	private const KID = '0123456789abcdef';
	private const SOURCE = 'https://origin.invalid/private-user/private-password/42.ts?token=provider-secret';

	protected function setUp(): void {
		$this->oldDirectory = getenv('HORUS_SOURCE_KEY_DIR');
		$this->directory = sys_get_temp_dir() . '/horus-source-test-' . bin2hex(random_bytes(6));
		mkdir($this->directory, 0700);
		putenv('HORUS_SOURCE_KEY_DIR=' . $this->directory);
		foreach (['SERVER_ID' => 1, 'STREAMS_PATH' => '/tmp/horus-test-streams/', 'DELAY_PATH' => '/tmp/horus-test-delay/', 'FFMPEG_BIN_40' => '/bin/ffmpeg40', 'FFPROBE_BIN_40' => '/bin/ffprobe40'] as $key => $value) {
			if (!defined($key)) {
				define($key, $value);
			}
		}
	}

	protected function tearDown(): void {
		putenv($this->oldDirectory === false ? 'HORUS_SOURCE_KEY_DIR' : 'HORUS_SOURCE_KEY_DIR=' . $this->oldDirectory);
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($files as $file) {
			$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($this->directory);
	}

	private function activate(?int $serverId = null, string $kid = self::KID): string {
		$directory = SourceProtection::directory($serverId);
		if (!is_dir($directory)) {
			mkdir($directory, 0700, true);
		}
		file_put_contents($directory . '/' . $kid . '.key', str_repeat("\x12", 32));
		chmod($directory . '/' . $kid . '.key', 0600);
		file_put_contents($directory . '/active', $kid . "\n");
		chmod($directory . '/active', 0600);
		return $directory;
	}

	private function descriptor(string $token, ?int $serverId = null): array {
		preg_match('#^horus://v1/([^/]+)/([^/]+)/#', $token, $parts);
		$bytes = base64_decode(strtr($parts[2], '-_', '+/') . str_repeat('=', (4 - strlen($parts[2]) % 4) % 4), true);
		$key = file_get_contents(SourceProtection::directory($serverId) . '/' . $parts[1] . '.key');
		$plain = openssl_decrypt(substr($bytes, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, -16), 'horus:v1:' . $parts[1]);
		$this->assertIsString($plain);
		$this->assertStringStartsWith('HRS1', $plain);
		$values = [];
		for ($offset = 4; $offset < strlen($plain);) {
			$tag = ord($plain[$offset++]);
			$length = unpack('N', substr($plain, $offset, 4))[1];
			$offset += 4;
			$values[$tag] = substr($plain, $offset, $length);
			$offset += $length;
		}
		return $values;
	}

	private function binary(bool $protected = true): string {
		$path = $this->directory . '/binary-' . ($protected ? 'protected' : 'stock');
		file_put_contents($path, "#!/bin/sh\nprintf 'Supported file protocols:\\nInput:\\n" . ($protected ? '  horus\\n' : '  http\\n') . "Output:\\n'\n");
		chmod($path, 0700);
		return $path;
	}

	private function liveData(string $binary): array {
		return [
			'stream' => ['stream_info' => ['type' => 1, 'stream_source' => json_encode([self::SOURCE]), 'custom_ffmpeg' => '', 'stream_all' => 0, 'custom_map' => '', 'type_key' => 'live', 'gen_timestamps' => 1, 'read_native' => 0, 'enable_transcode' => 0, 'transcode_profile_id' => 0, 'transcode_attributes' => '[]', 'profile_options' => '[]', 'delay_minutes' => 0, 'rtmp_output' => 0], 'server_info' => ['parent_id' => 0, 'server_id' => 1], 'stream_arguments' => [['argument_key' => 'headers', 'value' => 'Authorization: Bearer command-secret', 'argument_cat' => 'fetch', 'argument_wprotocol' => 'http', 'argument_type' => 'text', 'argument_cmd' => '-headers "%s"']]],
			'settings' => ['ffmpeg_warnings' => 1, 'read_native_hls' => 0, 'dts_legacy_ffmpeg' => 0, 'ignore_keyframes' => 0], 'servers' => [], 'streamID' => 42, 'streamSource' => self::SOURCE, 'fetchOptions' => '-headers "Authorization: Bearer command-secret"', 'ffprobe' => ['container' => 'mpegts', 'codecs' => []], 'protocol' => 'https', 'source' => self::SOURCE, 'segmentSettings' => ['seg_time' => 6, 'seg_list_size' => 8, 'seg_delete_threshold' => 4], 'externalPush' => [], 'probesize' => 1000000, 'analyseDuration' => 500000, 'llod' => false, 'loopback' => false, 'segmentStart' => 0, 'delayActive' => false, 'ffmpegCpu' => $binary, 'ffmpegGpu' => $binary,
		];
	}

	public function testInactiveConfigurationIsAnExactPassthrough(): void {
		$this->assertFalse(SourceProtection::enabled());
		$this->assertSame(self::SOURCE, SourceProtection::seal(self::SOURCE));
		$this->assertSame(self::SOURCE, SourceProtection::diagnostic(self::SOURCE));
	}

	public function testAuthenticatedDescriptorContainsSourceAndFetchSecretsOnlyInsideCiphertext(): void {
		$this->activate();
		$fetch = ['headers' => "Authorization: Bearer test-header\r\n", 'user_agent' => 'Private agent', 'cookies' => 'session=private-cookie', 'http_proxy' => 'http://proxy-user:proxy-password@127.0.0.1:19001'];
		$token = SourceProtection::seal(self::SOURCE, $fetch);
		$this->assertStringStartsWith('horus://v1/' . self::KID . '/', $token);
		foreach ([self::SOURCE, 'provider-secret', 'test-header', 'private-cookie', 'proxy-password'] as $secret) {
			$this->assertStringNotContainsString($secret, $token);
		}
		$this->assertSame([1 => self::SOURCE, 2 => $fetch['headers'], 3 => $fetch['user_agent'], 4 => $fetch['cookies'], 5 => $fetch['http_proxy']], $this->descriptor($token));
		SourceProtection::validateToken($token);
	}

	public function testStableCiphertextAvoidsRepeatedReplicaEtagsAndRekeysWhenRotated(): void {
		$directory = $this->activate();
		$first = SourceProtection::seal(self::SOURCE);
		$this->assertSame($first, SourceProtection::seal(self::SOURCE));
		$this->assertNotSame($first, SourceProtection::seal(self::SOURCE . '2'));
		$this->activate(null, 'fedcba9876543210');
		$this->assertNotSame($first, SourceProtection::seal(self::SOURCE));
		// A retired key remains usable for an encoder already running on it.
		SourceProtection::validateToken($first);
		foreach (glob($directory . '/cache/*.uri') as $file) {
			$this->assertSame(0600, fileperms($file) & 0777);
			$this->assertStringNotContainsString('provider-secret', file_get_contents($file));
		}
	}

	public function testMainAndNodeKeysAreSelectedIndependently(): void {
		$this->activate();
		$this->assertFalse(SourceProtection::enabled(22));
		$this->activate(22, '1122334455667788');
		$token = SourceProtection::seal(self::SOURCE, [], 22);
		$this->assertStringContainsString('/1122334455667788/', $token);
		$this->assertSame(self::SOURCE, $this->descriptor($token, 22)[1]);
	}

	public function testAuthenticationRejectsTamperingWithoutReturningSourceText(): void {
		$this->activate();
		$token = SourceProtection::seal(self::SOURCE);
		$parts = explode('/', $token);
		$parts[4][30] = $parts[4][30] === 'A' ? 'B' : 'A';
		$this->expectExceptionMessage('HORUS_SOURCE_AUTHENTICATION');
		SourceProtection::validateToken(implode('/', $parts));
	}

	public function testEnabledMissingKeyFailsClosed(): void {
		$this->activate();
		unlink($this->directory . '/' . self::KID . '.key');
		$this->expectExceptionMessage('HORUS_SOURCE_KEY_PERMISSIONS');
		SourceProtection::seal(self::SOURCE);
	}

	public function testUnsafeKeyPermissionsFailClosed(): void {
		$this->activate();
		chmod($this->directory . '/' . self::KID . '.key', 0644);
		$this->expectExceptionMessage('HORUS_SOURCE_KEY_PERMISSIONS');
		SourceProtection::seal(self::SOURCE);
	}

	public function testSymlinkKeyIsNotFollowed(): void {
		$this->activate();
		$key = $this->directory . '/' . self::KID . '.key';
		rename($key, $key . '.real');
		symlink($key . '.real', $key);
		$this->expectExceptionMessage('HORUS_SOURCE_KEY_PERMISSIONS');
		SourceProtection::seal(self::SOURCE);
	}

	public function testMalformedActiveMarkerCannotDowngradeToPlaintext(): void {
		$this->activate();
		file_put_contents($this->directory . '/active', "../../outside\n");
		$this->assertTrue(SourceProtection::enabled());
		$this->expectExceptionMessage('HORUS_SOURCE_ACTIVE_KEY');
		SourceProtection::seal(self::SOURCE);
	}

	public function testFormattedProbeOptionsAreSealedWithoutShellExpansion(): void {
		$this->activate();
		$input = SourceProtection::formattedInput(self::SOURCE, ['-headers ' . escapeshellarg("Authorization: Bearer secret\r\n"), '-user_agent ' . escapeshellarg('Agent $(do-not-run)'), '-rw_timeout 9000000']);
		$this->assertSame("'-rw_timeout' '9000000'", $input['options']);
		$this->assertSame('Agent $(do-not-run)', $this->descriptor($input['url'])[3]);
		$this->assertStringNotContainsString('secret', $input['options']);
	}

	public function testActiveProtectionLeavesLocalMediaProbeInputsUnchanged(): void {
		$this->activate();
		$input = SourceProtection::formattedInput('/tmp/a-local-segment.ts', []);
		$this->assertFalse($input['protected']);
		$this->assertSame('/tmp/a-local-segment.ts', $input['url']);
	}

	public function testReadinessReportsOnlySafeCountsAndDoesNotMutateRows(): void {
		$row = ['type' => 1, 'stream_source' => json_encode([self::SOURCE]), 'direct_source' => 1, 'direct_proxy' => 0];
		$before = $row;
		$audit = SourceProtection::readiness([$row], 22);
		$this->assertFalse($audit['source_protection_ready']);
		$this->assertSame(1, $audit['counts']['direct_redirect']);
		$this->assertStringNotContainsString('origin.invalid', json_encode($audit));
		$this->assertSame($before, $row);
	}

	public function testReplicaIsOpaqueAndStableAndUnsupportedAssignmentsAreBlocked(): void {
		$this->activate(22);
		$record = ['stream' => ['id' => 42, 'type' => 1, 'stream_source' => json_encode([self::SOURCE]), 'direct_source' => 0, 'direct_proxy' => 0, 'custom_ffmpeg' => '', 'external_push' => '[]'], 'options' => [['argument_key' => 'headers', 'value' => 'Authorization: Bearer test-secret']], 'runtime' => ['kind' => 'other', 'source' => null]];
		$protected = SourceProtection::record($record, 22);
		$this->assertSame($protected, SourceProtection::record($record, 22));
		$this->assertStringNotContainsString('origin.invalid', json_encode($protected));
		$this->assertStringNotContainsString('test-secret', json_encode($protected));
		$this->assertSame([], $protected['options']);
		$record['stream']['direct_source'] = 1;
		$blocked = SourceProtection::record($record, 22);
		$this->assertSame('[]', $blocked['stream']['stream_source']);
		$this->assertSame('other', $blocked['runtime']['kind']);
		$this->assertSame(1, $record['stream']['direct_source']);
	}

	public function testProtectedViewerCacheOmitsProviderSourceWithoutChangingDeliveryFlags(): void {
		$this->activate();
		$entry = StreamCacheBuilder::entry(['direct_source' => 1, 'direct_proxy' => 0, 'stream_source' => json_encode([self::SOURCE])], [], []);
		$this->assertArrayNotHasKey('stream_source', $entry['info']);
		$this->assertSame(1, $entry['info']['direct_source']);
	}

	public function testProbeMetadataCannotCopyProviderUrlsBackIntoRuntimeFiles(): void {
		$value = ['format' => ['filename' => self::SOURCE], 'streams' => [['tags' => ['comment' => 'see ' . self::SOURCE]]]];
		$sanitized = SourceProtection::probeResult($value);
		$this->assertStringNotContainsString('origin.invalid', json_encode($sanitized));
		$this->assertSame('[protected source]', $sanitized['format']['filename']);
	}

	public function testActualLiveCommandBuilderDoesNotPersistOriginOrFetchCredentials(): void {
		$this->activate();
		$method = new ReflectionMethod(StreamProcess::class, 'buildLive');
		$command = $method->invoke(null, $this->liveData($this->binary()));
		$this->assertStringContainsString("-i 'horus://v1/", $command);
		$this->assertStringContainsString('-reconnect 1', $command);
		$this->assertStringNotContainsString('origin.invalid', $command);
		$this->assertStringNotContainsString('command-secret', $command);
		$this->assertStringContainsString('42_.m3u8', $command);
	}

	public function testNativeCommandBuilderCarriesOnlyTheOpaqueDescriptor(): void {
		$this->activate();
		$data = $this->liveData($this->binary());
		$method = new ReflectionMethod(StreamProcess::class, 'buildNativeLive');
		$command = $method->invoke(null, ['streamID' => 42, 'source' => self::SOURCE, 'arguments' => array_column($data['stream']['stream_arguments'], null, 'argument_key'), 'segmentSettings' => $data['segmentSettings'], 'settings' => $data['settings'], 'binary' => '/test/xc_fanout']);
		$this->assertStringContainsString("-i 'horus://v1/", $command);
		$this->assertStringNotContainsString('origin.invalid', $command);
		$this->assertStringNotContainsString('command-secret', $command);
		$this->assertStringNotContainsString('-headers', $command);
	}

	public function testStockBinaryCannotBeUsedForAProtectedLiveInput(): void {
		$this->activate();
		$this->expectExceptionMessage('HORUS_SOURCE_PROTOCOL_REQUIRED');
		(new ReflectionMethod(StreamProcess::class, 'buildLive'))->invoke(null, $this->liveData($this->binary(false)));
	}

	public function testOutputOnlyProtocolDoesNotSatisfyProtectedInputCapability(): void {
		$binary = $this->binary();
		file_put_contents($binary, "#!/bin/sh\nprintf 'Input:\\n  http\\nOutput:\\n  horus\\n'\n");
		$this->expectExceptionMessage('HORUS_SOURCE_PROTOCOL_REQUIRED');
		SourceProtection::requireBinary($binary);
	}

	public function testGoSourceConfigKeepsHeaderArrayWireTypeAndSealsEveryHeader(): void {
		$this->activate();
		$source = SourceProtection::sourceConfig(['urls' => [self::SOURCE], 'headers' => ['X-Private: first-secret', 'Authorization: Bearer second-secret'], 'ua' => 'secret-agent', 'cookie' => '', 'proxy' => '']);
		$this->assertSame([], $source['headers']);
		$this->assertSame('', $source['ua']);
		$this->assertSame("X-Private: first-secret\r\nAuthorization: Bearer second-secret\r\n", $this->descriptor($source['urls'][0])[2]);
		$this->assertStringNotContainsString('first-secret', json_encode($source));
		$this->assertStringNotContainsString('second-secret', json_encode($source));
	}

	public function testProtectedNodeKeepsLocalMediaAndSubtitleInputsUsable(): void {
		$this->activate();
		$local = '/media/fixture movie.mkv';
		$arguments = [['argument_key' => 'probesize', 'value' => '4096']];
		$prepared = SourceProtection::input($local, $arguments);
		$this->assertSame($local, $prepared['url']);
		$this->assertFalse($prepared['protected']);
		$this->assertSame($arguments, $prepared['arguments']);
		$subtitle = SourceProtection::formattedInput('/media/fixture subtitle.srt', ['-probesize 4096']);
		$this->assertSame('/media/fixture subtitle.srt', $subtitle['url']);
		$this->assertSame('-probesize 4096', $subtitle['options']);
		$this->assertFalse($subtitle['protected']);
	}

	public function testSharedKeyDirectoryIsRejectedEvenWithPrivateKeyFiles(): void {
		$this->activate();
		chmod($this->directory, 0755);
		$this->expectExceptionMessage('HORUS_SOURCE_KEY_DIRECTORY');
		SourceProtection::seal(self::SOURCE);
	}
}
