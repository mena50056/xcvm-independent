<?php
declare(strict_types=1);

require dirname(__DIR__) . '/panel/src/Core/Auth/Authorization.php';
require dirname(__DIR__) . '/panel/src/Core/Auth/PageAuthorization.php';
require dirname(__DIR__) . '/panel/src/Core/Http/RequestManager.php';
require dirname(__DIR__) . '/panel/src/Core/Documentation/GuideAccess.php';

use XcVm\Core\Documentation\GuideAccess;
use XcVm\Core\Http\RequestManager;

function expect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function article(string $scope, string $route, string $kind = 'page'): array {
    return ['id' => "$scope:$route", 'scope' => $scope, 'route' => $route, 'kind' => $kind,
        'title_ar' => 'عنوان', 'category' => 'تصنيف', 'summary' => 'وصف الصفحة',
        'prerequisites' => ['PRIVILEGED_PRECONDITION'], 'steps' => ['PRIVILEGED_STEP'],
        'fields' => [['name' => 'PRIVILEGED_FIELD', 'description' => 'PRIVILEGED_FIELD_HELP']],
        'actions' => ['PRIVILEGED_ACTION'], 'verification' => ['PRIVILEGED_CHECK'],
        'troubleshooting' => ['PRIVILEGED_RECOVERY'], 'related' => [],
        'sources' => [['file' => 'INTERNAL_SOURCE', 'line' => 1]], 'future_private_key' => 'INTERNAL_FUTURE'];
}
function admin(array $advanced, int $group = 2): void {
    $GLOBALS['rUserInfo'] = ['id' => 10, 'member_group_id' => $group];
    $GLOBALS['rPermissions'] = ['is_admin' => 1, 'is_reseller' => 0, 'advanced' => $advanced];
}
$db = new stdClass(); // adv permission checks use truthiness, never business SQL.
RequestManager::set(['id' => 'admin:movie', 'import' => 1, 'sentinel' => 'kept']);
unset($GLOBALS['rUserInfo'], $GLOBALS['rPermissions']);
expect(!GuideAccess::allows('admin', article('admin', 'dashboard')), 'Anonymous read allowed');
expect(GuideAccess::project('admin', article('admin', 'settings')) === [], 'Denied projection leaked');
admin(['movies']);
expect(GuideAccess::allows('admin', article('admin', 'movies')), 'Allowed list denied');
expect(!GuideAccess::allows('admin', article('admin', 'movie')), 'Read-only list capability exposed editing article');
expect(!GuideAccess::allows('admin', article('admin', 'settings')), 'Unrelated topic leaked');
expect(!GuideAccess::allows('admin', article('admin', 'new_unreviewed_route')), 'Unknown page inherited default allow');
expect(GuideAccess::allows('admin', article('admin', 'dashboard')), 'Explicit common page denied');
$limited = GuideAccess::project('admin', article('admin', 'movies'));
expect(!str_contains(json_encode($limited), 'PRIVILEGED_'), 'Limited user received protected instructions');
expect(!str_contains(json_encode($limited), 'INTERNAL_'), 'Sources or future raw metadata leaked');
expect(($limited['restricted'] ?? false) === true && $limited['summary'] === 'وصف الصفحة', 'Safe overview missing');
admin(['add_movie']);
expect(GuideAccess::allows('admin', article('admin', 'movie')), 'Create-only user denied topic because help query contains id/import');
expect(GuideAccess::contextAllowed('admin', article('admin', 'movie'), false), 'Create context denied');
expect(!GuideAccess::contextAllowed('admin', article('admin', 'movie'), true), 'Create permission authorized edit context');
expect(RequestManager::getAll() === ['id' => 'admin:movie', 'import' => 1, 'sentinel' => 'kept'], 'Permission check mutated request');
admin(['edit_movie']);
expect(GuideAccess::allows('admin', article('admin', 'movie')), 'Edit-only article denied');
expect(!GuideAccess::contextAllowed('admin', article('admin', 'movie'), false), 'Edit permission authorized create context');
admin(['settings']);
expect(GuideAccess::allows('admin', article('admin', 'modules')), 'Module settings gate lost');
expect(!GuideAccess::allows('admin', article('admin', 'catalog_mirror')), 'Full-admin library topic leaked');
admin(['movies']);
expect(!GuideAccess::allows('admin', article('admin', 'modules')), 'Extra controller module gate bypassed');
admin(['database']);
expect(GuideAccess::allows('admin', article('admin', 'database')), 'Database topic gate missing');
admin([]);
expect(GuideAccess::allows('admin', article('admin', 'proxy')), 'Real proxy configuration page mistaken for player utility');
$full = GuideAccess::project('admin', article('admin', 'settings'));
expect(in_array('PRIVILEGED_ACTION', $full['actions'], true), 'Full admin recipe removed');
expect(!isset($full['sources'], $full['future_private_key']), 'Raw metadata sent even to full admin');
expect(!GuideAccess::allows('admin', article('reseller', 'lines')), 'Cross-scope row accepted');
expect(!GuideAccess::allows('reseller', article('reseller', 'dashboard')), 'Admin global silently became reseller session');
foreach (['utility', 'action', 'redirect'] as $kind) expect(!GuideAccess::allows('admin', article('admin', 'settings', $kind)), 'Non-reader kind accepted');
foreach (['login', 'logout', 'session', 'api', 'post', 'table', 'resize', 'index'] as $route) expect(!GuideAccess::allows('admin', article('admin', $route)), 'Internal/action route accepted');
foreach (['../settings', 'settings.php', 'settings/../../secret'] as $route) expect(!GuideAccess::allows('admin', article('admin', $route)), 'Unvalidated route accepted');
$GLOBALS['rUserInfo'] = ['id' => 20];
$GLOBALS['rPermissions'] = ['is_reseller' => 1, 'is_admin' => 0, 'create_line' => 1, 'create_mag' => 0, 'can_view_vod' => 0];
expect(GuideAccess::allows('reseller', article('reseller', 'lines')), 'Reseller line permission ignored');
expect(GuideAccess::allows('reseller', article('reseller', 'active_code')), 'Reseller active codes not mapped to line permission');
expect(!GuideAccess::allows('reseller', article('reseller', 'mags')), 'Reseller MAG permission bypassed');
expect(!GuideAccess::allows('reseller', article('reseller', 'movies')), 'Reseller VOD permission bypassed');
expect(!GuideAccess::allows('reseller', article('reseller', 'users')), 'Reseller subordinate permission bypassed');
expect(!GuideAccess::allows('reseller', article('reseller', 'unknown')), 'Unknown reseller topic opened');
expect(!str_contains(json_encode(GuideAccess::project('reseller', article('reseller', 'lines'))), 'PRIVILEGED_'), 'Reseller received unscoped trials/credit instructions');
$GLOBALS['rPermissions']['create_line'] = 0;
expect(!GuideAccess::allows('reseller', article('reseller', 'active_code')), 'Revoked line permission cached');
expect(!GuideAccess::allows('admin', article('admin', 'dashboard')), 'Reseller became admin');
$GLOBALS['rUserInfo'] = ['id' => 30]; unset($GLOBALS['rPermissions']);
expect(GuideAccess::allows('player', article('player', 'movies')), 'Authenticated player topic denied');
expect(GuideAccess::allows('player_v2', article('player_v2', 'watch', 'alias')), 'Player alias denied');
expect(!GuideAccess::allows('player', article('admin', 'movies')), 'Player admin documentation leak');
expect(!GuideAccess::allows('player', article('player', 'settings')), 'Unknown player scope topic opened');
expect(!GuideAccess::allows('player', article('player', 'proxy')), 'Player proxy utility mistaken for guide page');
expect(!GuideAccess::allows('client', article('client', 'main')), 'Native ACL accepted hosted auth without separate gateway');
echo "PASS: usage guide scope, page capabilities, add/edit context, revoked permissions, conservative operations and internal-data filtering\n";
