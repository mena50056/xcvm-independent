<?php
declare(strict_types=1);
require __DIR__.'/../runtime/ui-main/Access.php';
use Horus\Ui\Main\Access;
$pdo=new PDO('sqlite::memory:');$pdo->exec('CREATE TABLE access_codes(id INTEGER,code TEXT,type INTEGER,groups TEXT,whitelist TEXT,enabled INTEGER)');
$insert=$pdo->prepare('INSERT INTO access_codes VALUES(?,?,?,?,?,?)');
$insert->execute([1,'ADMIN',0,'[1]','[]',1]);$insert->execute([2,'RESELLER',1,'[2]','["2001:db8::1"]',1]);$insert->execute([3,'PLAYER',6,'[]','[]',1]);$insert->execute([4,'DISABLED',0,'[]','[]',0]);
if(Access::find($pdo,1)['scope']!=='admin'||Access::find($pdo,'RESELLER',true)['scope']!=='reseller')throw new RuntimeException('Native GUI scope mismatch');
foreach([3,4,99] as $id)if(Access::find($pdo,$id)!==null)throw new RuntimeException('Non-GUI or disabled code accepted');
$code=Access::find($pdo,2);
if(Access::publicInfo($code,'2001:0db8:0:0::1')!==['id'=>2,'code'=>'RESELLER','scope'=>'reseller']||Access::publicInfo($code,'192.0.2.1')!==null)throw new RuntimeException('Native whitelist bypass or private fields exposed');
echo "PASS Native admin/reseller scope, code status, IP whitelist and minimal lookup response\n";
