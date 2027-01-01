<?php
declare(strict_types=1);
namespace XcVm\Domain\Management;
use XcVm\Core\Process\ProcessRunner;

/** Fixed MAIN jobs used by the original GUI. Caller cannot supply an OS command. */
final class Jobs {
    public static function activation(array $input): array {return \XcVm\Domain\Assistant\ActivationAdministration::handle($input);}
    public static function language(string $code): ?array {return \XcVm\Core\Localization\Translator::load($code);}
    public static function languages(): array {return \XcVm\Core\Localization\Translator::scanAvailableLanguages();}
    public static function moduleOverrides(): array {$file=CONFIG_PATH.'modules.php';$data=is_file($file)?require $file:[];return is_array($data)?$data:[];}
    public static function moduleUpload(string $source): ?array {
        $directory=realpath(TMP_PATH.'ui-uploads');$path=realpath($source);
        if(!$directory||!$path||!str_starts_with($path,$directory.'/')||!is_file($path)||is_link($source))throw new \InvalidArgumentException('VERIFIED_UPLOAD_REQUIRED');
        $target=CACHE_TMP_PATH.'module_upload_'.bin2hex(random_bytes(8));
        if(!copy($path,$target))throw new \RuntimeException('MODULE_UPLOAD_STAGE');chmod($target,0600);
        $job=\XcVm\Core\Module\ModuleJob::start('upload_install',$target);if($job===null)unlink($target);return $job;
    }
    public static function migrationRunning(): bool {
        $file=TMP_PATH.'.migration.pid';$pid=is_file($file)?(int)file_get_contents($file):0;
        return $pid>1&&is_file('/proc/'.$pid.'/cmdline')&&preg_match('/migrat(?:e|ion)/i',(string)file_get_contents('/proc/'.$pid.'/cmdline'))===1;
    }
    public static function migrate(array $options): bool {
        if($options===[]||count($options)>100)throw new \InvalidArgumentException('MIGRATION_OPTIONS');
        foreach($options as $option)if(!is_string($option)||!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$option))throw new \InvalidArgumentException('MIGRATION_OPTIONS');
        if(self::migrationRunning())posix_kill((int)file_get_contents(TMP_PATH.'.migration.pid'),9);
        file_put_contents(TMP_PATH.'.migration.options',json_encode(array_values($options),JSON_THROW_ON_ERROR),LOCK_EX);
        foreach(['.migration.status','.migration.pid','.migration.log'] as $file)if(is_file(TMP_PATH.$file))unlink(TMP_PATH.$file);
        $log=TMP_PATH.'.migration.log';$handle=fopen($log,'x');if(!$handle)return false;chmod($log,0600);fclose($handle);
        $process=proc_open(['/bin/sh','-c','"$0" "$@" &',PHP_BIN,MAIN_HOME.'console.php','migrate'],[0=>['file','/dev/null','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes);
        return is_resource($process)&&proc_close($process)===0;
    }
    public static function proxyPackage(int $id): array {
        self::id($id);$profiles=\XcVm\Core\Proxy\ProxyProfiles::app();$root=dirname(MAIN_HOME,2);$urlFile=CONFIG_PATH.'proxy_main_url';
        $url=is_file($urlFile)?trim((string)file_get_contents($urlFile)):'';
        if($url==='')foreach($profiles->parents() as $row)if((int)$row['is_main']===1){$ip=$row['server_ip'];$url='https://'.(str_contains($ip,':')?'['.$ip.']':$ip).':'.(int)$row['https_broadcast_port'].'/horus-proxy/v1/sync';break;}
        $enrollment=$profiles->enrollment($id,$url,(string)file_get_contents($root.'/tls/server.crt'));
        [$exit,$zip]=ProcessRunner::capture(['/usr/bin/python3',$root.'/deployment/build_proxy_package.py'],50331648,json_encode($enrollment,JSON_THROW_ON_ERROR));
        if($exit!==0||substr($zip,0,2)!=='PK')throw new \RuntimeException('PACKAGE_FAILED');
        return ['filename'=>'horus-proxy-'.$id.'.zip','package'=>base64_encode($zip)];
    }
    /** Fixed proxy installation operations execute on MAIN, never on the GUI host. */
    public static function proxyInstallation(array $input): array {
        if(!in_array($input['operation']??'', ['proxy_install_begin','install_confirm','install_status','install_cancel'],true))throw new \InvalidArgumentException('INVALID_ARGUMENTS');
        $profile=filter_var($input['profile_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($profile===false)throw new \InvalidArgumentException('INVALID_ARGUMENTS');
        $input['profile_id']=$profile;
        return \XcVm\Domain\Assistant\InstallationWizard::app()->handle($input);
    }
    public static function installStatus(int $id): ?array {
        self::id($id);$servers=\XcVm\Domain\Server\ServerRepository::getAll(true);$path=BIN_PATH.'install/'.$id.'.install';
        return isset($servers[$id])&&is_file($path)?['data'=>trim((string)file_get_contents($path)),'status'=>(int)$servers[$id]['status']]:null;
    }
    public static function reinstall(int $id,string $password,string $expectedHostkey='',bool $forgetHostkey=false): bool {
        self::id($id);$servers=\XcVm\Domain\Server\ServerRepository::getAll(true);$server=$servers[$id]??null;$file=BIN_PATH.'install/'.$id.'.json';
        if(!$server||!is_file($file)||$password==='')return false;
        $params=json_decode((string)file_get_contents($file),true,64,JSON_THROW_ON_ERROR);$type=(int)$server['server_type']===0?2:1;
        $tail=isset($params['http_broadcast_port'])?[(string)(int)$params['http_broadcast_port'],(string)(int)$params['https_broadcast_port']]:[];
        if($type===2&&!empty($server['serve_only'])){if($tail===[])$tail=[(string)(int)$server['http_broadcast_port'],(string)(int)$server['https_broadcast_port']];$tail[]='--serve-only';}
        $command=\XcVm\Domain\Server\InstallCredentials::command($type,$id,(int)$params['ssh_port'],(string)$params['root_username'],$password,$tail,$expectedHostkey,$forgetHostkey);
        $GLOBALS['db']->query('UPDATE servers SET status=3 WHERE id=?',$id);
        // The native credential helper produces this escaped, fixed installer command.
        shell_exec($command);return true;
    }
    /** Process IDs here always belong to MAIN, never to the GUI host. */
    public static function cache(string $action): bool {
        global $db;
        if(!in_array($action,['regenerate','enableCache','disableCache','enableHandler','disableHandler'],true))throw new \InvalidArgumentException('CACHE_ACTION_DENIED');
        if($action==='regenerate')return self::dispatch('cache.engine',['force'=>true]);
        $handler=in_array($action,['enableHandler','disableHandler'],true);
        $enabled=in_array($action,['enableCache','enableHandler'],true);
        $wasOff=false;
        if($action==='enableHandler'){$db->query('SELECT redis_handler FROM settings');$wasOff=!intval($db->get_row()['redis_handler']??0);}
        $db->query('UPDATE settings SET '.($handler?'redis_handler':'enable_cache').' = ?', $enabled?1:0);
        if(is_file(CACHE_TMP_PATH.'settings'))unlink(CACHE_TMP_PATH.'settings');
        if($handler){
            if(($pid=\XcVm\Infrastructure\Redis\RedisManager::panelServerPid())>0)posix_kill($pid,9);
            return !$enabled||ProcessRunner::start([PHP_BIN,MAIN_HOME.'console.php','cron:users','1',...($wasOff?['fresh']:[])]);
        }
        if(!$enabled)return self::dispatch('cache.rebuild');
        if(!self::dispatch('cache.engine'))return false;
        [$status]=ProcessRunner::capture(['/usr/bin/pgrep','-u',(string)posix_geteuid(),'-f','cache_handler|XC_VM\\[CacheHandler\\]']);
        return $status===0||self::dispatch('cache.handler');
    }
    public static function dispatch(string $job,array $params=[]): bool {
        [$args,$wait]=match($job){
            'backups.create'=>[['cron:backups','1'],false],
            'backups.verify'=>[['cron:backup_verify'],false],
            'cache.engine'=>[['cron:cache_engine',!empty($params['force'])?'force':''],true],
            'cache.rebuild'=>[['cron:cache'],true],
            'cache.handler'=>[['cache_handler'],false],
            'epg.refresh'=>[['cron:epg'],false],
            'tools.duplicates'=>[['tools','duplicates'],false],
            'providers.refresh'=>[['cron:providers',(string)self::id($params['id']??0)],false],
            default=>throw new \InvalidArgumentException('MAIN_JOB_NOT_ALLOWED')};
        $argv=[PHP_BIN,MAIN_HOME.'console.php',...array_filter($args,static fn($arg)=>$arg!=='')];
        return $wait?ProcessRunner::run($argv,true)===0:ProcessRunner::start($argv);
    }
    private static function id(mixed $id): int {if(!filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))throw new \InvalidArgumentException('POSITIVE_ID_REQUIRED');return (int)$id;}
}
