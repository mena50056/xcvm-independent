<?php
declare(strict_types=1);
namespace XcVm\Core\Filesystem;

/** Separates customer data paths from the deploy root of the graphical PHP code. */
final class MainData {
    public static function status(): array {static $status;return $status??=\Horus\Ui\Frontend\Runtime::call('health');}
    public static function volume(string $name): array {if(!in_array($name,['panel','tmp'],true))throw new \InvalidArgumentException('MAIN_VOLUME');if(defined('HORUS_FULL_UI'))return self::status()['volumes'][$name];$path=$name==='panel'?MAIN_HOME:TMP_PATH;return ['total'=>disk_total_space($path),'free'=>disk_free_space($path)];}
    public static function path(string $relative): string {if(in_array('..',explode('/',$relative),true)||strpbrk($relative,"\\\0")!==false||str_starts_with($relative,'/'))throw new \InvalidArgumentException('Relative MAIN data path required');return defined('HORUS_FULL_UI')?'horus-main://'.$relative:MAIN_HOME.$relative;}
    public static function glob(string $pattern,int $flags=0): array|false {return defined('HORUS_FULL_UI')?\Horus\Ui\Frontend\Filesystem::glob($pattern,$flags):glob($pattern,$flags);}
    public static function temporary(string $directory,string $prefix): string|false {return defined('HORUS_FULL_UI')?\Horus\Ui\Frontend\Filesystem::temporary($directory,$prefix):tempnam($directory,$prefix);}
}
