<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin;
use XcVm\Core\Auth\Authorization;
use XcVm\Domain\Management\Jobs;
use XcVm\Public\Controllers\ActivationServersUi;
final class ActivationServersController extends BaseAdminController {
    public function index(): void {
        if(!Authorization::isFullAdmin()||!Authorization::check('adv','servers')){http_response_code(403);return;}
        $text=ActivationServersUi::texts();$this->setTitle($text['title']);
        $this->render('activation_servers',['activationText'=>$text,'activationCsrf'=>ActivationServersUi::csrf(),'activationData'=>Jobs::activation(['operation'=>'list'])]);
    }
}
