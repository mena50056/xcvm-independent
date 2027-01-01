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
        } else {
            $server['HORUS_ACTIVATION_PUBLIC_PORT'] = (int)($server['SERVER_PORT'] ?? 0);
            $server['HORUS_ACTIVATION_PUBLIC_SCHEME'] = in_array($server['HTTPS'] ?? '', ['on','1'], true) ? 'https' : 'http';
        }
        return $server;
    }
}
