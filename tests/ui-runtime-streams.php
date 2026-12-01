<?php
declare(strict_types=1);
namespace Horus\Ui\Frontend {class Runtime {public static $backend;public static function call(string $op,array $args=[]): mixed{return self::$backend->run($op,$args);}}}
namespace {
require __DIR__.'/../runtime/ui-main/Files.php';require __DIR__.'/../hosted-ui/full/Filesystem.php';
$root=sys_get_temp_dir().'/horus-main-streams-'.bin2hex(random_bytes(5));mkdir($root,0700);$backend=new Horus\Ui\Main\Files(['backups'=>$root]);Horus\Ui\Frontend\Runtime::$backend=$backend;Horus\Ui\Frontend\Filesystem::register();
$uri='horus-main://backups/backup.sql';$data=str_repeat("Main backup\x00\xff\n",30000);if(file_put_contents($uri,$data)!==strlen($data))throw new RuntimeException('MAIN write failed');
if(@file_get_contents('horus-main://backups/absent')!==false)throw new RuntimeException('Missing data should return false to native callers');
if(file_get_contents($root.'/backup.sql')!==$data||file_get_contents($uri)!==$data)throw new RuntimeException('Backup moved or bytes differ');
if(file_get_contents($uri,false,null,17,19)!==substr($data,17,19))throw new RuntimeException('Buffered seek differs');
$stream=fopen($uri,'r+');if(fread($stream,7)!==substr($data,0,7))throw new RuntimeException('Read differs');fseek($stream,0,SEEK_CUR);fwrite($stream,'REPLACE');fclose($stream);$data=substr_replace($data,'REPLACE',7,7);if(file_get_contents($root.'/backup.sql')!==$data)throw new RuntimeException('Read-ahead/write position differs');
$native=fopen($root.'/backup.sql','r+');$id=$backend->adopt($native);$adopted=Horus\Ui\Frontend\Filesystem::adopt($id);if(!flock($adopted,LOCK_EX|LOCK_NB))throw new RuntimeException('Remote lock failed');$second=fopen($root.'/backup.sql','r+');if(flock($second,LOCK_EX|LOCK_NB))throw new RuntimeException('Lock is not really on MAIN');fclose($second);flock($adopted,LOCK_UN);fclose($adopted);
if(Horus\Ui\Frontend\Filesystem::glob('horus-main://backups/*.sql')!==[$uri])throw new RuntimeException('Glob differs');if(!is_file($uri)||filesize($uri)!==strlen($data))throw new RuntimeException('Native stat differs');
unlink($uri);rmdir($root);echo "PASS Native PHP file functions, buffered seeking, MAIN-side locks and no local backup copies\n";
}
