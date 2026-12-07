<?php

if (!defined('MAIN_HOME')) { exit(); }
require_once dirname(rtrim(MAIN_HOME, '/\\'), 2) . '/runtime/ui-shared/Branding.php';
$rPanelBrand = \Horus\Ui\Branding::publicData();

/**
 * Bootstrap 5 admin header — Vertical Menu Template (v10.11.1).
 *
 * Rebuilt from the stock Bootstrap 5 vertical-menu shell and wired to the current
 * XC_VM backend. Rendered by XcVm\Core\Util\LayoutRenderer::renderHeader('admin')
 * only for pages opted in through xc_admin_use_newui(); every other admin page
 * keeps the legacy header.php shell.
 *
 * Theme is server-authoritative: data-bs-theme is emitted from the user's
 * stored theme via the Theme enum. The live per-user customizer
 * (template-customizer.js + DB persistence) is wired in a later phase.
 */

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;
use XcVm\Domain\User\UiPrefs;

if (count(get_included_files()) == 1) {
    exit();
}

$rUpdate = defined('XCVM_INDEPENDENT_LAB') ? (Authorization::isFullAdmin() ? \XcVm\Core\Updates\IndependentUpdates::badge() : []) : (json_decode((string) SettingsManager::getAll()['update_data'], true) ?: []);
/**
 * Shared navbar helpers (identical contract to legacy header.php). Guarded so a
 * single request only ever defines them once regardless of which header ran.
 */
if (!function_exists('_xc_nav_visible')) {
    function _xc_nav_visible(NavbarItem $item, bool $mobile, array $settings): bool {
        if (!empty($item->fullAdminOnly) && !Authorization::isFullAdmin()) return false;
        if ($item->desktopOnly && $mobile) return false;
        if ($item->settingDisabled !== '' && !empty($settings[$item->settingDisabled])) return false;
        if ($item->divider) return true;
        if (!empty($item->permissions)) {
            foreach ($item->permissions as $_p) {
                if (Authorization::check('adv', $_p)) return true;
            }
            return false;
        }
        if ($item->url === '#') {
            foreach (NavbarRegistry::getChildren($item->key) as $_child) {
                if (_xc_nav_visible($_child, $mobile, $settings)) return true;
            }
            return false;
        }
        return true;
    }
}

if (!function_exists('_xc_nav_label')) {
    function _xc_nav_label(NavbarItem $item, string $language): string {
        return $item->translationKey
            ? $language::get($item->translationKey)
            : htmlspecialchars($item->fallbackTitle, ENT_QUOTES);
    }
}
$xmCurrentLang = \XcVm\Core\Localization\Translator::current();
$xmIsRtl       = \XcVm\Core\Localization\Translator::isRtl($xmCurrentLang);
// Customizer prefs; see UiPrefs::pageState() and layouts/ui_prefs_head.php.
[$xmUiPrefs, $xmBsTheme] = UiPrefs::pageState($rUserInfo, $xmIsRtl);
?>
<!doctype html>
<html
    lang="<?= htmlspecialchars($xmCurrentLang, ENT_QUOTES); ?>"
    class="layout-navbar-fixed layout-menu-fixed layout-compact xc-console-native"
    dir="<?= $xmIsRtl ? 'rtl' : 'ltr'; ?>"
    data-skin="default"
    data-bs-theme="<?= $xmBsTheme ?>"
    data-assets-path="assets/"
    data-template="vertical-menu-template">

