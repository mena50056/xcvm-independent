<?php
declare(strict_types=1);
namespace Horus\Lifecycle;
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';

/** Only the vendor's root CLI service may read provisioning configuration. */
final class Configuration {
    public static function privatePath(string $path,bool $directory=false,bool $private=true): void {
        clearstatcache(true,$path);$s=lstat($path);
        if(!$s||is_link($path)||$s['uid']!==0||($s['mode']&($private?0077:0022))!==0||($directory?!is_dir($path):!is_file($path)))throw new \RuntimeException('ROOT_OWNED_CONTROL_PATH_REQUIRED');
    }
    public static function dependencies(): void {
        if(PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()!==0)throw new \RuntimeException('ROOT_CLI_WORKER_REQUIRED');
        foreach(['ssh2','sodium','pdo_sqlite','curl','openssl'] as $extension)if(!extension_loaded($extension))throw new \RuntimeException('CONTROL_CLI_EXTENSION_REQUIRED');
        foreach(['proc_open','fsync'] as $function)if(!function_exists($function))throw new \RuntimeException('CONTROL_CLI_FUNCTION_REQUIRED');
    }
    public static function catalog(string $path): array {
        self::privatePath($path);$catalog=\HorusConnectProtocol::load($path);
        if(($catalog['profile']??'')!=='hosted-full'||!preg_match('/^[a-f0-9]{64}$/D',$catalog['sha256']??'')||!is_string($catalog['package']??null)||!str_starts_with($catalog['package'],'/'))throw new \RuntimeException('PACKAGE_UNAVAILABLE');
        self::privatePath($catalog['package']);return $catalog;
    }
    public static function load(string $path): array {
        self::dependencies();self::privatePath($path);$c=\HorusConnectProtocol::load($path);
        foreach(['state','registry','snapshots','app_root','catalog'] as $key)if(!is_string($c[$key]??null)||!str_starts_with($c[$key],'/')||in_array('..',explode('/',$c[$key]),true))throw new \RuntimeException('CONTROL_CONFIGURATION_REQUIRED');
        foreach(['state','registry'] as $key)self::privatePath($c[$key],true);
        foreach(['snapshots','app_root'] as $key)self::privatePath($c[$key],true,false);
        if(!filter_var($c['peer']??'',FILTER_VALIDATE_IP))throw new \RuntimeException('PUBLIC_GUI_PEER_REQUIRED');
        $c['policy']['denied_addresses']=array_unique(array_merge($c['policy']['denied_addresses']??[],[$c['peer']]));
        self::catalog($c['catalog']);return $c;
    }
}
