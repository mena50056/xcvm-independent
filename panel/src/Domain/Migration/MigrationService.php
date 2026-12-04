<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

use XcVm\Core\Backup\{BackupService,BackupIntegrity};

final class MigrationService {
    private static function center(): Center {
        if(!defined('MAIN_HOME')||!extension_loaded('pdo_sqlite')||!extension_loaded('pdo_mysql')||!extension_loaded('sodium')||!extension_loaded('zlib')||!extension_loaded('iconv')||!function_exists('proc_open')||!is_file('/usr/bin/setsid')||!is_file('/usr/bin/nice'))throw new \RuntimeException('MIGRATION_REQUIREMENTS');
        $store=new JobStore(MAIN_HOME.'backups/imports');
        $target=static function(): TargetDatabase {global $db;if(!isset($db->dbh)||!$db->dbh instanceof \PDO)throw new \RuntimeException('MIGRATION_MYSQL_REQUIRED');return new TargetDatabase($db->dbh);};
        $backup=static function()use($target): string {
            $pdo=$target()->pdo;$estimate=(int)$pdo->query('SELECT COALESCE(SUM(DATA_LENGTH+INDEX_LENGTH),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn();
            if(!BackupService::roomForDump($estimate,(float)disk_free_space(MAIN_HOME.'backups')))throw new \RuntimeException('MIGRATION_DISK_SPACE');
            $name='pre_import_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(6)).'.sql';$file=MAIN_HOME.'backups/'.$name;
            if(!BackupService::create($file))throw new \RuntimeException('MIGRATION_BACKUP_FAILED');chmod($file,0600);BackupIntegrity::seal($file);if(BackupIntegrity::inspect($file)!=='verified')throw new \RuntimeException('MIGRATION_BACKUP_FAILED');return $name;
        };
        $launch=static function(string $scope,string $id): void {
            JobStore::scope($scope);JobStore::id($id);
            $env=getenv();foreach(['HORUS_UI_GRANT','HORUS_UI_CLIENT','HORUS_UI_SESSION'] as $key)unset($env[$key]);
            $argv=['/usr/bin/setsid','-f','/usr/bin/nice','-n','10',PHP_BINARY,'-d','memory_limit=512M',MAIN_HOME.'console.php','migration-center',$scope,$id];
            $p=proc_open($argv,[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes,MAIN_HOME,$env,['bypass_shell'=>true]);if(!is_resource($p)||proc_close($p)!==0)throw new \RuntimeException('MIGRATION_WORKER_UNAVAILABLE');
        };
        return new Center($store,$target,$backup,$launch,static fn()=>BackupIntegrity::lock());
    }
    /** This is the only runtime-exported method. Scope is additionally bound to the signed MAIN grant. */
    public static function request(string $scope,string $operation,array $data=[]): array {
        $grant=(string)getenv('HORUS_UI_GRANT');if(!preg_match('/^[a-f0-9]{24}$/D',$grant))throw new \RuntimeException('MIGRATION_GATEWAY_REQUIRED');JobStore::scope($scope);
        if(!in_array($operation,['features','list','status','cancel'],true)&&file_exists('/var/lib/xcvm-independent-updates/maintenance-active.json'))throw new \RuntimeException('MIGRATION_MAINTENANCE_BUSY');
        try{return self::center()->request(hash('sha256',$grant.':'.$scope),$operation,$data);}
        catch(\Throwable $e){throw new \RuntimeException(preg_match('/^MIGRATION_[A-Z0-9_]{1,65}$/D',$e->getMessage())?$e->getMessage():'MIGRATION_JOB_FAILED');}
    }
    public static function worker(string $scope,string $id): void {
        if(PHP_SAPI!=='cli'||getenv('HORUS_UI_GRANT'))throw new \RuntimeException('MIGRATION_CLI_ONLY');self::center()->work(JobStore::scope($scope),JobStore::id($id));
    }
}
