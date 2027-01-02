<?php
declare(strict_types=1);
namespace XcVm\Domain\External;

/** Read-only source order. Unowned rows and their existing slots stay untouched. */
final class CatalogMirrorOrder
{
    private const BATCH = 500;

    private static function id(mixed $value): ?int
    {
        if (!(is_int($value) || is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)) return null;
        $id = (int) $value;
        return $id <= 2147483647 ? $id : null;
    }

    private static function rowId(mixed $row, string $key = 'stream_id'): ?int
    {
        return is_array($row) ? self::id($row[$key] ?? $row['id'] ?? null) : null;
    }

    /** @return array<int,array{group:string,position:int}> */
    private static function positions(array $ids, ?\PDO $pdo, string $kind = 'episode'): array
    {
        if ($pdo === null) { global $db; $pdo = isset($db->dbh) && $db->dbh instanceof \PDO ? $db->dbh : null; }
        if ($pdo === null) return [];
        $unique = [];
        foreach ($ids as $value) if (($id = self::id($value)) !== null) $unique[$id] = $id;
        if (count($unique) < 2) return [];
        $map = [];
        try {
            foreach (array_chunk(array_values($unique), self::BATCH) as $batch) {
                $join = $kind === 'series' ? 'streams_series' : 'streams';
                $where = match ($kind) {
                    'series' => "m.target_table='streams_series' AND m.kind='series'",
                    'live' => "m.target_table='streams' AND m.kind='live'",
                    'movie' => "m.target_table='streams' AND m.kind='movie'",
                    'all' => "m.target_table='streams' AND m.kind IN ('episode','live','movie')",
                    default => "m.target_table='streams' AND m.kind='episode'",
                };
                $sql = 'SELECT m.target_id,m.source_uuid,m.kind,m.position,' . ($kind === 'series' ? '0 AS series_no' : 's.series_no') . ' FROM catalog_mirror_items m '
                    . 'INNER JOIN ' . $join . ' s ON s.id=m.target_id WHERE ' . $where . ' '
                    . 'AND m.target_id IN (' . implode(',', array_fill(0, count($batch), '?')) . ')';
                $statement = @$pdo->prepare($sql);
                if (!$statement || !@$statement->execute($batch)) return [];
                while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
                    $id = self::id($row['target_id'] ?? null);
                    $series = self::id($row['series_no'] ?? null);
                    $rowKind = $row['kind'] ?? '';
                    if ($id === null || ($rowKind === 'episode' && $series === null) || !in_array($rowKind, ['episode','live','movie','series'], true)
                        || !preg_match('/^[a-f0-9]{32}$/D', (string) ($row['source_uuid'] ?? ''))
                        || !is_numeric($row['position'] ?? null) || (int) $row['position'] < 0) continue;
                    $map[$id] = ['group' => $row['source_uuid'] . ':' . $rowKind . ($rowKind === 'episode' ? ':' . $series : ''), 'position' => (int) $row['position']];
                }
            }
        } catch (\Throwable) {
            // Old installs have no mapping table. A failed read must preserve their original order.
            return [];
        }
        return $map;
    }

    /** Stable sorting within owned source/series slots, preserving list versus keyed-array shape. */
    private static function ordered(array $values, array $positions, callable $id): array
    {
        if (count($values) < 2 || $positions === []) return $values;
        $entries = [];
        $groups = [];
        foreach ($values as $key => $value) {
            $index = count($entries);
            $entry = ['key' => $key, 'value' => $value, 'index' => $index];
            $item = $id($value);
            if ($item !== null && isset($positions[$item])) {
                $entry['position'] = $positions[$item]['position'];
                $groups[$positions[$item]['group']][] = $index;
            }
            $entries[] = $entry;
        }
        foreach ($groups as $slots) {
            if (count($slots) < 2) continue;
            $members = array_map(static fn(int $slot): array => $entries[$slot], $slots);
            usort($members, static fn(array $a, array $b): int => ($a['position'] <=> $b['position']) ?: ($a['index'] <=> $b['index']));
            foreach ($slots as $index => $slot) $entries[$slot] = $members[$index];
        }
        if (array_is_list($values)) return array_map(static fn(array $entry): mixed => $entry['value'], $entries);
        $out = [];
        foreach ($entries as $entry) $out[$entry['key']] = $entry['value'];
        return $out;
    }

    public static function rows(array $rows, ?\PDO $pdo = null, string $idKey = 'stream_id'): array
    {
        $ids = array_map(static fn(mixed $row): ?int => self::rowId($row, $idKey), $rows);
        return self::ordered($rows, self::positions($ids, $pdo), static fn(mixed $row): ?int => self::rowId($row, $idKey));
    }

    public static function ids(array $ids, ?\PDO $pdo = null): array
    {
        return self::ordered($ids, self::positions($ids, $pdo, 'all'), static fn(mixed $value): ?int => self::id($value));
    }

    /** Source ordering for a bounded series page, without loading series metadata. */
    public static function seriesIds(array $ids, ?\PDO $pdo = null): array
    {
        return self::ordered($ids, self::positions($ids, $pdo, 'series'), static fn(mixed $value): ?int => self::id($value));
    }

    /** Final API rows retain source order even when global defaults sort newest first. */
    public static function catalog(array $rows, string $kind, string $idKey = 'stream_id', ?\PDO $pdo = null): array
    {
        if (!in_array($kind, ['live','movie','series'], true)) return $rows;
        $ids = array_map(static fn(mixed $row): ?int => self::rowId($row, $idKey), $rows);
        $positions = self::positions($ids, $pdo, $kind);
        $ordered = self::ordered($rows, $positions, static fn(mixed $row): ?int => self::rowId($row, $idKey));
        if ($ordered === $rows) return $rows;
        $original = array_values($rows); $index = 0;
        foreach ($ordered as &$row) {
            if (is_array($row) && isset($positions[self::rowId($row, $idKey)]) && array_key_exists('num', $row) && array_key_exists('num', $original[$index])) {
                $row['num'] = $original[$index]['num'];
            }
            $index++;
        }
        unset($row);
        return $ordered;
    }

    private static function groupedWithPositions(array $seasons, array $positions): array
    {
        if ($positions === []) return $seasons;
        $entries = [];
        $groups = [];
        foreach ($seasons as $season => $rows) {
            $index = count($entries);
            $entry = ['key' => $season, 'value' => $rows, 'index' => $index];
            if (is_array($rows)) {
                $entry['value'] = self::ordered($rows, $positions, static fn(mixed $row): ?int => self::rowId($row));
                $group = null; $first = PHP_INT_MAX; $pure = count($rows) > 0;
                foreach ($rows as $row) {
                    $id = self::rowId($row);
                    if ($id === null || !isset($positions[$id]) || ($group !== null && $group !== $positions[$id]['group'])) { $pure = false; break; }
                    $group = $positions[$id]['group']; $first = min($first, $positions[$id]['position']);
                }
                // A mixed/manual season stays in its existing slot, with its unknown episode slots preserved.
                if ($pure && $group !== null) { $entry['position'] = $first; $groups[$group][] = $index; }
            }
            $entries[] = $entry;
        }
        foreach ($groups as $slots) {
            $members = array_map(static fn(int $slot): array => $entries[$slot], $slots);
            usort($members, static fn(array $a, array $b): int => ($a['position'] <=> $b['position']) ?: ($a['index'] <=> $b['index']));
            foreach ($slots as $index => $slot) $entries[$slot] = $members[$index];
        }
        $out = [];
        foreach ($entries as $entry) $out[$entry['key']] = $entry['value'];
        return $out;
    }

    private static function seasonIds(array $seasons): array
    {
        $ids = [];
        foreach ($seasons as $rows) if (is_array($rows)) foreach ($rows as $row) if (($id = self::rowId($row)) !== null) $ids[] = $id;
        return $ids;
    }

    public static function grouped(array $seasons, ?\PDO $pdo = null): array
    {
        return self::groupedWithPositions($seasons, self::positions(self::seasonIds($seasons), $pdo));
    }

    /** Multiple local series share bounded mapping reads; outer series/bouquet order is never changed. */
    public static function collections(array $series, ?\PDO $pdo = null): array
    {
        $ids = [];
        foreach ($series as $seasons) if (is_array($seasons)) foreach (self::seasonIds($seasons) as $id) $ids[] = $id;
        $positions = self::positions($ids, $pdo);
        if ($positions === []) return $series;
        foreach ($series as $key => $seasons) if (is_array($seasons)) $series[$key] = self::groupedWithPositions($seasons, $positions);
        return $series;
    }

    /** Reassert already prepared episode order after a generic playlist sorter, leaving unowned slots unchanged. */
    public static function playlist(array $ids, array $episodeReference, ?\PDO $pdo = null): array
    {
        $ids = self::ids($ids, $pdo);
        $known = self::positions($episodeReference, $pdo);
        if ($known === []) return $ids;
        $positions = [];
        foreach ($episodeReference as $index => $value) if (($id = self::id($value)) !== null && isset($known[$id]) && !isset($positions[$id])) {
            $positions[$id] = ['group' => 'playlist', 'position' => (int) $index];
        }
        return self::ordered($ids, $positions, static fn(mixed $value): ?int => self::id($value));
    }
}
