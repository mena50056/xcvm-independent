<?php
declare(strict_types=1);

/** Public listener metadata from the configured local nginx hop only. */
final class HorusActivationPublicListener {
    public static function resolve(array $server): array {
        $peer = (string)($server['REMOTE_ADDR'] ?? '');
        $local = in_array($peer, ['127.0.0.1','::1'], true);
        $port = $local ? (string)($server['HTTP_X_HORUS_PUBLIC_PORT'] ?? '') : '';
        $scheme = $local ? (string)($server['HTTP_X_HORUS_PUBLIC_SCHEME'] ?? '') : '';
        if (preg_match('/^[1-9][0-9]{0,4}$/D', $port) && (int)$port <= 65535
            && in_array($scheme, ['http','https'], true)) {
            $server['HORUS_ACTIVATION_PUBLIC_PORT'] = (int)$port;
            $server['HORUS_ACTIVATION_PUBLIC_SCHEME'] = $scheme;
            $server['HORUS_ACTIVATION_HTTP_ENTRY'] = $scheme === 'http'
                && ($server['HTTP_X_HORUS_ACTIVATION_HTTP_ENTRY'] ?? '') === '1';
        } else {
            $server['HORUS_ACTIVATION_PUBLIC_PORT'] = (int)($server['SERVER_PORT'] ?? 0);
            $server['HORUS_ACTIVATION_PUBLIC_SCHEME'] = in_array($server['HTTPS'] ?? '', ['on','1'], true) ? 'https' : 'http';
            $server['HORUS_ACTIVATION_HTTP_ENTRY'] = false;
        }
        return $server;
    }

    /** A stale or normalized nginx map must never fall through to another API. */
    public static function httpEntryFailure(array $server, string $directory): ?array {
        if (empty($server['HORUS_ACTIVATION_HTTP_ENTRY'])) return null;
        try {
            if (($server['HORUS_ACTIVATION_PUBLIC_SCHEME'] ?? '') !== 'http') {
                return ['status'=>403,'body'=>'{"error":"ACTIVATION_HTTP_ROUTE_REQUIRED"}'];
            }
            $authority = (string)($server['HTTP_HOST'] ?? '');
            $parts = parse_url('http://' . $authority);
            if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
                return ['status'=>403,'body'=>'{"error":"ACTIVATION_HTTP_ROUTE_REQUIRED"}'];
            }
            require_once dirname(__DIR__).'/panel/src/Domain/Activation/ActivationProfiles.php';
            $host = \XcVm\Domain\Activation\ActivationProfiles::host(trim($parts['host'], '[]'));
            $port = (int)($server['HORUS_ACTIVATION_PUBLIC_PORT'] ?? 0);
            $path = (string)parse_url($server['REQUEST_URI'] ?? '', PHP_URL_PATH);
            $profiles = new \XcVm\Domain\Activation\ActivationProfiles(null, $directory);
            $matched = $profiles->match($host, $port, $path, null, 'http');
            if ($matched === null) {
                return ['status'=>403,'body'=>'{"error":"ACTIVATION_HTTP_ROUTE_REQUIRED"}'];
            }
            \XcVm\Domain\Activation\ActivationProfiles::route($matched['route']);
            return null;
        } catch (\Throwable) {
            return ['status'=>503,'body'=>'{"error":"ACTIVATION_CONFIGURATION_UNAVAILABLE"}'];
        }
    }
}
