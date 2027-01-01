<?php

namespace XcVm\Core\Bootstrap;

use XcVm\Core\Enum\BootContext;
use XcVm\Core\Cluster\ReplicaBoot;

/** Values shared only by the known metadata consumers of one hosted Admin boot. */
final class UiBootstrapMetadata {

	/** Nested non-Admin boots also suspend the outer boot's metadata. */
	private static array $frames = [];

	public static function enter(BootState $state): object {
		$frame = (object) [
			'owner' => $state,
			'enabled' => defined('HORUS_FULL_UI') && HORUS_FULL_UI && $state->context === BootContext::Admin,
			'coreComplete' => false, 'core' => [], 'servers' => null, 'serversDb' => null,
			'simpleEnabled' => false, 'simpleDb' => null, 'simpleRows' => null,
		];
		self::$frames[] = $frame;
		return $frame;
	}

	public static function leave(object $frame): void {
		// A nested boot may release only its own frame, never the outer snapshot.
		if (self::current() === $frame) {
			array_pop(self::$frames);
		}
	}

	private static function current(): ?object {
		return self::$frames === [] ? null : self::$frames[array_key_last(self::$frames)];
	}

	public static function active(): bool {
		$frame = self::current();
		return $frame !== null && $frame->enabled && !$frame->owner->replica && !ReplicaBoot::active();
	}

	private static function databaseIdentity(object $db): array {
		return [$db, isset($db->dbh) && is_object($db->dbh) ? $db->dbh : null];
	}

	public static function captureServers(mixed $servers, ?object $db): void {
		if (!self::active() || $db === null) {
			return;
		}
		$frame = self::current();
		$frame->servers = is_array($servers) && $servers !== [] ? $servers : null;
		$frame->serversDb = self::databaseIdentity($db);
	}

	public static function serverValue(?object $db): ?array {
		if (!self::active() || $db === null) {
			return null;
		}
		$frame = self::current();
		if ($frame->serversDb !== self::databaseIdentity($db)) {
			$frame->servers = null;
			$frame->serversDb = null;
		}
		return $frame->servers;
	}

	public static function recordCoreValue(string $name, mixed $value, ?object $db): void {
		if (self::active() && $db !== null && in_array($name, ['servers', 'categories'], true)) {
			self::current()->core[$name] = [
				'value' => is_array($value) && $value !== [] ? $value : null,
				'db' => self::databaseIdentity($db),
			];
		}
	}

	public static function completeCore(BootState $state): void {
		if (self::active() && self::current()->owner === $state) {
			self::current()->coreComplete = true;
		}
	}

	public static function coreValue(BootState $state, string $name, ?object $db): ?array {
		$frame = self::current();
		if (!self::active() || $frame->owner !== $state || !$frame->coreComplete || $db === null) {
			return null;
		}
		$entry = $frame->core[$name] ?? null;
		if ($entry === null || $entry['db'] !== self::databaseIdentity($db)) {
			unset($frame->core[$name]);
			return null;
		}
		return $entry['value'];
	}

	public static function startSimple(BootState $state): void {
		if (self::active() && self::current()->owner === $state && self::current()->coreComplete) {
			self::current()->simpleEnabled = true;
		}
	}

	/** Null means use the original SQL path. A proven successful empty list is valid. */
	public static function simpleRows(object $db, callable $read): ?array {
		if (!self::active() || !self::current()->simpleEnabled) {
			return null;
		}
		$frame = self::current();
		$identity = self::databaseIdentity($db);
		if ($frame->simpleDb !== $identity) {
			$frame->simpleDb = $identity;
			$frame->simpleRows = null;
		}
		if ($frame->simpleRows === null) {
			// Exceptions propagate. Failed/unsupported reads return null and are not cached.
			$rows = $read();
			if (!is_array($rows)) {
				return null;
			}
			// DatabaseHandler may reconnect successfully while executing the read.
			$frame->simpleDb = self::databaseIdentity($db);
			$frame->simpleRows = $rows;
		}
		return $frame->simpleRows;
	}
}