<head>
    <meta charset="utf-8">
    <?php require __DIR__ . '/../layouts/horus_head.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="robots" content="noindex,nofollow">
    <title><?= htmlspecialchars($rPanelBrand['name'], ENT_QUOTES, 'UTF-8') ?><?= isset($_TITLE) ? ' | ' . htmlspecialchars($_TITLE) : ''; ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= htmlspecialchars($rPanelBrand['logo'], ENT_QUOTES, 'UTF-8') ?>">

    <!-- Fonts -->
    <!-- Icons: Bootstrap 5 chrome uses Tabler (iconify) -->
    <link rel="stylesheet" href="assets/vendor/fonts/iconify-icons.css">

    <!-- Core theme (single file serves both light & dark via data-bs-theme) -->
    <link rel="stylesheet" href="assets/vendor/libs/node-waves/node-waves.css">
    <link rel="stylesheet" href="assets/vendor/libs/pickr/pickr-themes.css">
    <link rel="stylesheet" href="assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.css">
    <link rel="stylesheet" href="assets/vendor/css/bootstrap.css">
    <link rel="stylesheet" href="assets/vendor/css/custom.css">
    <link rel="stylesheet" href="assets/css/demo.css">

    <!-- Page vendor styles (bundle bridge) + XC_VM overrides -->
    <?php require_once __DIR__ . '/vendors.php'; ?>
    <?php xc_newui_vendor_css(xc_newui_vendors_wanted()); ?>
    <link rel="stylesheet" href="assets/xcvm/custom.css">
    <?php if ($xmIsRtl): ?>
        <link rel="stylesheet" href="assets/xcvm/rtl.css">
    <?php endif; ?>

    <?php require __DIR__ . '/../layouts/ui_prefs_head.php'; ?>
<link rel="stylesheet" href="assets/xcvm/console-native.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/console-native.css'); ?>">
<script defer src="assets/xcvm/console-native.js?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/console-native.js'); ?>"></script>
<?php if (in_array(\XcVm\Core\Util\AdminHelpers::getPageName(), ['lines', 'line', 'packages', 'package', 'bouquets', 'bouquet', 'users', 'user', 'groups', 'group', 'user_mass', 'active_codes', 'active_code', 'active_codes_batch', 'active_codes_mass', 'mags', 'mag', 'mag_mass', 'enigmas', 'enigma', 'enigma_mass'], true)): ?>
<link rel="stylesheet" href="assets/xcvm/horus-subscriptions.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-subscriptions.css'); ?>">
<script defer src="assets/xcvm/horus-subscriptions.js?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-subscriptions.js'); ?>"></script>
<?php endif; ?>
<?php if (in_array(\XcVm\Core\Util\AdminHelpers::getPageName(), ['users', 'user', 'groups', 'group', 'user_mass'], true)): ?>
<link rel="stylesheet" href="assets/xcvm/horus-resellers.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-resellers.css'); ?>">
<script defer src="assets/xcvm/horus-resellers.js?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-resellers.js'); ?>"></script>
<?php endif; ?>
<?php if (in_array(\XcVm\Core\Util\AdminHelpers::getPageName(), ['active_codes', 'active_code', 'active_codes_batch', 'active_codes_mass', 'mags', 'mag', 'mag_mass', 'enigmas', 'enigma', 'enigma_mass'], true)): ?>
<link rel="stylesheet" href="assets/xcvm/horus-devices.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-devices.css'); ?>">
<script defer src="assets/xcvm/horus-devices.js?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-devices.js'); ?>"></script>
<?php endif; ?>
<?php if (in_array(\XcVm\Core\Util\AdminHelpers::getPageName(), ['admin_actions', 'line_ips', 'stream_rank', 'ondemand', 'queue', 'mag_events', 'theft_detection', 'stream_errors', 'line_activity', 'live_connections', 'process_monitor', 'rtmp_monitor', 'user_logs', 'restream_logs', 'panel_logs', 'mysql_syslog', 'login_logs', 'credit_logs', 'client_logs'], true)): ?>
<link rel="stylesheet" href="assets/xcvm/horus-subscriptions.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-subscriptions.css'); ?>">
<script defer src="assets/xcvm/horus-subscriptions.js?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-subscriptions.js'); ?>"></script>
<link rel="stylesheet" href="assets/xcvm/horus-monitor.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-monitor.css'); ?>">
<script defer src="assets/xcvm/horus-monitor.js?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-monitor.js'); ?>"></script>
<?php endif; ?>
<?php if (\XcVm\Core\Util\AdminHelpers::getPageName() === 'backups'): ?>
<link rel="stylesheet" href="assets/xcvm/horus-backups.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-backups.css') ?>">
<script defer src="assets/xcvm/horus-backups.js?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-backups.js') ?>"></script>
<?php endif; ?>
</head>

