<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Common.php';

final class Configuration {
    public static function rootPath(string $p,bool $directory=false,bool $private=false): void {
        if(!preg_match('~^/[A-Za-z0-9_./-]+$~D',$p)||in_array('..',explode('/',$p),true))throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $s=lstat($p);if(!$s||is_link($p)||$s['uid']!==0||($s['mode']&($private?0077:0022))!==0||($directory?!is_dir($p):!is_file($p)))throw new \RuntimeException('ROOT_CONFIG_REQUIRED');
    }
    public static function load(string $path): array {
        if(PHP_SAPI!=='cli'||posix_geteuid()!==0)throw new \RuntimeException('ROOT_WORKER_REQUIRED');
        foreach(['sodium','pdo_sqlite','openssl'] as $e)if(!extension_loaded($e))throw new \RuntimeException('WORKER_EXTENSION_REQUIRED');
        self::rootPath($path,false,true);$c=Common::read($path,32768);
        foreach(['app_root','registry','state','snapshots','lifecycle_state'] as $key)self::rootPath($c[$key],true,in_array($key,['registry','state','lifecycle_state'],true));
        foreach(['php','fpm_binary','python'] as $key)self::rootPath($c[$key]);
        if(isset($c['monitor_ui_ca']))self::rootPath($c['monitor_ui_ca']);
        $web=lstat($c['web_state']);if(!$web||is_link($c['web_state'])||!is_dir($c['web_state'])||($web['mode']&0077)!==0||$web['uid']===0)throw new \RuntimeException('ISOLATED_MANAGER_POOL_REQUIRED');
        if(!preg_match('/^[a-f0-9]{64}$/D',$c['request_key']??''))throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $u=parse_url($c['origin']);if(($u['scheme']??'')!=='https'||empty($u['host'])||isset($u['user'])||isset($u['pass'])||isset($u['path'])||isset($u['query'])||isset($u['fragment'])||preg_match('/[\x00-\x20]/',$c['origin']))throw new \RuntimeException('HTTPS_ORIGIN_REQUIRED');
        if(!preg_match('~^/[a-z][a-z0-9-]{2,23}$~D',$c['base_path']??''))throw new \RuntimeException('INVALID_MANAGER_PATH');
        return $c;
    }
}
