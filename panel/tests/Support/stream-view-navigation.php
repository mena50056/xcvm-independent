<?php
declare(strict_types=1);

// A real toolbar/sidebar render with a disposable repository boundary: no SQL,
// saved source data, HTTP request, worker or application configuration is used.
namespace XcVm\Domain\Stream {
    final class StreamRepository {
        public static array $row = [];
        public static array $lookups = [];
        public static function getById($id): array {
            self::$lookups[] = (int) $id;
            return self::$row;
        }
    }
}

namespace {
    require __DIR__ . '/../../src/vendor/autoload.php';

    use XcVm\Core\Auth\PageAuthorization;
    use XcVm\Core\Http\RequestManager;
    use XcVm\Core\Module\NavbarItem;
    use XcVm\Core\Module\NavbarRegistry;
    use XcVm\Core\Util\Topbar;
    use XcVm\Domain\Stream\StreamRepository;

    define('MAIN_HOME', dirname(__DIR__, 2) . '/src/');
    define('PAGE_NAME', 'stream_view');
    putenv('HORUS_UI_STATE');
    putenv('HORUS_UI_BASE_PATH=/AZIPTV');

    $checks = 0;
    function navigationCheck(bool $condition, string $message): void {
        global $checks;
        if (!$condition) throw new \RuntimeException($message);
        $checks++;
    }
    function navigationSignIn(array $permissions, int $group = 5): void {
        $GLOBALS['db'] = new class {
            public function query(...$arguments) { throw new \RuntimeException('Navigation must not query SQL'); }
        };
        $GLOBALS['rUserInfo'] = ['id' => 9, 'member_group_id' => $group];
        $GLOBALS['rPermissions'] = ['is_admin' => 1, 'advanced' => $permissions];
    }
    function navigationActivePages(string $html): array {
        preg_match_all('~<li class="menu-item active"><a href="([^"]+)"~', $html, $matches);
        return $matches[1];
    }
    // The sidebar fixture tests section selection, not its separately covered
    // visibility predicates. All fixture navigation entries are visible.
    function _xc_nav_visible($item, $mobile, $settings): bool { return true; }
    function _xc_nav_label($item, $language): string { return htmlspecialchars($item->fallbackTitle, ENT_QUOTES); }

    $cases = [
        1 => ['Edit Stream', 'stream', 'edit_stream', 'Manage Streams', 'streams', 'streams'],
        2 => ['Edit Movie', 'movie', 'edit_movie', 'Manage Movies', 'movies', 'movies'],
        3 => ['Edit Channel', 'created_channel', 'edit_cchannel', 'Manage Channels', 'created_channels', 'streams'],
        4 => ['Edit Station', 'radio', 'edit_radio', 'Manage Stations', 'radios', 'radio'],
        5 => ['Edit Episode', 'episode', 'edit_episode', 'View Episodes', 'episodes', 'episodes'],
    ];
    RequestManager::set(['id' => 53, 'type' => 1, 'rStreamType' => 1, 'sid' => 999]);
    foreach ($cases as $type => [$label, $editPage, $permission, $manageLabel, $listPage, $listPermission]) {
        $context = ['rID' => 53, 'rSID' => 7, 'rStreamType' => $type];
        $url = $editPage . '?id=53' . ($type === 5 ? '&sid=7' : '');
        $listURL = $listPage . ($type === 5 ? '?series=7' : '');
        $config = Topbar::config($context)['stream_view'];
        navigationCheck(($config[$label] ?? null) === [$url, $permission], 'Type ' . $type . ' must select its own editor and edit permission');
        navigationCheck(($config[$manageLabel] ?? null) === [$listURL, $listPermission], 'Type ' . $type . ' must return to its own content list');
        navigationCheck(Topbar::config($context + ['rMobile' => true])['stream_view'] === $config, 'Mobile keeps the same typed editor');
        navigationSignIn([$permission]);
        $items = Topbar::items('stream_view', $context);
        navigationCheck(count($items) === 1 && $items[0]['url'] === $url && $items[0]['primary'] === true, 'Only the correct edit permission exposes the typed primary action');
        navigationCheck(PageAuthorization::checkPermissions($editPage, true), 'The offered typed editor accepts its edit permission');
        $wrongPermission = $type === 1 ? 'edit_movie' : 'edit_stream';
        navigationSignIn([$wrongPermission]);
        navigationCheck(!in_array($url, array_column(Topbar::items('stream_view', $context), 'url'), true), 'A different content edit permission cannot expose this editor');
        navigationCheck(!PageAuthorization::checkPermissions($editPage, true), 'A different content edit permission cannot open this editor');
        navigationSignIn([$listPermission]);
        $items = Topbar::items('stream_view', $context);
        navigationCheck(count($items) === 1 && $items[0]['url'] === $listURL, 'A list-only administrator gets the list link without an edit link');
        navigationSignIn(['ticket'], 1);
        navigationCheck(in_array($url, array_column(Topbar::items('stream_view', $context), 'url'), true), 'Full administrator access still includes the typed editor');
    }
    $episode = Topbar::config(['rID' => 53, 'rSID' => 7, 'rStreamType' => 5])['stream_view'];
    navigationCheck(($episode['Manage Series'] ?? null) === ['series', 'series'], 'Episodes preserve their existing Manage Series action');
    $live = ['Edit Stream' => ['stream?id=53', 'edit_stream'], 'Manage Streams' => ['streams', 'streams']];
    navigationCheck(Topbar::config(['rID' => 53])['stream_view'] === $live, 'An omitted content type preserves the historical live toolbar');
    navigationCheck(Topbar::config(['rID' => 53, 'rStreamType' => null])['stream_view'] === $live, 'A null legacy content type preserves the live toolbar');
    foreach ([0, -1, 6, 99] as $unknown) {
        navigationCheck(Topbar::streamViewNavigation($unknown) === [] && Topbar::config(['rID' => 53, 'rStreamType' => $unknown])['stream_view'] === [], 'An explicit unknown type never falls back to the live editor');
    }

