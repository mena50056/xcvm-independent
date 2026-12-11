<?php
declare(strict_types=1);
namespace XcVm\Core\Documentation;

/** Loads the same reviewed source used by the operator manual, never tenant records. */
final class UsageGuide {
    public static function pages(string $scope): array {
        require_once dirname(__DIR__, 4) . '/runtime/ui-shared/Branding.php';
        $brand = \Horus\Ui\Branding::publicData();
        $pages = [];
        foreach (glob(dirname(__DIR__, 2) . '/resources/manual/pages/*.json') ?: [] as $file) {
            $document = json_decode((string) file_get_contents($file), true, 128, JSON_THROW_ON_ERROR);
            foreach ($document['pages'] ?? [] as $row) {
                if (($row['scope'] ?? '') === $scope && GuideAccess::allows($scope, $row)) {
                    $safe = GuideAccess::project($scope, $row);
                    if ($scope === 'admin' && empty($safe['restricted']) && in_array($row['route'], ['settings', 'cache'], true)) {
                        $settingsFile = dirname(__DIR__, 2) . '/resources/manual/settings.json';
                        $settings = json_decode((string)file_get_contents($settingsFile), true, 32, JSON_THROW_ON_ERROR);
                        $safe['fields'] = array_merge($safe['fields'] ?? [], $settings[$row['route']] ?? []);
                    }
                    if ($brand['custom']) {
                        foreach (['title_ar', 'category', 'summary', 'prerequisites', 'steps', 'fields', 'actions', 'verification', 'troubleshooting'] as $key) {
                            if (isset($safe[$key])) { $safe[$key] = self::brandText($safe[$key], $brand['name']); }
                        }
                    }
                    $pages[] = $safe;
                }
            }
        }
        $ids = array_fill_keys(array_column($pages, 'id'), true);
        foreach ($pages as &$row) {
            $row['related'] = array_values(array_filter($row['related'] ?? [], static fn($id) => isset($ids[$id])));
        }
        return $pages;
    }

    private static function brandText(mixed $value, string $brand): mixed {
        if (is_string($value)) { return str_ireplace(['حورس', 'Horus'], $brand, $value); }
        if (is_array($value)) { return array_map(static fn($item) => self::brandText($item, $brand), $value); }
        return $value;
    }
}
