<?php

use PHPUnit\Framework\TestCase;
use XcVm\Infrastructure\Database\DatabaseFactory;
use XcVm\Tests\Support\InstallSchema;

/** The actual shared template controller follows the reseller scope and ownership. */
final class ResellerCategoryTemplateAjaxTest extends TestCase {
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
\XcVm\Core\Http\RequestManager::set($input['request']);
$_SERVER['XC_SCOPE'] = 'reseller';
$user = \XcVm\Domain\User\UserRepository::getRegisteredUserById(5);
\XcVm\Tests\Support\ResellerAjax::call($input['action'], $user, $input['permissions']);
PHP;

    protected function setUp(): void {
        $this->db = new TestDb();
        foreach (['users', 'users_groups', 'lines', 'streams_categories'] as $table) {
            $this->db->exec(InstallSchema::table($table));
        }
        $this->db->exec(InstallSchema::migration('021_add_category_templates'));
        $this->db->exec(InstallSchema::migration('024_add_custom_data_to_lines'));
        $this->db->exec("INSERT INTO users_groups (group_id,group_name,is_admin,is_reseller) VALUES (1,'Administrators',1,0),(2,'Resellers',0,1)");
        $this->db->exec("INSERT INTO users (id,username,member_group_id,owner_id) VALUES (1,'admin',1,0),(5,'reseller',2,0),(7,'other',2,0)");
        $this->db->exec("INSERT INTO streams_categories (id,category_type,category_name,cat_order) VALUES (11,'live','First',1),(12,'movie','Second',1)");
        $this->db->exec("INSERT INTO category_templates (id,owner_id,name,is_system,is_shared,created_at,updated_at) VALUES (1,5,'Own',0,0,NOW(),NOW()),(2,7,'Foreign private',0,0,NOW(),NOW()),(3,1,'System',1,0,NOW(),NOW())");
        $this->db->exec("INSERT INTO category_template_items (template_id,category_id,category_type,sort_order) VALUES (1,11,'live',1),(2,11,'live',1),(3,12,'movie',1)");
        $this->child = sys_get_temp_dir() . '/reseller-template-request-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->child, str_replace('%BOOTSTRAP%', var_export(dirname(__DIR__) . '/bootstrap.php', true), self::CHILD));
    }

    protected function tearDown(): void {
        @unlink($this->child);
        DatabaseFactory::reset();
    }

    private function ask(string $action, array $request = [], array $permissions = []): array {
        $input = ['schema' => $this->db->schema(), 'action' => 'category_template_' . $action,
            'request' => $request, 'permissions' => $permissions + ['is_admin' => 0, 'is_reseller' => 1, 'all_reports' => [], 'advanced' => []]];
        $process = proc_open([...xcvm_test_child_php(), '-d', 'display_errors=stderr', $this->child, json_encode($input)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, TestDb::env());
        $this->assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $out . $err);
        $this->assertSame('', $err, $out);
        $answer = json_decode($out, true);
        $this->assertIsArray($answer, $out);
        return $answer;
    }

    private function row(int $id): ?array {
        $this->db->query('SELECT * FROM category_templates WHERE id=?', $id);
        return $this->db->get_row() ?: null;
    }

    public function testResellerCanCreateGetSaveCloneAndDeleteWithoutAnAdminCapability(): void {
        $created = $this->ask('create', ['name' => 'New layout', 'is_system' => 1]);
        $this->assertTrue($created['result']);
        $id = (int)$created['id'];
        $this->assertSame(5, (int)$this->row($id)['owner_id']);
        $this->assertSame(0, (int)$this->row($id)['is_system'], 'A reseller cannot promote a template to a system layout');
        $read = $this->ask('get', ['id' => $id]);
        $this->assertTrue($read['result']);
        $this->assertCount(2, $read['items']);
        $saved = $this->ask('save', ['id' => $id, 'name' => 'Renamed layout', 'is_shared' => 1, 'is_system' => 1,
            'categories' => json_encode([['category_id' => 12, 'category_type' => 'movie', 'sort_order' => 1, 'is_visible' => 1, 'custom_name' => 'اسم مخصص']])]);
        $this->assertTrue($saved['result']);
        $this->assertSame('Renamed layout', $this->row($id)['name']);
        $this->assertSame(0, (int)$this->row($id)['is_system']);
        $items = $this->ask('get', ['id' => $id])['items'];
        $this->assertCount(1, $items);
        $this->assertSame('اسم مخصص', $items[0]['custom_name']);
        $clone = $this->ask('clone', ['id' => $id]);
        $this->assertTrue($clone['result']);
        $this->assertNotSame($id, (int)$clone['id']);
        $this->assertSame(5, (int)$this->row((int)$clone['id'])['owner_id']);
        $this->assertTrue($this->ask('delete', ['id' => $id])['result']);
        $this->assertNull($this->row($id));
    }

    public function testPrivateForeignTemplatesCannotBeReadChangedClonedOrDeleted(): void {
        foreach (['get', 'save', 'clone', 'delete', 'apply_all'] as $action) {
            $this->assertFalse($this->ask($action, ['id' => 2, 'name' => 'Must not save', 'categories' => '[]'])['result'], $action);
            $this->assertSame('Foreign private', $this->row(2)['name']);
        }
    }

    public function testSystemTemplateCanBeClonedButNeverChangedOrDeletedByAReseller(): void {
        $this->assertTrue($this->ask('get', ['id' => 3])['result']);
        foreach (['save', 'delete'] as $action) {
            $this->assertFalse($this->ask($action, ['id' => 3, 'name' => 'Must not save'])['result']);
            $this->assertSame('System', $this->row(3)['name']);
        }
        $clone = $this->ask('clone', ['id' => 3]);
        $this->assertTrue($clone['result']);
        $this->assertSame(5, (int)$this->row((int)$clone['id'])['owner_id']);
        $this->assertSame(0, (int)$this->row((int)$clone['id'])['is_system']);
    }

    public function testMissingResellerRoleCannotUseTheSharedController(): void {
        $this->assertFalse($this->ask('create', ['name' => 'Rejected'], ['is_reseller' => 0])['result']);
        $this->assertFalse($this->ask('get', ['id' => 1], ['is_reseller' => 0])['result']);
    }
}
