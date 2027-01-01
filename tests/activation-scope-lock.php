<?php
declare(strict_types=1);
namespace XcVm\Core\Database { final class DatabaseHandler {public function __construct(public \PDO $dbh){}} }
namespace {
require dirname(__DIR__).'/panel/src/Infrastructure/Database/DatabaseAware.php';
require dirname(__DIR__).'/panel/src/Domain/Line/ActiveCodeService.php';
use XcVm\Domain\Line\ActiveCodeService;

/** Real SQL rows; SQLite translations are fixture-only, production locking SQL is untouched. */
final class ScopeLockPDO extends PDO {
    public ?Closure $beforeLock=null;
    public int $applicationWrites=0;
    public function __construct(){parent::__construct('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        if(str_contains($query,'SELECT a.*,g.lookup_type')&&$this->beforeLock!==null){$hook=$this->beforeLock;$this->beforeLock=null;$hook($this);}
        if(preg_match('/^(?:UPDATE|INSERT|DELETE)\b/i',$query))$this->applicationWrites++;
        $query=str_replace(' FOR UPDATE','',$query);
        $query=str_replace("IF(mac IS NULL OR mac='',?,mac)","CASE WHEN mac IS NULL OR mac='' THEN ? ELSE mac END",$query);
        $query=str_replace("IF(device_id IS NULL OR device_id='',?,device_id)","CASE WHEN device_id IS NULL OR device_id='' THEN ? ELSE device_id END",$query);
        return parent::prepare($query,$options);
    }
}
$pdo=new ScopeLockPDO();$pdo->exec('CREATE TABLE activation_code_groups(id INTEGER PRIMARY KEY,owner_id INTEGER,lookup_type TEXT); CREATE TABLE activation_codes(id INTEGER PRIMARY KEY,activation_code TEXT,group_id INTEGER,created_by INTEGER,subscriber_id INTEGER,status INTEGER,activated_at INTEGER,mac TEXT,device_id TEXT,term_duration INTEGER,term_unit TEXT); CREATE TABLE lines(id INTEGER PRIMARY KEY,member_id INTEGER,is_activecode INTEGER,admin_enabled INTEGER,is_mag INTEGER,is_e2 INTEGER,enabled INTEGER,exp_date INTEGER,username TEXT,password TEXT,max_connections INTEGER)');
$pdo->exec("INSERT INTO activation_code_groups VALUES(1,7,'code'),(2,7,'code'); INSERT INTO activation_codes VALUES(1,'0012345678',1,7,1,1,NULL,NULL,NULL,1,'hours'); INSERT INTO lines VALUES(1,7,1,1,0,0,0,NULL,'synthetic-user','synthetic-password',2)");
ActiveCodeService::setDb(new \XcVm\Core\Database\DatabaseHandler($pdo));$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;};
$snapshot=static fn():string=>hash('sha256',serialize([$pdo->query('SELECT * FROM activation_codes')->fetchAll(PDO::FETCH_ASSOC),$pdo->query('SELECT * FROM lines')->fetchAll(PDO::FETCH_ASSOC)]));
$claims=['mac'=>'02:71:72:73:74:75','device_id'=>'SCOPE-RACE-SYNTHETIC'];$baseline=$snapshot();
$preflight=$pdo->query("SELECT id FROM activation_codes WHERE activation_code='0012345678' AND group_id=1")->fetchColumn();$check((int)$preflight===1,'Preflight sees the permitted group and original code');
$pdo->beforeLock=static function(PDO $db):void{$db->exec('UPDATE activation_codes SET group_id=2 WHERE id=1');};
$denied=ActiveCodeService::activateGroupedCode(1,$claims,1800000000,true,false,false,[1],'0012345678');
$check(($denied['status']??'')==='INVALID_CODE'&&$pdo->applicationWrites===0&&hash_equals($baseline,$snapshot()),'A group reassignment after preflight is rejected from the locked row before any activation write');
$pdo->beforeLock=static function(PDO $db):void{$db->exec("UPDATE activation_codes SET activation_code='CHANGED-CODE' WHERE id=1");};
$denied=ActiveCodeService::activateGroupedCode(1,$claims,1800000000,true,false,false,[1],'0012345678');
$check(($denied['status']??'')==='INVALID_CODE'&&$pdo->applicationWrites===0&&hash_equals($baseline,$snapshot()),'A code identity replacement after preflight is rejected before countdown or device binding');
$denied=ActiveCodeService::activateGroupedCode(1,$claims,1800000000,true,false,false,[],'0012345678');
$check(($denied['status']??'')==='INVALID_CODE'&&$pdo->applicationWrites===0&&hash_equals($baseline,$snapshot()),'An explicitly empty trusted group scope cannot mean all groups');
$allowed=ActiveCodeService::activateGroupedCode(1,$claims,1800000000,true,false,false,[1],'0012345678');
$line=$pdo->query('SELECT * FROM lines WHERE id=1')->fetch(PDO::FETCH_ASSOC);$check(($allowed['status']??'')==='SUCCESS'&&(int)$line['exp_date']===1800003600&&(int)$line['max_connections']===2&&$pdo->applicationWrites===2,'The same actual service activates eligible stock with its frozen hour and connection limit');
$active=$snapshot();$again=ActiveCodeService::activateGroupedCode(1,$claims,1800000010,true,false,false,[1],'0012345678');
$check(($again['status']??'')==='SUCCESS'&&!$again['new_activation']&&$pdo->applicationWrites===2&&hash_equals($active,$snapshot()),'Repeated activation preserves all active rows without new writes');
echo 'Activation locked scope: '.$checks.' checks; disposable SQLite fault injection only'.PHP_EOL;
}
