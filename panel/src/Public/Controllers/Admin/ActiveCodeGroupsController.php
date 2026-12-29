<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin;

use XcVm\Core\Auth\Authorization;
use XcVm\Domain\Line\PackageService;
use XcVm\Domain\Line\ActiveCodeService;
use XcVm\Public\Controllers\ActiveCodeGroupsUi;

final class ActiveCodeGroupsController extends BaseAdminController {
    public function index(): void {
        $this->requirePermission();$this->requireAdvPermission('adv','users');
        $text=ActiveCodeGroupsUi::texts();$this->setTitle($text['heading']);
        $this->render('active_code_groups',[
            'rGroupCsrf'=>ActiveCodeGroupsUi::csrf(),'rGroupText'=>$text,'rGroupIsAdmin'=>true,
            'rGroupCanCreate'=>Authorization::check('adv','add_user'),
            'rGroupCanEdit'=>Authorization::check('adv','edit_user')||Authorization::check('adv','mass_edit_lines'),
            'rGroupCanGateway'=>Authorization::isFullAdmin(),
            'rGroupCanForceTrial'=>Authorization::check('adv','add_user'),
            'rGroupPackages'=>PackageService::getAll(null,'line')?:[],
            'rGroupOwners'=>ActiveCodeService::getResellersForAssignment(),
        ]);
    }
}
