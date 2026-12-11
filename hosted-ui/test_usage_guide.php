<?php
declare(strict_types=1);
require __DIR__ . '/server/UsageGuide.php';

function ensure(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
foreach (['client', 'manager'] as $scope) {
    $guide = HorusHostedUsageGuide::read($scope, 'AZIPTV');
    ensure($guide['scope'] === $scope && count($guide['pages']) > 0, 'Expected authenticated application scope');
    ensure((bool) preg_match('/^[a-f0-9]{64}$/D', $guide['version']), 'Content version is derived from shipped data');
    $ids = array_column($guide['pages'], 'id');
    foreach ($guide['pages'] as $page) {
        ensure(str_starts_with($page['id'], $scope . ':'), 'Cross-scope topic leaked');
        ensure(!array_intersect(['sources', 'route', 'kind'], array_keys($page)), 'Technical source metadata leaked');
        ensure(!array_diff($page['related'], $ids), 'Related topics must stay inside permitted results');
        ensure(is_string($page['title_ar']) && is_string($page['summary']), 'Expected plain text presentation values');
    }
    ensure(in_array($scope === 'client' ? 'client:main' : 'manager:security', $ids, true), 'Expected current page topic');
    if ($scope === 'client') {
        $payload = json_encode($guide, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        ensure(!preg_match('/horus|حورس/iu', $payload), 'Customer guide must use the tenant identity');
        ensure(!in_array('manager:security', $ids, true), 'Client cannot read manager guide');
    }
}
try {
    HorusHostedUsageGuide::read('admin');
    throw new RuntimeException('Unexpected accepted scope');
} catch (InvalidArgumentException $expected) {
    ensure($expected->getMessage() === 'INVALID_GUIDE_SCOPE', 'Expected strict server-owned scope');
}
echo "PASS hosted usage guide scope, source stripping, related-topic filtering and tenant identity\n";
