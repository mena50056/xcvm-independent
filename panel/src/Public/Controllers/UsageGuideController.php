<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers;

use XcVm\Core\Documentation\UsageGuide;

/** Each entry point runs after its normal scope bootstrap. Scope is never request input. */
final class UsageGuideController {
    public function admin(): void { $this->respond('admin'); }
    public function reseller(): void { $this->respond('reseller'); }
    public function player(): void { $this->respond('player'); }
    public function playerV2(): void { $this->respond('player_v2'); }

    private function respond(string $scope): void {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        $user = $GLOBALS['rUserInfo'] ?? [];
        $permissions = $GLOBALS['rPermissions'] ?? [];
        $authenticated = !empty($user['id']) && match ($scope) {
            'admin' => isset($_SESSION['hash']) && !empty($permissions['is_admin']),
            'reseller' => isset($_SESSION['reseller']) && !empty($permissions['is_reseller']),
            default => isset($_SESSION['phash']) && !empty($user['enabled']) && !empty($user['admin_enabled']) && (empty($user['exp_date']) || (int)$user['exp_date'] > time()),
        };
        if (!$authenticated) {
            http_response_code(401);
            echo '{"error":"AUTH_REQUIRED"}';
            return;
        }
        $pages = UsageGuide::pages($scope);
        // A direct request cannot retrieve another scope or a permission-hidden article.
        if (isset($_GET['topic']) && (!is_string($_GET['topic']) || !in_array($_GET['topic'], array_column($pages, 'id'), true))) {
            http_response_code(404);
            echo '{"error":"GUIDE_NOT_FOUND"}';
            return;
        }
        echo json_encode(['pages' => $pages], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    }
}
