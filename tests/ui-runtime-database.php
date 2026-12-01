<?php
declare(strict_types=1);
require __DIR__.'/../runtime/ui-main/Database.php';require __DIR__.'/../hosted-ui/full/RemoteDatabase.php';
$native=new PDO('sqlite::memory:');$backend=new Horus\Ui\Main\Database(fn()=> $native);$remote=new Horus\Ui\Frontend\RemoteDatabase(fn($op,$args)=>$backend->run($op,$args));
$remote->exec('CREATE TABLE items(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT,value BLOB,optional INTEGER)');
$statement=$remote->prepare('INSERT INTO items(name,value,optional) VALUES(?,?,?)');$name='عربي';$statement->bindParam(1,$name);$statement->bindValue(2,"binary\x00\xff",PDO::PARAM_LOB);$statement->bindValue(3,null,PDO::PARAM_NULL);$statement->execute();if($remote->lastInsertId()!=='1')throw new RuntimeException('Insert id lost');
$name='changed';$statement->execute();if($remote->lastInsertId()!=='2')throw new RuntimeException('Bound reference not re-read');
$remote->beginTransaction();$remote->exec("INSERT INTO items(name) VALUES('rollback')");if(!$remote->inTransaction())throw new RuntimeException('Transaction not on MAIN');$remote->rollBack();if($native->query('SELECT COUNT(*) FROM items')->fetchColumn()!==2)throw new RuntimeException('Rollback failed');
$remote->beginTransaction();$remote->exec("INSERT INTO items(name) VALUES('commit')");$remote->commit();if($native->query('SELECT COUNT(*) FROM items')->fetchColumn()!==3)throw new RuntimeException('Commit failed');
foreach([PDO::FETCH_ASSOC,PDO::FETCH_NUM,PDO::FETCH_BOTH,PDO::FETCH_OBJ,PDO::FETCH_COLUMN] as $mode){$sql='SELECT id,name FROM items ORDER BY id';$actual=$remote->query($sql)->fetchAll($mode);$expected=$native->query($sql)->fetchAll($mode);if($actual!=$expected)throw new RuntimeException('Fetch mode differs: '.$mode);}
$rows=$remote->query('SELECT value,optional FROM items WHERE id=1')->fetch(PDO::FETCH_ASSOC);if($rows['value']!=="binary\x00\xff"||$rows['optional']!==null)throw new RuntimeException('Blob/null changed');
if($remote->quote("'\\عربي")!==$native->quote("'\\عربي"))throw new RuntimeException('Quoting differs');
$row=$remote->query('SELECT id,name FROM items ORDER BY id')->fetchObject();if($row->id!==1||$row->name!=='عربي')throw new RuntimeException('Object fetch differs');
echo "PASS MAIN-side transactions, rollback, native quoting, binary values, references and original PDO fetch modes\n";