    NavbarRegistry::reset();
    foreach (['streams', 'movies', 'created_channels', 'radios', 'episodes'] as $page) {
        NavbarRegistry::add((new NavbarItem($page))->url($page)->label('', $page));
    }
    $rMobile = false;
    $rSettings = [];
    $language = 'en';
    foreach ($cases as $type => [$label, $editPage, $permission, $manageLabel, $listPage, $listPermission]) {
        // Query type=1 and sid=999 are deliberately forged. Both actual views
        // must use the one stored row, including its episode series_no=7.
        StreamRepository::$row = ['id' => 53, 'type' => $type, 'series_no' => 7];
        StreamRepository::$lookups = [];
        navigationSignIn([$permission, $listPermission, 'series']);
        ob_start();
        require MAIN_HOME . 'Public/Views/admin/menu.php';
        $sidebar = ob_get_clean();
        ob_start();
        require MAIN_HOME . 'Public/Views/admin/topbar.php';
        $toolbar = html_entity_decode(ob_get_clean(), ENT_QUOTES);
        $url = $editPage . '?id=53' . ($type === 5 ? '&sid=7' : '');
        navigationCheck(navigationActivePages($sidebar) === [$listPage], 'Rendered sidebar uses the stored type ' . $type . ', not the forged query type');
        navigationCheck(str_contains($toolbar, 'href="' . $url . '"') && str_contains($toolbar, '>' . $label . '</a>'), 'Rendered toolbar sends stored type ' . $type . ' to its own editor');
        navigationCheck(StreamRepository::$lookups === [53], 'Sidebar and toolbar share one trusted repository lookup');
        if ($type !== 1) navigationCheck(!str_contains($toolbar, 'href="stream?id=53"'), 'A non-live detail never renders the live editor');
    }
    navigationCheck(navigationActivePages((new \XcNewuiMenuBuilder(false, [], 'en', 'stream_view'))->renderInner()) === ['streams'], 'Existing four-argument sidebar callers retain live context');
    navigationCheck(navigationActivePages((new \XcNewuiMenuBuilder(false, [], 'en', 'stream_view', 99))->renderInner()) === [], 'An unknown explicit sidebar type cannot highlight live streams');
    foreach ([true, false] as $mobile) {
        navigationCheck(navigationActivePages((new \XcNewuiMenuBuilder($mobile, [], 'en', 'movie', 1))->renderInner()) === [], 'Typed context affects only the shared stream detail route');
        navigationCheck(navigationActivePages((new \XcNewuiMenuBuilder($mobile, [], 'en', 'stream_view', 2))->renderInner()) === ['movies'], 'Typed movie selection is consistent on desktop and mobile');
    }
    unset($GLOBALS['db'], $GLOBALS['rUserInfo'], $GLOBALS['rPermissions']);
    echo 'PASS: ' . $checks . " stream-detail editor routes, permission boundaries and trusted typed sidebar/toolbar checks\n";
}