<?php if (!empty($GLOBALS['_SETUP'])): /* setup wizard — branded bare shell: no sidebar / navbar / menu, and never touches $rUserInfo */ ?>

    <body>
        <!-- Setup top bar: brand only (no sidebar / navbar / user menu / header stats) -->
        <nav class="layout-navbar navbar navbar-expand-xl align-items-center bg-navbar-theme mb-4">
            <div class="container-xxl">
                <span class="app-brand-link d-flex align-items-center">
                    <span class="app-brand-logo demo">
                        <img src="<?= htmlspecialchars($rPanelBrand['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($rPanelBrand['name'], ENT_QUOTES, 'UTF-8') ?>" height="24">
                    </span>
                    <span class="app-brand-text fw-bold ms-3"><?= htmlspecialchars($rPanelBrand['name'], ENT_QUOTES, 'UTF-8') ?></span>
                </span>
            </div>
        </nav>
        <div class="container-xxl py-4" style="max-width:900px;margin:auto;">
        <?php elseif (isset($_GET['modal'])): /* iframe modal shell — no sidebar / navbar / topbar */ ?>

            <body class="xm-modal-body">
                <div class="container-fluid p-4">
                <?php else: ?>

                    <body>
                        <div class="layout-wrapper layout-content-navbar">
                            <div class="layout-container">

                                <?php require __DIR__ . '/menu.php'; ?>

                                <!-- Layout page -->
                                <div class="layout-page">

                                    <!-- Navbar -->
                                    <nav class="layout-navbar container-xxl navbar-detached navbar navbar-expand-xl align-items-center bg-navbar-theme" id="layout-navbar">
                                        <div class="layout-menu-toggle navbar-nav align-items-xl-center me-3 me-xl-0 d-xl-none">
                                            <a class="nav-item nav-link px-0 me-xl-6" href="javascript:void(0)" aria-label="<?= \XcVm\Core\Localization\Translator::isRtl() ? 'فتح أو إغلاق القائمة' : 'Toggle navigation'; ?>" aria-controls="layout-menu">
                                                <i class="icon-base ti tabler-menu-2 icon-md"></i>
                                            </a>
                                        </div>

                                        <div class="navbar-nav-right d-flex align-items-center justify-content-between w-100" id="navbar-collapse">

                                            <!-- Left: live header stats (polled by the inline poller in footer.php) -->
                                            <div class="navbar-nav align-items-center">
                                                <?php if (!$rMobile && !empty($rSettings['header_stats'])): ?>
                                                    <div class="d-none d-xl-flex align-items-center gap-3 px-3 py-1" id="header_stats">
                                                        <a href="live_connections" class="d-inline-flex align-items-center text-heading text-decoration-none" title="<?= htmlspecialchars($language::get('connections') ?: 'Connections'); ?>">
                                                            <i class="icon-base ti tabler-plug-connected icon-22px me-1 text-primary"></i>
                                                            <span class="fw-medium" id="header_connections">0</span>
                                                        </a>
                                                        <div class="vr opacity-25 my-1"></div>
                                                        <a href="live_connections" class="d-inline-flex align-items-center text-heading text-decoration-none" title="<?= htmlspecialchars($language::get('users') ?: 'Users'); ?>">
                                                            <i class="icon-base ti tabler-users icon-22px me-1 text-info"></i>
                                                            <span class="fw-medium" id="header_users">0</span>
                                                        </a>
                                                        <div class="vr opacity-25 my-1"></div>
                                                        <a href="streams" class="d-inline-flex align-items-center text-heading text-decoration-none" title="<?= htmlspecialchars($language::get('shell_streams_online_offline'), ENT_QUOTES); ?>">
                                                            <i class="icon-base ti tabler-player-play icon-22px me-1 text-body-secondary"></i>
                                                            <span class="fw-medium text-success" id="header_streams_up">0</span>
                                                            <span class="mx-1 text-body-secondary">/</span>
                                                            <span class="fw-medium text-danger" id="header_streams_down">0</span>
                                                        </a>
                                                        <div class="vr opacity-25 my-1"></div>
                                                        <span class="d-inline-flex align-items-center text-heading" title="<?= htmlspecialchars($language::get('shell_network_throughput'), ENT_QUOTES); ?>">
                                                            <i class="icon-base ti tabler-arrows-up-down icon-22px me-1 text-body-secondary"></i>
                                                            <span class="fw-medium" id="header_network_up">0</span>
                                                            <span class="mx-1 text-body-secondary">/</span>
                                                            <span class="fw-medium" id="header_network_down">0</span>
                                                            <small class="ms-1 text-body-secondary">Mbps</small>
                                                        </span>
                                                    </div>
                                                <?php endif; ?>
                                            </div>

                                            <ul class="navbar-nav flex-row align-items-center ms-auto">

                                                <!-- Global quick search -->
                                                <?php if (!empty($rSettings['enable_search'])): ?>
                                                    <li class="nav-item me-3 d-none d-lg-block" style="position:relative; width:300px;">
                                                        <i class="icon-base ti tabler-search position-absolute text-body-secondary" style="left:0.85rem; top:50%; transform:translateY(-50%); pointer-events:none; z-index:4;"></i>
                                                        <input type="text" id="xc-quick-search" class="form-control form-control-sm rounded-pill" style="padding-left:2.4rem;" autocomplete="off" placeholder="<?= htmlspecialchars($language::get('search_placeholder'), ENT_QUOTES); ?>">
                                                        <div id="xc-search-results" class="dropdown-menu w-100 mt-2 p-0 shadow border-0" style="max-height:70vh; overflow-y:auto; min-width:340px;"></div>
                                                    </li>
                                                <?php endif; ?>

                                                <!-- Server status indicator -->
                                                <?php if (($rServerError ?? false) && Authorization::check('adv', 'servers')): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link btn btn-icon btn-text-secondary rounded-pill text-danger" href="servers" title="<?= htmlspecialchars($language::get('shell_server_issue'), ENT_QUOTES); ?>">
                                                            <i class="icon-base ti tabler-wifi-off icon-22px"></i>
                                                        </a>
                                                    </li>
                                                <?php endif; ?>

                                                <!-- NOTE: the tickets dropdown (legacy header ran raw $db queries inline here)
                                 is intentionally deferred; it will return fed by a controller/provider,
                                 not inline DB access in the shell. -->

                                                <!-- Theme switcher (light / dark / system) -->
                                                <li class="nav-item dropdown">
                                                    <a class="nav-link dropdown-toggle hide-arrow btn btn-icon btn-text-secondary rounded-pill"
                                                        id="nav-theme" href="javascript:void(0);" data-bs-toggle="dropdown">
                                                        <i class="icon-base ti tabler-sun icon-22px theme-icon-active text-heading"></i>
                                                        <span class="d-none ms-2" id="nav-theme-text"><?= $language::get('shell_toggle_theme'); ?></span>
                                                    </a>
                                                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="nav-theme-text">
                                                        <li>
                                                            <button type="button" class="dropdown-item align-items-center" data-bs-theme-value="light">
                                                                <span><i class="icon-base ti tabler-sun icon-22px me-3" data-icon="sun"></i><?= $language::get('shell_theme_light'); ?></span>
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button type="button" class="dropdown-item align-items-center" data-bs-theme-value="dark">
                                                                <span><i class="icon-base ti tabler-moon-stars icon-22px me-3" data-icon="moon-stars"></i><?= $language::get('shell_theme_dark'); ?></span>
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button type="button" class="dropdown-item align-items-center" data-bs-theme-value="system">
                                                                <span><i class="icon-base ti tabler-device-desktop-analytics icon-22px me-3" data-icon="device-desktop-analytics"></i><?= $language::get('shell_theme_system'); ?></span>
                                                            </button>
                                                        </li>
                                                    </ul>
                                                </li>

                                                <!-- Update badge -->
                                                <?php if ((!$rMobile || defined('XCVM_INDEPENDENT_LAB')) && isset($rUpdate['version']) && (defined('XCVM_INDEPENDENT_LAB') || version_compare($rUpdate['version'], XC_VM_VERSION) >= 0)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link btn btn-icon btn-text-secondary rounded-pill text-warning" href="<?= htmlspecialchars($rUpdate['panel_url'] ?? 'settings',ENT_QUOTES,'UTF-8') ?>"
                                                            title="<?= htmlspecialchars($language::get('shell_update_available', ['{version}' => $rUpdate['version']]), ENT_QUOTES); ?>">
                                                            <i class="icon-base ti tabler-arrow-big-up-lines icon-22px"></i><?php if(defined('XCVM_INDEPENDENT_LAB')): ?><span class="badge rounded-pill bg-danger badge-notifications"><?= (int)($rUpdate['count']??1) ?></span><?php endif; ?>
                                                        </a>
                                                    </li>
                                                <?php endif; ?>

                                                <!-- User dropdown — registry-driven (CoreNavbarProvider 'profile' + module links) -->
                                                <li class="nav-item navbar-dropdown dropdown-user dropdown">
                                                    <a class="nav-link dropdown-toggle hide-arrow p-0" href="javascript:void(0);" data-bs-toggle="dropdown">
                                                        <div class="avatar avatar-online">
                                                            <span class="avatar-initial rounded-circle bg-label-primary">
                                                                <?= htmlspecialchars(strtoupper(substr((string) $rUserInfo['username'], 0, 1))); ?>
                                                            </span>
                                                        </div>
                                                    </a>
                                                    <ul class="dropdown-menu dropdown-menu-end">
                                                        <li>
                                                            <div class="dropdown-item mt-0 d-flex align-items-center">
                                                                <div class="flex-shrink-0 me-2">
                                                                    <div class="avatar avatar-online">
                                                                        <span class="avatar-initial rounded-circle bg-label-primary">
                                                                            <?= htmlspecialchars(strtoupper(substr((string) $rUserInfo['username'], 0, 1))); ?>
                                                                        </span>
                                                                    </div>
                                                                </div>
                                                                <div class="flex-grow-1">
                                                                    <h6 class="mb-0"><?= htmlspecialchars($rUserInfo['username']); ?></h6>
                                                                    <small class="text-body-secondary"><?= $language::get('shell_role_admin'); ?></small>
                                                                </div>
                                                            </div>
                                                        </li>
                                                        <li>
                                                            <div class="dropdown-divider my-1 mx-n2"></div>
                                                        </li>
                                                        <?php
                                                        $_profileItems = [];
                                                        if (defined('HORUS_FULL_UI')): ?>
                                                            <li><a class="dropdown-item" href="<?= htmlspecialchars(HORUS_UI_PANEL_BASE . '/control', ENT_QUOTES); ?>"><i class="icon-base ti tabler-server-cog me-2"></i><span>إعداد وإدارة المين</span></a></li>
                                                        <?php endif;
                                                        foreach (NavbarRegistry::getChildren('profile') as $_pi) {
                                                            if (_xc_nav_visible($_pi, $rMobile, $rSettings)) $_profileItems[] = $_pi;
                                                        }
                                                        foreach (NavbarRegistry::collapseDividers($_profileItems) as $_pi):
                                                            if ($_pi->divider): ?>
                                                                <li>
                                                                    <div class="dropdown-divider my-1 mx-n2"></div>
                                                                </li>
                                                            <?php else: ?>
                                                                <li>
                                                                    <a class="dropdown-item" href="<?= htmlspecialchars($_pi->url, ENT_QUOTES); ?>">
                                                                        <i class="icon-base ti tabler-chevron-right me-3 icon-md"></i>
                                                                        <span class="align-middle"><?= _xc_nav_label($_pi, $language); ?></span>
                                                                    </a>
                                                                </li>
                                                        <?php endif;
                                                        endforeach; ?>
                                                    </ul>
                                                </li>
                                                <!--/ User dropdown -->
                                            </ul>
                                        </div>
                                    </nav>
                                    <!-- / Navbar -->

                                    <!-- Content wrapper (closed in footer.php) -->
                                    <div class="content-wrapper">
                                        <div class="container-xxl flex-grow-1 container-p-y">
                                            <?php require __DIR__ . '/topbar.php'; ?>
<?php endif; /* modal vs full-layout body */ ?>
