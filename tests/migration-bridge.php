<?php
declare(strict_types=1);
// Disposable integration adapter: fixed UNIX-socket QA database, never a native deployment endpoint.
foreach(['Stage','SqlDumpReader','Profiles','TargetDatabase','Conversion','SourceArchive','JobStore','Center'] as $file)require dirname(__DIR__).'/panel/src/Domain/Migration/'.$file.'.php';
require dirname(__DIR__).'/panel/src/Core/Backup/BackupIntegrity.php';
use XcVm\Domain\Migration\{TargetDatabase,JobStore,Center};
$root=(string)getenv('HORUS_MIGRATION_HTTP_STATE');$socket=getenv('HORUS_MIGRATION_TEST_SOCKET');$database=getenv('HORUS_MIGRATION_TEST_DATABASE');
if(!$socket||!str_starts_with($root,sys_get_temp_dir().'/horus-migration-http-')||!preg_match('/^migration_qa_[a-z0-9_]+$/D',(string)$database))throw new RuntimeException('DISPOSABLE_DATABASE_REQUIRED');
$pdo=new PDO('mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$target=static fn()=>new TargetDatabase($pdo);$backup=static function()use($root,$socket,$database):string{
 $name='pre_import_'.bin2hex(random_bytes(8)).'.sql';$file=$root.'/backups/'.$name;
 $process=proc_open(['mariadb-dump','--no-defaults','--socket='.$socket,'-u','root','--single-transaction',$database],[0=>['file','/dev/null','r'],1=>['file',$file,'x'],2=>['file','/dev/null','a']],$pipes);if(!is_resource($process)||proc_close($process)!==0)throw new RuntimeException('MIGRATION_BACKUP_FAILED');chmod($file,0600);\XcVm\Core\Backup\BackupIntegrity::seal($file);if(\XcVm\Core\Backup\BackupIntegrity::inspect($file)!=='verified')throw new RuntimeException('MIGRATION_BACKUP_FAILED');return $name;
};
$launch=static function($scope,$id)use($root){$p=proc_open(['/usr/bin/setsid','-f',PHP_BINARY,__FILE__,'work',$scope,$id],[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file',$root.'/worker.log','a']],$pipes);if(!is_resource($p)||proc_close($p)!==0)throw new RuntimeException('MIGRATION_WORKER_UNAVAILABLE');};
$center=new Center(new JobStore($root.'/imports'),$target,$backup,$launch);
if(($argv[1]??'')==='work'){$center->work($argv[2],$argv[3]);exit;}
try{$request=json_decode(stream_get_contents(STDIN),true,24,JSON_THROW_ON_ERROR);$result=$center->request(...$request);echo json_encode(['ok'=>true,'result'=>$result],JSON_THROW_ON_ERROR);}
catch(Throwable $e){echo json_encode(['ok'=>false,'error'=>str_starts_with($e->getMessage(),'MIGRATION_')?$e->getMessage():'MIGRATION_JOB_FAILED']);}
