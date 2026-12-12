<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use XcVm\Domain\Line\ActiveCodeService;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/** Vouchers use broadcast origins and preserve reserved characters in credentials. */
final class ResellerActiveCodeHostedLinksTest extends TestCase {
    public static function origins(): array {
        return [
            'hosted main' => [true, false, null, 'http://main.example.test:8080'],
            'hosted proxy' => [true, true, null, 'http://relay.example.test:8081'],
            'legacy host' => [false, false, null, 'https://gui.example.test:9443'],
            'explicit voucher DNS' => [true, false, 'https://custom.example.test:8443/prefix/', 'https://custom.example.test:8443/prefix'],
        ];
    }

    #[DataProvider('origins')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testActualCodeDetailsUseTheBroadcastOriginAndEncodedCredentials(bool $hosted, bool $proxy, ?string $dns, string $expected): void {
        define('HORUS_FULL_UI', $hosted);
        defined('SERVER_ID') || define('SERVER_ID', 1);
        $cache = sys_get_temp_dir() . '/xcvm-voucher-domains-' . getmypid() . '/';
        mkdir($cache, 0700);
        define('CACHE_TMP_PATH', $cache);
        define('TMP_PATH', $cache);
        define('CONFIG_PATH', $cache);
        register_shutdown_function(static function () use ($cache): void {
            foreach (glob($cache . '*') ?: [] as $file) { if (is_file($file)) { @unlink($file); } }
            @rmdir($cache);
        });
        $db = new TestDb();
        foreach (['users', 'users_packages', 'lines', 'activation_codes', 'servers'] as $table) {
            $db->exec(InstallSchema::table($table));
        }
        $db->exec("INSERT INTO users (id,username,member_group_id,owner_id) VALUES (5,'reseller',2,0)");
        $db->exec("INSERT INTO users_packages (id,package_name) VALUES (1,'Month')");
        $db->query("INSERT INTO `lines` (id,member_id,username,password,enabled,admin_enabled,exp_date) VALUES (50,5,?,?,1,1,?)", 'viewer&+#', 'secret &+#', time() + 86400);
        $db->query("INSERT INTO activation_codes (id,activation_code,subscriber_id,package_id,created_by,status,created_at,dns_base) VALUES (1,'CODE-EXAMPLE',50,1,5,2,?,?)", time(), $dns);
        DatabaseFactory::set($db);
        $db->query("INSERT INTO servers (id,server_name,server_ip,domain_name,enable_proxy,server_type,is_main,enable_https,http_broadcast_port,https_broadcast_port,rtmp_port,enabled,status,last_check_ago,parent_id) VALUES (1,'MAIN','198.51.100.10','main.example.test',?,0,1,0,8080,8443,1935,1,1,?,'[]')", (int)$proxy, time());
        $db->query("INSERT INTO servers (id,server_name,server_ip,domain_name,enable_proxy,server_type,is_main,enable_https,http_broadcast_port,https_broadcast_port,rtmp_port,enabled,status,last_check_ago,parent_id) VALUES (2,'Proxy','198.51.100.11','relay.example.test',0,1,0,0,8081,8444,1935,1,1,?,'[1]')", time());
        $GLOBALS['db'] = $db;
        $GLOBALS['rSettings'] = ['keep_protocol' => 0, 'use_mdomain_in_lists' => 0];
        $GLOBALS['rServers'] = [
            1 => ['server_protocol' => 'http', 'enable_proxy' => (int)$proxy, 'domain_name' => 'main.example.test',
                'server_ip' => '198.51.100.10', 'http_broadcast_port' => 8080, 'https_broadcast_port' => 8443,
                'server_type' => 0, 'is_main' => 1],
            2 => ['server_protocol' => 'http', 'enable_proxy' => 0, 'domain_name' => 'relay.example.test',
                'server_ip' => '198.51.100.11', 'http_broadcast_port' => 8081, 'https_broadcast_port' => 8444,
                'server_type' => 1, 'is_main' => 0, 'server_online' => 1, 'parent_id' => [1]],
        ];
        if ($hosted) {
            // AdminGlobalsStage exposes streaming servers only, without proxy
            // rows or derived server_protocol. The service must use the actual
            // repository's complete normalized rows instead of this GUI list.
            unset($GLOBALS['rServers'][2], $GLOBALS['rServers'][1]['server_protocol']);
        }
        $_SERVER['HTTP_HOST'] = 'gui.example.test:9443';
        $_SERVER['HTTPS'] = 'on';
        $details = ActiveCodeService::getCodeDetails(1, ['id' => 5, 'reports' => [5]], false);
        $this->assertNotNull($details);
        $this->assertSame($expected, $details['credentials']['server_url']);
        foreach ($details['playlists'] as $url) {
            $this->assertStringStartsWith($expected . '/get.php?', $url);
            $this->assertNull(parse_url($url, PHP_URL_FRAGMENT));
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $this->assertSame('viewer&+#', $query['username']);
            $this->assertSame('secret &+#', $query['password']);
            $this->assertSame('m3u_plus', $query['type']);
            $this->assertContains($query['output'], ['hls', 'ts']);
        }
        $this->assertNull(ActiveCodeService::getCodeDetails(1, ['id' => 7, 'reports' => [7]], false));
        DatabaseFactory::reset();
    }
}
