<?php
declare(strict_types=1);

namespace XcVm\Core\Auth;

use XcVm\Core\Util\NetworkUtils;
use XcVm\Core\Validation\InputValidator;
use XcVm\Core\Bootstrap\Stage\SessionStage;

/** Release the hosted admin session only during a known read page's bootstrap. */
final class ReadOnlyAdminSession {
    private const IDENTITY_KEYS = ['hash', 'verify', 'code', 'horus_binding'];
    private const ADMIN_KEYS = ['hash', 'ip', 'code', 'verify', 'last_activity'];
    private const TABLES = ['streams', 'movies', 'series', 'reg_users', 'failures_modal'];
    private const TABLE_KEYS = ['id', 'draw', 'start', 'length', 'columns', 'order', 'search', 'category', 'server', 'filter', 'resolution', 'video', 'audio', 'reseller', '_'];
    private const READ_APIS = [
        'header_stats' => ['action', '_'], 'stats' => ['action', 'server_id', '_'],
        'graph_stats' => ['action', 'server_id', '_'], 'stream_events' => ['action', 'latest', 'after', 'holes', '_'],
        'server_view' => ['action', 'server_id', '_'], 'server_stats' => ['action', 'id', '_'],
    ];
    private const PAGES = [
        'dashboard' => [], 'streams' => ['filter', 'server', 'server_id'],
        'movies' => ['filter', 'server', 'server_id'], 'series' => [],
        'servers' => [], 'server_view' => ['id'], 'users' => [],
        'groups' => [], 'lines' => ['filter', 'server', 'server_id'], 'bouquets' => [],
        'resize' => ['url', 'maxw', 'maxh', 'max', 'w', 'h', 'width', 'height', 'icon'],
    ];
    private static ?array $snapshot = null;
    private static bool $bootstrapping = false;
    private static ?array $requestIdentity = null;

    /** Only the new hosted router opts in, after its binding rotation. */
    public static function initializeRequest(): void {
        if (session_status() === PHP_SESSION_ACTIVE && defined('HORUS_FULL_UI') && HORUS_FULL_UI === true
            && ($_SERVER['XC_SCOPE'] ?? '') === 'admin'
            && method_exists(SessionManager::class, 'supportsReadOnlyAdminSession')
            && SessionManager::supportsReadOnlyAdminSession()
            && method_exists(SessionStage::class, 'supportsReadOnlyAdminSession')
            && SessionStage::supportsReadOnlyAdminSession()) {
            self::$requestIdentity = ['id' => session_id(), 'identity' => self::identity($_SESSION)];
        }
    }

    /** The router and the original scope timeout/heartbeat have already run. */
    public static function begin(): bool {
        if (self::$requestIdentity === null || self::$snapshot !== null || !self::eligible() || session_status() !== PHP_SESSION_NONE || headers_sent()) {
            return false;
        }
        $id = session_id();
        $directory = session_save_path();
        if ($id !== self::$requestIdentity['id'] || self::identity($_SESSION) !== self::$requestIdentity['identity']
            || ini_get('session.save_handler') !== 'files' || $directory === '' || str_contains($directory, ';')
            || !preg_match('/^[A-Za-z0-9,-]{16,128}$/D', $id)
            || ($_COOKIE[session_name()] ?? null) !== $id
            || !isset($_SESSION['hash'], $_SESSION['verify'], $_SESSION['horus_binding'])) {
            return false;
        }
        $file = $directory . '/sess_' . $id;
        $stat = self::fileStat($file);
        if ($stat === null) {
            return false;
        }
        self::$snapshot = ['id' => $id, 'file' => $file, 'stat' => $stat,
            'identity' => self::identity($_SESSION), 'ip' => $_SESSION['ip'] ?? null];
        self::$bootstrapping = true;
        return true;
    }

    public static function active(): bool {
        return self::$bootstrapping && self::$snapshot !== null;
    }

    public static function managed(): bool {
        return self::$snapshot !== null;
    }

    /** Reload the current session before modules/controllers can write CSRF/prefs. */
    public static function resume(?array $user, ?array $permissions, array $settings): bool {
        if (!self::active()) {
            return true;
        }
        self::$bootstrapping = false;
        if (!self::reopenExisting()) {
            return false;
        }
        if (!self::matches()) {
            session_abort();
            return false;
        }
        // Fresh rows/settings still come from the original bootstrap queries.
        // Evaluate the current merged session's IP, not the earlier RAM snapshot.
        $valid = isset($_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] <= SessionManager::DEFAULT_TIMEOUT * 60
            && SessionManager::adminSessionValid($user, $permissions, $settings);
        // LegacyInitializer cleaned the earlier RAM copy. Clean the latest map
        // instead, preserving concurrent values and the original scalar coercion.
        InputValidator::cleanGlobals($_SESSION);
        if (!$valid) {
            self::clearAdminKeys();
            session_write_close();
            return false;
        }
        $ip = NetworkUtils::getUserIP();
        if (empty($settings['ip_logout']) && ($_SESSION['ip'] ?? null) === self::$snapshot['ip'] && ($_SESSION['ip'] ?? null) !== $ip) {
            $_SESSION['ip'] = $ip;
        }
        self::$snapshot['identity'] = self::identity($_SESSION);
        return true; // Keep the current lock for the original dispatch semantics.
    }

