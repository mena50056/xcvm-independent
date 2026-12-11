<?php
declare(strict_types=1);

/** Read-only presentation data. Call only after the enclosing application's session check. */
final class HorusHostedUsageGuide
{
    public static function read(string $scope, string $brand = ''): array
    {
        if (!in_array($scope, ['client', 'manager'], true)) {
            throw new InvalidArgumentException('INVALID_GUIDE_SCOPE');
        }
        $root = dirname(__DIR__, 2);
        $file = $root . '/panel/src/resources/manual/pages/customer-reseller.json';
        if (!is_file($file)) $file = $root . '/docs/manual/pages/customer-reseller.json';
        $raw = @file_get_contents($file);
        if ($raw === false || strlen($raw) > 2097152) throw new RuntimeException('GUIDE_UNAVAILABLE');
        $document = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        $pages = [];
        // The response is constructed from an allowlist, not a client-selected scope or source path.
        foreach ($document['pages'] ?? [] as $page) {
            if (($page['scope'] ?? null) !== $scope || !is_string($page['id'] ?? null)
                || !str_starts_with($page['id'], $scope . ':')) continue;
            $safe = ['id' => $page['id']];
            foreach (['title_ar', 'category', 'summary'] as $field) $safe[$field] = self::text($page[$field] ?? '', $scope, $brand);
            foreach (['prerequisites', 'steps', 'actions', 'verification', 'troubleshooting'] as $field) {
                $safe[$field] = array_map(static fn($value) => self::text($value, $scope, $brand), array_values(array_filter($page[$field] ?? [], 'is_string')));
            }
            $safe['fields'] = [];
            foreach ($page['fields'] ?? [] as $field) {
                if (is_string($field['name'] ?? null) && is_string($field['description'] ?? null))
                    $safe['fields'][] = ['name' => self::text($field['name'], $scope, $brand), 'description' => self::text($field['description'], $scope, $brand)];
            }
            $safe['related'] = array_values(array_filter($page['related'] ?? [], static fn($id) => is_string($id) && str_starts_with($id, $scope . ':')));
            $pages[$safe['id']] = $safe;
        }
        foreach ($pages as &$page) $page['related'] = array_values(array_filter($page['related'], static fn($id) => isset($pages[$id])));
        unset($page);
        if (!$pages) throw new RuntimeException('GUIDE_UNAVAILABLE');
        return ['scope' => $scope, 'pages' => array_values($pages), 'version' => hash('sha256', $raw)];
    }

    private static function text(mixed $value, string $scope, string $brand): string
    {
        $text = is_string($value) ? $value : '';
        return $scope === 'client' && $brand !== '' ? str_ireplace(['حورس', 'Horus'], $brand, $text) : $text;
    }
}
