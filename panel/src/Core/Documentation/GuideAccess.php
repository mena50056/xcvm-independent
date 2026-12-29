<?php
declare(strict_types=1);

namespace XcVm\Core\Documentation;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Auth\PageAuthorization;
use XcVm\Core\Http\RequestManager;

/**
 * Permission boundary for the native-panel manual, after scope session validation.
 *
 * Scope comes from a fixed controller, never a browser-supplied role. Manual
 * records are static documentation, not identifiers of customer/business data.
 */
final class GuideAccess {
    private const SCOPES = ['admin', 'reseller', 'player', 'player_v2'];
    private const ADMIN_COMMON = ['dashboard', 'edit_profile', 'report_issue', 'usage_guide'];
    private const RESELLER_COMMON = ['dashboard', 'edit_profile', 'tickets', 'ticket', 'ticket_view', 'category_templates', 'category_template', 'usage_guide'];
    private const RESELLER_FLAGS = [
        'user' => 'create_sub_resellers', 'users' => 'create_sub_resellers', 'user_logs' => 'create_sub_resellers',
        'line' => 'create_line', 'lines' => 'create_line', 'active_code' => 'create_line',
        'active_codes' => 'create_line', 'active_codes_batch' => 'create_line', 'active_code_groups' => 'create_line',
        'mag' => 'create_mag', 'mags' => 'create_mag', 'enigma' => 'create_enigma', 'enigmas' => 'create_enigma',
        'streams' => 'can_view_vod', 'movies' => 'can_view_vod', 'episodes' => 'can_view_vod',
        'radios' => 'can_view_vod', 'created_channels' => 'can_view_vod', 'epg_view' => 'can_view_vod',
        'live_connections' => 'reseller_client_connection_logs', 'line_activity' => 'reseller_client_connection_logs',
    ];
    private const PLAYER_PAGES = ['index', 'live', 'movies', 'movie', 'series', 'episodes', 'profile', 'usage_guide'];
    private const PLAYER_V2_PAGES = ['index', 'live', 'movies', 'movie', 'series', 'episodes', 'series_detail', 'profile', 'radio', 'player', 'watch', 'search', 'favorites', 'usage_guide'];

    public static function allows(string $scope, array $row): bool {
        if (!self::validRecord($scope, $row) || !self::hasIdentity($scope)) {
            return false;
        }
        $route = $row['route'];
        if ($scope === 'player' || $scope === 'player_v2') {
            return in_array($route, $scope === 'player' ? self::PLAYER_PAGES : self::PLAYER_V2_PAGES, true);
        }
        if ($scope === 'reseller') {
            if (isset(self::RESELLER_FLAGS[$route])) {
                return Authorization::hasResellerPermissions(self::RESELLER_FLAGS[$route]);
            }
            return in_array($route, self::RESELLER_COMMON, true);
        }
        return self::adminPage($route, false) || self::adminPage($route, true);
    }

    /** Check a current add/edit form without letting a help query imitate ?id=. */
    public static function contextAllowed(string $scope, array $row, bool $editing): bool {
        if (!self::allows($scope, $row)) {
            return false;
        }
        return $scope !== 'admin' || self::adminPage($row['route'], $editing);
    }

    /**
     * An article can describe several independently protected operations. The
     * existing prose has no sentence-level capability metadata, so a limited
     * operator receives its permitted page overview, not an unfiltered mutation
     * recipe. Related topics are filtered separately by the reader's catalog.
     */
    public static function project(string $scope, array $row): array {
        if (!self::allows($scope, $row)) {
            return [];
        }
        $allowed = ['id', 'scope', 'route', 'kind', 'title_ar', 'category', 'summary', 'prerequisites', 'steps', 'fields', 'actions', 'verification', 'troubleshooting', 'related'];
        $out = array_intersect_key($row, array_fill_keys($allowed, true));
        if (($scope === 'admin' && !Authorization::isFullAdmin()) || $scope === 'reseller') {
            $out['restricted'] = true;
            $out['prerequisites'] = ['يعرض الدليل الصفحات المسموحة لحسابك فقط. صلاحية فتح الصفحة لا تمنح تلقائيًا صلاحية الإضافة أو التعديل أو الحذف.'];
            $out['steps'] = ['افتح الصفحة من القائمة الخاصة بحسابك، وراجع البيانات المتاحة لك.', 'استخدم الأزرار الظاهرة والمسموحة لحسابك. اطلب من مدير البانل الصلاحية المطلوبة إذا احتجت إجراءً إضافيًا.'];
            $out['fields'] = [];
            $out['actions'] = [];
            $out['verification'] = ['الصفحة متاحة وفق صلاحيات الحساب الحالية؛ لا يغيّر فتح الدليل أي بيانات أو صلاحيات.'];
            $out['troubleshooting'] = ['إذا لم يظهر قسم أو إجراء، راجع صلاحيات حسابك مع مدير البانل. لا يتيح الدليل تجاوز قيود الحساب أو ملكية السجلات.'];
        }
        return $out;
    }

    private static function validRecord(string $scope, array $row): bool {
        return in_array($scope, self::SCOPES, true)
            && ($row['scope'] ?? null) === $scope
            && is_string($row['route'] ?? null)
            && preg_match('/^[a-z][a-z0-9_]*$/D', $row['route']) === 1
            && ($row['id'] ?? null) === $scope . ':' . $row['route']
            && in_array($row['kind'] ?? 'page', ['page', 'alias'], true)
            && !in_array($row['route'], ['login', 'logout', 'session', 'post', 'api', 'table', 'resize', 'listings', 'refresh'], true)
            && !(in_array($scope, ['player', 'player_v2'], true) && $row['route'] === 'proxy')
            && !(in_array($scope, ['admin', 'reseller'], true) && $row['route'] === 'index');
    }

    private static function hasIdentity(string $scope): bool {
        $user = $GLOBALS['rUserInfo'] ?? null;
        if (!is_array($user) || (int) ($user['id'] ?? 0) <= 0) {
            return false;
        }
        if ($scope === 'admin') {
            return !empty($GLOBALS['rPermissions']['is_admin']);
        }
        if ($scope === 'reseller') {
            return !empty($GLOBALS['rPermissions']['is_reseller']);
        }
        return true; // PlayerScopeBootstrap has verified the subscriber and expiry.
    }

    private static function adminPage(string $route, bool $editing): bool {
        if (Authorization::isFullAdmin()) {
            return true;
        }
        if (in_array($route, self::ADMIN_COMMON, true)) {
            return true;
        }
        if (in_array($route, ['catalog_mirror', 'independent_updates'], true)) {
            return false;
        }
        if ($route === 'modules') {
            return Authorization::check('adv', 'settings');
        }
        if ($route === 'database') {
            return Authorization::check('adv', 'database');
        }
        if ($route === 'ondemand') {
            return Authorization::check('adv', 'stream_tools');
        }
        if ($route === 'stream_category' && $editing && !Authorization::check('adv', 'edit_cat')) {
            return false;
        }
        // Import is a mode of a real form, not a flag on the help request. Check
        // clean page rules, explicitly supplying add/edit, and restore context.
        $request = RequestManager::getAll();
        $clean = $request;
        unset($clean['import']);
        RequestManager::set($clean);
        try {
            return PageAuthorization::checkPermissions($route, $editing, false);
        } finally {
            RequestManager::set($request);
        }
    }
}
