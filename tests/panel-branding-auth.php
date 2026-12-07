<?php
declare(strict_types=1);

// Isolate presentation from account storage while exercising the real TOTP URI.
namespace XcVm\Core\Config {
    final class SettingsManager {
        public static string $serverName = 'Horus';
        public static int $reads = 0;
        public static function get(string $key): mixed { ++self::$reads; return $key === 'server_name' ? self::$serverName : null; }
    }
}
namespace XcVm\Core\Auth {
    final class AuthRepository {
        public static function getPermissions(int $group): array { return []; }
    }
    final class TwoFactor {
        public static function of(int $account): ?array { return null; }
        public static function required(array $permissions): bool { return false; }
    }
}
namespace {
    require dirname(__DIR__) . '/panel/src/Core/Auth/Totp.php';
    use XcVm\Core\Auth\Totp;
    use XcVm\Core\Config\SettingsManager;

    final class BrandingTestLanguage {
        public static function get(string $key, array $values = []): string { return strtr($key, $values); }
    }
    function check(bool $condition, string $label): void {
        if (!$condition) throw new RuntimeException($label);
        echo 'PASS ' . $label . PHP_EOL;
    }
    function render(string $view, array $variables): string {
        $language = BrandingTestLanguage::class;
        extract($variables, EXTR_SKIP);
        ob_start();
        try { include dirname(__DIR__) . '/panel/src/Public/Views/layouts/' . $view; return (string) ob_get_contents(); }
        finally { ob_end_clean(); }
    }
    function qr(string $html, string $account, string $issuer, ?string $expectedSecret = null): array {
        check(preg_match('~data-uri="([^"]+)"~', $html, $match) === 1, 'The rendered setup includes an authenticator URI');
        $uri = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $secret = $expectedSecret;
        if ($secret === null) {
            check(preg_match('~data-secret="([A-Z2-7]+)"~', $html, $button) === 1, 'Profile setup preserves the secret sent for first-code verification');
            $secret = $button[1];
        }
        check($uri === Totp::uri($secret, $account, $issuer), 'Only the issuer label changes; account, secret and URI options remain exact');
        check($query === ['secret' => $secret, 'issuer' => $issuer, 'digits' => '6', 'period' => '30'], 'Authenticator security parameters stay unchanged');
        if ($issuer === 'AZIPTV') check(stripos($uri, 'Horus') === false && !str_contains($uri, 'حورس'), 'The tenant authenticator URI excludes the previous MAIN identity');
        return $query;
    }

    define('STATUS_2FA_INVALID', -2);
    define('STATUS_2FA_LOCKED', -3);
    define('STATUS_FAILURE', -1);
    $directory = sys_get_temp_dir() . '/panel-branding-auth-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    file_put_contents($directory . '/branding.json', json_encode(['schema' => 1, 'panel' => 'AZIPTV', 'name' => 'AZIPTV', 'mark' => 'aziptv'], JSON_THROW_ON_ERROR));
    $originalState = getenv('HORUS_UI_STATE');
    $originalBase = getenv('HORUS_UI_BASE_PATH');
    $account = 'fixture+2fa@example.test';
    $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    $loginVariables = ['rTwoFactor' => ['enrol' => $secret, 'username' => $account], 'rRecovery' => null, 'rTwoFactorStatus' => null, 'rReferrer' => '', 'rContinue' => 'index'];
    $profileVariables = ['rUserInfo' => ['id' => 17, 'member_group_id' => 4, 'username' => $account]];
    $_SESSION = [];
    $_SERVER['XC_CODE'] = 'player_access';
    $GLOBALS['_TITLE'] = 'Live TV';
    try {
        putenv('HORUS_UI_STATE=' . $directory);
        putenv('HORUS_UI_BASE_PATH=/AZIPTV');
        $login = qr(render('login_2fa.php', $loginVariables), $account, 'AZIPTV', $secret);
        $profile = qr(render('profile_2fa.php', $profileVariables), $account, 'AZIPTV');
        check(SettingsManager::$reads === 0, 'Tenant branding needs no MAIN settings lookup during authenticator setup');
        check(Totp::match($login['secret'], Totp::code($secret, 123456), 123456 * 30) === 123456, 'Existing authenticator secrets still verify after a display-name change');
        $player = render('player_v2/header.php', $profileVariables);
        check(str_contains($player, '<title>Live TV - AZIPTV</title>') && str_contains($player, 'alt="AZIPTV"') && !str_contains($player, 'Horus'), 'Hosted subscriber title and logo use the tenant identity');
        check(str_contains($player, 'href="/AZIPTV/control/assets/aziptv-mark.svg?v=') && str_contains($player, 'href="/player_access/live"'), 'Player branding leaves existing navigation and playback code paths unchanged');

        putenv('HORUS_UI_BASE_PATH=');
        qr(render('login_2fa.php', $loginVariables), $account, 'IPTV', $secret);
        qr(render('profile_2fa.php', $profileVariables), $account, 'IPTV');
        $player = render('player_v2/header.php', $profileVariables);
        check(str_contains($player, '<title>Live TV - IPTV</title>') && str_contains($player, 'href="/control/assets/panel-mark.svg?v='), 'A hosted customer at the root path uses the neutral identity');
        check(SettingsManager::$reads === 0, 'Root-path customer presentation also avoids MAIN identity lookups');

        putenv('HORUS_UI_STATE');
        qr(render('login_2fa.php', $loginVariables), $account, 'Horus', $secret);
        qr(render('profile_2fa.php', $profileVariables), $account, 'Horus');
        $player = render('player_v2/header.php', $profileVariables);
        check(str_contains($player, '<title>Live TV - Horus</title>') && str_contains($player, 'href="/player_access/assets/img/favicon/favicon.ico"'), 'Standalone MAIN keeps its configured name and original player assets');
        check(SettingsManager::$reads === 3, 'Standalone templates retain their original settings lookup');
    } finally {
        putenv($originalState === false ? 'HORUS_UI_STATE' : 'HORUS_UI_STATE=' . $originalState);
        putenv($originalBase === false ? 'HORUS_UI_BASE_PATH' : 'HORUS_UI_BASE_PATH=' . $originalBase);
        unlink($directory . '/branding.json');
        rmdir($directory);
    }
}