    /** An old request may clear only its still-current admin identity. */
    public static function invalidate(): void {
        if (!self::managed()) {
            return;
        }
        self::$bootstrapping = false;
        if (session_status() !== PHP_SESSION_ACTIVE && !self::reopenExisting(true)) {
            return;
        }
        if (self::matches()) {
            self::clearAdminKeys();
            session_write_close();
        } else {
            session_abort();
        }
    }

    private static function eligible(): bool {
        if (!defined('HORUS_FULL_UI') || HORUS_FULL_UI !== true || ($_SERVER['XC_SCOPE'] ?? '') !== 'admin'
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || $_POST !== [] || $_FILES !== []) {
            return false;
        }
        $page = defined('PAGE_NAME') ? PAGE_NAME : '';
        if ($page === 'api') {
            $action = $_GET['action'] ?? null;
            return is_string($action) && isset(self::READ_APIS[$action])
                && ($_REQUEST['action'] ?? null) === $action
                && strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
                && array_diff(array_keys($_GET), self::READ_APIS[$action]) === [];
        }
        if ($page === 'table') {
            $keys = ($_GET['id'] ?? null) === 'failures_modal' ? array_merge(self::TABLE_KEYS, ['stream_id', 'server_id']) : self::TABLE_KEYS;
            return strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
                && is_string($_GET['id'] ?? null) && in_array($_GET['id'], self::TABLES, true)
                && array_diff(array_keys($_GET), $keys) === [];
        }
        return isset(self::PAGES[$page]) && array_diff(array_keys($_GET), self::PAGES[$page]) === [];
    }

    private static function identity(array $session): array {
        $values = array_intersect_key($session, array_fill_keys(self::IDENTITY_KEYS, true));
        // The original legacy bootstrap coerces these same scalar fields.
        // Compare its canonical result so two overlapping reads cannot reject
        // each other merely because the first persisted the normal sanitizer.
        InputValidator::cleanGlobals($values);
        $identity = [];
        foreach (self::IDENTITY_KEYS as $key) {
            $identity[$key] = [array_key_exists($key, $session), $values[$key] ?? null];
        }
        return $identity;
    }

    private static function fileStat(string $file): ?array {
        clearstatcache(true, $file);
        $stat = @lstat($file);
        return is_array($stat) && ($stat['mode'] & 0170000) === 0100000 ? $stat : null;
    }

    private static function sameFile(): bool {
        $stat = self::fileStat(self::$snapshot['file']);
        return $stat !== null && $stat['dev'] === self::$snapshot['stat']['dev'] && $stat['ino'] === self::$snapshot['stat']['ino'];
    }

    private static function matches(): bool {
        return session_id() === self::$snapshot['id'] && self::sameFile() && self::identity($_SESSION) === self::$snapshot['identity'];
    }

    private static function reopenExisting(bool $invalidateOnly = false): bool {
        if (!self::sameFile() || session_id() !== self::$snapshot['id'] || (!$invalidateOnly && headers_sent())) {
            return false;
        }
        $cookies = array_values(array_filter(headers_list(), static fn(string $header): bool => stripos($header, 'Set-Cookie:') === 0));
        if (!@session_start($invalidateOnly ? ['use_cookies' => false, 'cache_limiter' => '', 'use_strict_mode' => true] : [])) {
            return false;
        }
        if (session_id() !== self::$snapshot['id']) {
            // The original file vanished between stat and PHP's strict-mode open.
            // Destroy only PHP's new empty session; never send its replacement cookie.
            session_destroy();
            session_id(self::$snapshot['id']);
            if (!$invalidateOnly) {
                self::restoreCookieHeaders($cookies);
            }
            $_SESSION = [];
            return false;
        }
        if (!self::sameFile()) {
            session_abort();
            if (!$invalidateOnly) {
                self::restoreCookieHeaders($cookies);
            }
            return false;
        }
        if (!$invalidateOnly) {
            // PHP can reissue the existing ID on a second session_start().
            // A slow read must not overwrite a newer login's browser cookie.
            self::restoreCookieHeaders($cookies);
        }
        return true;
    }

    private static function restoreCookieHeaders(array $cookies): void {
        header_remove('Set-Cookie');
        foreach ($cookies as $cookie) {
            header($cookie, false);
        }
    }

    private static function clearAdminKeys(): void {
        foreach (self::ADMIN_KEYS as $key) {
            unset($_SESSION[$key]);
        }
    }
}
