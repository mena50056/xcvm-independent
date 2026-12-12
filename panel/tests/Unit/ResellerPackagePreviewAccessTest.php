<?php

use PHPUnit\Framework\TestCase;
use XcVm\Tests\Support\InstallSchema;

/** Real native package previews must enforce the same group/owner/type boundary as saves. */
final class ResellerPackagePreviewAccessTest extends TestCase {
    private TestDb $db;
    private string $child;
    private const CHILD = <<<'PHP'
<?php
final class XC_VM {
    public static function db_connect(bool $migrate = false) {
        return TestDb::connect($GLOBALS['input']['schema']);
    }
}
require %BOOTSTRAP%;
$input = json_decode($argv[1], true);
$db = new \XcVm\Core\Database\DatabaseHandler();
\XcVm\Infrastructure\Database\DatabaseFactory::set($db);
\XcVm\Core\Config\SettingsManager::set(['redis_handler' => 0]);
\XcVm\Core\Http\RequestManager::set($input['request']);
$user = \XcVm\Domain\User\UserRepository::getRegisteredUserById(5);
$user['reports'] = [5, 6];
\XcVm\Tests\Support\ResellerAjax::call($input['action'], $user, $input['permissions']);
PHP;

    protected function setUp(): void {
        $this->db = new TestDb();
        foreach (['users', 'users_groups', 'users_packages', 'lines', 'bouquets'] as $table) {
            $this->db->exec(InstallSchema::table($table));
        }
        $this->db->exec("INSERT INTO users_groups (group_id,group_name,is_reseller) VALUES (2,'Resellers',1),(3,'Other group',1)");
        $this->db->exec("INSERT INTO users (id,username,member_group_id,owner_id,override_packages) VALUES (5,'reseller',2,0,'{}'),(6,'sub',2,5,'{}'),(7,'foreign',3,0,'{}')");
        $this->db->exec("INSERT INTO users_packages (id,package_name,`groups`,bouquets,is_official,is_trial,is_line,is_mag,official_credits,trial_credits,official_duration,official_duration_in,trial_duration,trial_duration_in) VALUES (1,'Allowed','[2]','[]',1,1,1,0,5.25,1.5,1,'months',1,'days'),(2,'Private','[3]','[]',1,1,1,0,99,90,1,'months',1,'days'),(3,'Trial only','[2]','[]',0,1,1,0,0,0,1,'months',1,'days'),(4,'MAG only','[2]','[]',1,0,0,1,10,0,1,'months',1,'days')");
        $this->db->exec("INSERT INTO `lines` (id,member_id,username,password,package_id,exp_date) VALUES (50,5,'own','secret',1,2000000000),(51,7,'foreign','secret',2,2000000000)");
        $this->child = sys_get_temp_dir() . '/reseller-package-preview-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->child, str_replace('%BOOTSTRAP%', var_export(dirname(__DIR__) . '/bootstrap.php', true), self::CHILD));
    }

    protected function tearDown(): void { @unlink($this->child); }

    private function ask(array $request, bool $trial = false, array $permissions = []): array {
        $input = ['schema' => $this->db->schema(), 'action' => $trial ? 'get_package_trial' : 'get_package',
            'request' => $request, 'permissions' => $permissions + ['is_admin' => 0, 'is_reseller' => 1, 'create_line' => 1, 'create_mag' => 0, 'create_enigma' => 0, 'all_reports' => [6]]];
        $process = proc_open([...xcvm_test_child_php(), '-d', 'display_errors=stderr', $this->child, json_encode($input)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, TestDb::env());
        $this->assertIsResource($process);
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $out . $err);
        $this->assertSame('', $err, $out);
        $result = json_decode($out, true);
        $this->assertIsArray($result, $out);
        return $result;
    }

    public function testAllowedOfficialAndTrialPreviewsKeepTheirFractionalPrice(): void {
        $official = $this->ask(['package_id' => 1, 'user_id' => 50, 'orig_id' => 1, 'member_id' => 6]);
        $this->assertTrue($official['result']);
        $this->assertSame(5.25, $official['data']['cost_credits']);
        $trial = $this->ask(['package_id' => 1], true);
        $this->assertTrue($trial['result']);
        $this->assertSame(1.5, $trial['data']['cost_credits']);
    }

    public function testPrivateWrongTypeAndOfficialModeMismatchRevealNoPackageDetails(): void {
        foreach ([['package_id' => 2], ['package_id' => 3], ['package_id' => 4], ['package_id' => ['1']]] as $request) {
            $answer = $this->ask($request);
            $this->assertFalse($answer['result']);
            $this->assertArrayNotHasKey('data', $answer);
        }
    }

    public function testForeignLineOwnerOrOriginalPackageCannotBeUsedToPreviewData(): void {
        foreach ([['user_id' => 51], ['member_id' => 7], ['user_id' => 50, 'orig_id' => 2], ['orig_id' => 1]] as $request) {
            foreach ([false, true] as $trial) {
                $answer = $this->ask($request + ['package_id' => 1], $trial);
                $this->assertFalse($answer['result']);
                $this->assertArrayNotHasKey('data', $answer);
            }
        }
    }

    public function testNoCreationCapabilityMeansNoOfficialOrTrialPreview(): void {
        foreach ([false, true] as $trial) {
            $answer = $this->ask(['package_id' => 1], $trial, ['create_line' => 0]);
            $this->assertFalse($answer['result']);
            $this->assertArrayNotHasKey('data', $answer);
        }
    }
}
