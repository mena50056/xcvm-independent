<?php
declare(strict_types=1);
final class HorusPanelPath {
    public static function normalize(string $base): string {
        if($base!==''&&!preg_match('~^/[A-Z][A-Z0-9_]{0,23}$~D',$base))throw new InvalidArgumentException('INVALID_PANEL_PATH');
        return $base;
    }
    public static function configured(): string {return self::normalize((string)getenv('HORUS_UI_BASE_PATH'));}
    public static function strip(string $path,string $base): ?string {
        return $base===''?$path:(str_starts_with($path,$base.'/')?substr($path,strlen($base)):null);
    }
    public static function cookieName(string $base): string {return $base===''?'__Host-horus_ui':'__Secure-horus_ui_'.substr(hash('sha256',$base),0,16);}
}
