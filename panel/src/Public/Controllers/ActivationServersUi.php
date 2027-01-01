<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers;
use XcVm\Core\Localization\Translator;
final class ActivationServersUi {
    public static function texts(): array {$all=require dirname(__DIR__).'/Views/shared/activation_servers_i18n.php';return $all[Translator::current()]??$all['en'];}
    public static function csrf(): string {if(!is_string($_SESSION['activation_servers_csrf']??null))$_SESSION['activation_servers_csrf']=bin2hex(random_bytes(32));return $_SESSION['activation_servers_csrf'];}
    public static function mutationAllowed(): bool {return ($_SERVER['REQUEST_METHOD']??'')==='POST'&&strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))==='xmlhttprequest'&&is_string($_POST['csrf']??null)&&is_string($_SESSION['activation_servers_csrf']??null)&&hash_equals($_SESSION['activation_servers_csrf'],$_POST['csrf']);}
}
