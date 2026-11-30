<?php
/** Compatibility for legacy includes; the canonical controller enforces player permission. */
use XcVm\Core\Auth\SessionManager;
use XcVm\Infrastructure\Bootstrap\AdminScopeBootstrap;
use XcVm\Public\Controllers\Admin\PlayerEmbedController;

if (!defined('MAIN_HOME')) {http_response_code(404);exit;}
SessionManager::start('admin');
SessionManager::requireAuth();
AdminScopeBootstrap::hydrateAdminContext();
(new PlayerEmbedController())->index();
