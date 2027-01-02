<?php
declare(strict_types=1);

namespace XcVm\Domain\Line;

/** Metadata-only paging over an already ordered, freshly admitted ID list. */
final class TrendLegacyCatalogPager {
    public const BATCH_SIZE = 512;

    private static function id(mixed $value): int {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)
            || (int) $value > 2147483647) {
            throw new \InvalidArgumentException('INVALID_TREND_CATALOG_ID');
        }
        return (int) $value;
    }

    private static function matches(mixed $encoded, ?int $category): bool {
        if ($category === null) return true;
        if (!is_string($encoded)) return false;
        try { $values = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { return false; }
        if (!is_array($values) || !array_is_list($values)) return false;
        foreach ($values as $value) {
            if ((is_int($value) || is_string($value))
                && preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)
                && (int) $value <= 2147483647 && (int) $value === $category) return true;
        }
        return false;
    }

    /**
     * The caller supplies only authorized IDs in the required display order.
     * No source URLs, names, credentials, or full catalogue rows are loaded.
     * Category filtering and missing-row removal happen before offset/limit.
     *
     * @return int[]
     */
    public static function page(object $db, array $orderedAuthorizedIds, ?int $category,
        int $offset, int $limit, string $kind = 'stream'): array {
        if ($offset < 0 || $limit < 1 || $limit > 5000
            || $category !== null && ($category < 1 || $category > 2147483647)
            || !in_array($kind, ['stream', 'series'], true)) {
            throw new \InvalidArgumentException('INVALID_TREND_CATALOG_PAGE');
        }
        if (!$orderedAuthorizedIds || $offset >= count($orderedAuthorizedIds)) return [];
        if (!is_callable([$db, 'query']) || !is_callable([$db, 'get_rows'])) {
            throw new \RuntimeException('TREND_CATALOG_METADATA_UNAVAILABLE');
        }
        $table = $kind === 'series' ? 'streams_series' : 'streams';
        $seen = []; $batch = []; $result = []; $matching = 0;
        $consume = static function (array $ids) use ($db, $table, $category, $offset,
            $limit, &$matching, &$result): bool {
            if (!$ids) return false;
            $sql = 'SELECT `id`,`category_id` FROM `'.$table.'` WHERE `id` IN ('
                .implode(',', array_fill(0, count($ids), '?')).')';
            if ($db->query($sql, ...$ids) === false) {
                throw new \RuntimeException('TREND_CATALOG_METADATA_UNAVAILABLE');
            }
            $rows = $db->get_rows();
            if (!is_array($rows)) throw new \RuntimeException('TREND_CATALOG_METADATA_UNAVAILABLE');
            $requested = array_fill_keys($ids, true); $byId = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !array_key_exists('id', $row)) continue;
                try { $id = self::id($row['id']); }
                catch (\InvalidArgumentException) { continue; }
                // A database adapter cannot widen the server-admitted ID set.
                if (isset($requested[$id])) $byId[$id] = $row['category_id'] ?? null;
            }
            foreach ($ids as $id) {
                if (!array_key_exists($id, $byId) || !self::matches($byId[$id], $category)) continue;
                if ($matching++ < $offset) continue;
                $result[] = $id;
                if (count($result) === $limit) return true;
            }
            return false;
        };
        foreach ($orderedAuthorizedIds as $value) {
            $id = self::id($value);
            if (isset($seen[$id])) continue;
            $seen[$id] = true; $batch[] = $id;
            if (count($batch) === self::BATCH_SIZE) {
                if ($consume($batch)) return $result;
                $batch = [];
            }
        }
        $consume($batch);
        return $result;
    }
}
