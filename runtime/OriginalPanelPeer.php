<?php
declare(strict_types=1);

/** Restore viewer context only for a configured UI relay. Never authenticates an admin. */
final class HorusOriginalPanelPeer {
    public static function resolve(array $server,string $state): array {
        $path=(string)parse_url($server['REQUEST_URI']??'/',PHP_URL_PATH);
        if(!str_starts_with($path,'/horus_xc/'))return $server;
        $key=$server['HTTP_X_HORUS_ORIGINAL_KEY']??'';
        if($key==='')return $server;
        require_once __DIR__.'/ConnectProtocol.php';
        $file=rtrim($state,'/').'/original-ui.json';
        if(!$state||!is_file($file))throw new HorusConnectError(403,'UI_RELAY_NOT_ENABLED');
        $config=HorusConnectProtocol::load($file);
        if(empty($config['enabled'])||!in_array($server['REMOTE_ADDR']??'', $config['peer_ips']??[],true)
            ||!preg_match('/^[a-f0-9]{64}$/D',(string)($config['secret']??''))||!is_string($key)||!hash_equals($config['secret'],$key))throw new HorusConnectError(403,'UI_RELAY_DENIED');
        $ip=$server['HTTP_X_HORUS_ORIGINAL_VIEWER']??'';$host=$server['HTTP_X_HORUS_ORIGINAL_HOST']??'';
        $origin=$config['ui_origin']??'';$parts=parse_url($origin);
        $expected=is_array($parts)&&isset($parts['host'])?$parts['host'].(isset($parts['port'])?':'.$parts['port']:''):'';
        if(!filter_var($ip,FILTER_VALIDATE_IP)||!$expected||$host!==$expected||($parts['scheme']??'')!=='https')throw new HorusConnectError(403,'UI_RELAY_CONTEXT_INVALID');
        // The original admin login, permissions, session binding and 2FA still run normally.
        $server['REMOTE_ADDR']=$ip;$server['HTTP_HOST']=$host;$server['HTTPS']='on';
        $server['HORUS_ORIGINAL_RELAY']=true;
        unset($server['HTTP_X_HORUS_ORIGINAL_KEY'],$server['HTTP_X_HORUS_ORIGINAL_VIEWER'],$server['HTTP_X_HORUS_ORIGINAL_HOST']);
        return $server;
    }
}
