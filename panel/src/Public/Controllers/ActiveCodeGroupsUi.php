<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers;

use XcVm\Core\Bootstrap\Stage\SessionStage;
use XcVm\Core\Localization\Translator;

/** Presentation helpers shared by the authenticated native-code pages. */
final class ActiveCodeGroupsUi {
    public static function csrf(): string {
        if(session_status()!==PHP_SESSION_ACTIVE&&!headers_sent())SessionStage::startSession();
        if(!is_string($_SESSION['active_code_groups_csrf']??null)||strlen($_SESSION['active_code_groups_csrf'])!==64)$_SESSION['active_code_groups_csrf']=bin2hex(random_bytes(32));
        $token=$_SESSION['active_code_groups_csrf'];
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        return $token;
    }
    public static function texts(): array {
        $catalog=require dirname(__DIR__).'/Views/shared/active_code_groups_i18n.php';
        return $catalog[Translator::current()]??$catalog['en'];
    }
    public static function allowedRequest(): bool {
        return ($_SERVER['REQUEST_METHOD']??'')==='POST'
            &&strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))==='xmlhttprequest'
            &&is_string($_POST['csrf']??null)&&is_string($_SESSION['active_code_groups_csrf']??null)
            &&$_SESSION['active_code_groups_csrf']!==''&&hash_equals($_SESSION['active_code_groups_csrf'],$_POST['csrf']);
    }
}
