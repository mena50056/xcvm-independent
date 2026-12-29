<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Reseller;

use XcVm\Domain\Line\PackageService;
use XcVm\Public\Controllers\ActiveCodeGroupsUi;

final class ResellerActiveCodeGroupsController extends BaseResellerController {
    public function index(): void {
        $this->requirePermission();$actor=$GLOBALS['rUserInfo']??[];
        $text=ActiveCodeGroupsUi::texts();$this->setTitle($text['heading']);
        $this->render('active_code_groups',[
            'rGroupCsrf'=>ActiveCodeGroupsUi::csrf(),'rGroupText'=>$text,'rGroupIsAdmin'=>false,
            'rGroupCanCreate'=>true,'rGroupCanEdit'=>true,'rGroupCanGateway'=>false,'rGroupCanForceTrial'=>false,
            'rGroupPackages'=>PackageService::getAll((int)($actor['member_group_id']??0),'line')?:[],
            'rGroupOwners'=>[],
        ]);
    }
}
