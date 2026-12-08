<?php
declare(strict_types=1);

namespace XcVm\Domain\Stream;

use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Bouquet\BouquetService;

/** Validate a single content item's explicit server-relay configuration. */
final class DirectProxyConfig {
    public static function normalize(array $stream): array {
        if ((int) ($stream['direct_proxy'] ?? 0) === 1) {
            $stream['direct_source'] = 1;
        }
        return $stream;
    }

    /**
     * A protected direct source is served only by explicitly selected, enabled
     * streaming servers. A temporary outage does not make its saved owner invalid.
     *
     * @param array|null $tree The source root and its children from jstree.
     * @param array<int,array> $servers ServerRepository::getAll(), keyed by id.
     */
    public static function validate(array $stream, ?array $tree, array $servers): ?string {
        if ((int) ($stream['direct_proxy'] ?? 0) !== 1) {
            return null;
        }
        $selected = [];
        foreach ($tree ?? [] as $node) {
            if (!is_array($node)) {
                return 'direct_proxy_server_invalid';
            }
            if (($node['id'] ?? null) === 'source' && ($node['parent'] ?? null) === '#') {
                continue;
            }
            $rawId = $node['id'] ?? null;
            if ((!is_int($rawId) && !is_string($rawId))
                || !preg_match('/^[1-9][0-9]*$/D', (string) $rawId)
                || strlen((string) $rawId) > 10
                || (int) $rawId > 2147483647
                || ($node['parent'] ?? null) !== 'source') {
                return 'direct_proxy_server_invalid';
            }
            $id = (int) $rawId;
            $server = $servers[$id] ?? null;
            if (isset($selected[$id]) || !is_array($server)
                || (int) ($server['enabled'] ?? 0) !== 1
                || (int) ($server['server_type'] ?? -1) !== 0
                || (int) ($server['timeshift_only'] ?? 0) !== 0) {
                return 'direct_proxy_server_invalid';
            }
            $selected[$id] = true;
        }
        return $selected ? null : 'direct_proxy_server_required';
    }

    /** Resolve a batch editor's server operation without dropping existing LBs. */
    public static function finalServers(array $existing, ?array $tree = null, ?string $mode = null): array {
        $existing = array_values(array_unique(array_map('intval', $existing)));
        if ($mode === null) {
            return $existing;
        }
        if (!in_array($mode, ['ADD', 'SET', 'DEL'], true) || $tree === null) {
            throw new \InvalidArgumentException('direct_proxy_server_invalid');
        }
        $selected = [];
        foreach ($tree as $node) {
            if (!is_array($node)) {
                throw new \InvalidArgumentException('direct_proxy_server_invalid');
            }
            if (($node['id'] ?? null) === 'source' && ($node['parent'] ?? null) === '#') {
                continue;
            }
            $id = $node['id'] ?? null;
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || strlen((string) $id) > 10 || (int) $id > 2147483647
                || ($node['parent'] ?? null) !== 'source' || isset($selected[(int) $id])) {
                throw new \InvalidArgumentException('direct_proxy_server_invalid');
            }
            $selected[(int) $id] = true;
        }
        $ids = array_keys($selected);
        return match ($mode) {
            'SET' => $ids,
            'ADD' => array_values(array_unique(array_merge($existing, $ids))),
            'DEL' => array_values(array_diff($existing, $ids)),
        };
    }

    /** Publish only the saved item, so a successful policy change takes effect now. */
    public static function refresh(object $db, int $id): bool {
        if ($id < 1) {
            return false;
        }
        try {
            if (!SettingsManager::get('enable_cache')) {
                // Do not leave an old redirect entry for a later cache enable.
                StreamCacheBuilder::remove($id);
                return true;
            }
            $rows = StreamCacheBuilder::streamRows($db, [$id]);
            if (count($rows ?? []) !== 1 || (int) ($rows[0]['id'] ?? 0) !== $id) {
                throw new \RuntimeException('DIRECT_PROXY_CACHE_ROW');
            }
            $servers = StreamCacheBuilder::serverMap($db, [$id]);
            if (!empty($rows[0]['direct_proxy']) && empty($servers[$id])) {
                throw new \RuntimeException('DIRECT_PROXY_CACHE_SERVER');
            }
            $bouquets = BouquetService::getMapEntry($id);
            if (!is_array($bouquets) || !StreamCacheBuilder::write($id,
                StreamCacheBuilder::entry($rows[0], $bouquets, $servers[$id] ?? []))) {
                throw new \RuntimeException('DIRECT_PROXY_CACHE_WRITE');
            }
            return true;
        } catch (\Throwable) {
            // A failed refresh must not keep serving the old upstream redirect.
            try {
                StreamCacheBuilder::remove($id);
            } catch (\Throwable) {
                // The caller reports failure; queued invalidation remains intact.
            }
            return false;
        }
    }
}
