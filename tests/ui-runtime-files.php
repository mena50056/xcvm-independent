<?php
declare(strict_types=1);
require __DIR__.'/../runtime/ui-main/Files.php';
$root=sys_get_temp_dir().'/horus-main-files-'.bin2hex(random_bytes(5));mkdir($root,0700);mkdir($root.'/backups',0700);mkdir($root.'/private',0700);file_put_contents($root.'/private/key','not readable');symlink($root.'/private',$root.'/backups/escape');
$files=new Horus\Ui\Main\Files(['backups'=>$root.'/backups']);
foreach(['horus-main://private/key','horus-main://backups/../private/key','horus-main://backups/escape/key','file:///etc/passwd'] as $path){try{$files->path($path);throw new RuntimeException('Path escape accepted');}catch(InvalidArgumentException){}}
$id=$files->run('files.open',['path'=>'horus-main://backups/test.sql','mode'=>'w+']);$files->run('files.write',['id'=>$id,'data'=>"sql\x00\xff"]);$files->run('files.seek',['id'=>$id,'offset'=>0]);if($files->run('files.read',['id'=>$id,'length'=>100])!=="sql\x00\xff")throw new RuntimeException('File bytes changed');
if(!$files->run('files.lock',['id'=>$id,'operation'=>LOCK_EX|LOCK_NB]))throw new RuntimeException('MAIN lock failed');$files->run('files.close',['id'=>$id]);
$paths=$files->run('files.glob',['path'=>'horus-main://backups/*.sql']);if($paths!==['horus-main://backups/test.sql'])throw new RuntimeException('Glob mapping failed');
$files->run('files.unlink',['path'=>$paths[0]]);unlink($root.'/backups/escape');unlink($root.'/private/key');rmdir($root.'/backups');rmdir($root.'/private');rmdir($root);echo "PASS MAIN-only file storage, native locks, binary data, bounded paths and symlink escape denial\n";
