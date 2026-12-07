<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin;

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Localization\Translator;

final class CatalogMirrorController extends BaseAdminController
{
    public function index(): void
    {
        $this->requirePermission();
        if (!Authorization::isFullAdmin()) { http_response_code(403); exit('Forbidden'); }
        $_SESSION['catalog_mirror_csrf'] ??= bin2hex(random_bytes(32));
        $this->setTitle(Translator::get('catalog_mirror'));
        $this->render('catalog_mirror', ['rMirrorCsrf' => $_SESSION['catalog_mirror_csrf']]);
    }
}
