<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin\Ajax;

use XcVm\Core\Auth\Authorization;
use XcVm\Domain\Line\NativeTrendGateway;

/** Administrative gateway configuration only. The application key is write-only. */
final class ActiveCodeGatewayAjaxController extends BaseAjaxController {
    public function index(): never {
        global $db, $rUserInfo;
        $this->requireXhr();
        header('Cache-Control: no-store');
        if (!Authorization::isFullAdmin()) {http_response_code(403); $this->fail(['error'=>'ADMIN_REQUIRED']);}
        if (!(($db->dbh ?? null) instanceof \PDO)) {http_response_code(503); $this->fail(['error'=>'GATEWAY_UNAVAILABLE']);}
        $gateway = new NativeTrendGateway($db->dbh);
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') $this->ok(['gateway'=>$gateway->status()]);
        if ($method !== 'POST') {http_response_code(405); $this->fail(['error'=>'POST_REQUIRED']);}
        if (!is_string($_POST['csrf'] ?? null) || !is_string($_SESSION['active_code_groups_csrf'] ?? null)
            || !hash_equals($_SESSION['active_code_groups_csrf'], $_POST['csrf'])) {
            http_response_code(403); $this->fail(['error'=>'INVALID_CSRF']);
        }
        try {
            $status = $gateway->save($_POST, (int)($rUserInfo['id'] ?? 0));
            unset($_POST['wire_key']);
            $this->ok(['gateway'=>$status]);
        } catch (\InvalidArgumentException $error) {
            unset($_POST['wire_key']);
            http_response_code(400); $this->fail(['error'=>$error->getMessage()]);
        } catch (\Throwable) {
            unset($_POST['wire_key']);
            http_response_code(503); $this->fail(['error'=>'GATEWAY_SAVE_FAILED']);
        }
    }
}
