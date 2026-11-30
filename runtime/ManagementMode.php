<?php
declare(strict_types=1);

/** Management routing only. Playback/auth/cluster paths never depend on this config. */
final class HorusManagementMode {
    public static function load(string $state): array {
        $file=rtrim($state,'/').'/management.json';
        if(!$state||!file_exists($file))return ['mode'=>'local'];
        require_once __DIR__.'/ConnectProtocol.php';
        $config=HorusConnectProtocol::load($file);
        if(!in_array($config['mode']??null,['local','hosted'],true))throw new RuntimeException('INVALID_MANAGEMENT_MODE');
        if($config['mode']==='hosted')self::origin($config['ui_origin']??'');
        return $config;
    }
    public static function origin(mixed $value): string {
        if(!is_string($value)||strlen($value)>2048||preg_match('/[\x00-\x20\x7f]/',$value))throw new InvalidArgumentException('HTTPS_UI_ORIGIN_REQUIRED');
        $p=parse_url($value);
        if(!$p||($p['scheme']??'')!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])||!in_array($p['path']??'',['','/'],true))throw new InvalidArgumentException('HTTPS_UI_ORIGIN_REQUIRED');
        return rtrim($value,'/');
    }
    /** Call only on graphical/fallback paths, after subscriber/media/cluster routes. */
    public static function handle(string $path,string $state): bool {
        try {$config=self::load($state);}catch(Throwable){self::respond(503,['error'=>'MANAGEMENT_CONFIG_UNAVAILABLE']);return true;}
        if($path==='/.well-known/horus-main'){
            if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){header('Allow: GET, HEAD');self::respond(405,['error'=>'METHOD_NOT_ALLOWED']);return true;}
            self::respond(200,['service'=>'horus-main','management'=>$config['mode'],'status'=>'ok']);return true;
        }
        if($config['mode']!=='hosted')return false;
        // Original-page compatibility relay: only runtime/OriginalPanelPeer.php sets this.
        if(!empty($_SERVER['HORUS_ORIGINAL_RELAY'])&&str_starts_with($path,'/horus_xc/'))return false;
        if($path==='/'&&in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true))self::respond(200,['service'=>'horus-main','management'=>'hosted','status'=>'ok']);
        else self::respond(404,['error'=>'MANAGEMENT_REMOTE_ONLY']);
        return true;
    }
    private static function respond(int $status,array $data): void {
        http_response_code($status);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo json_encode($data,JSON_UNESCAPED_SLASHES);
    }
}
