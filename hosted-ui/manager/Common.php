<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';

final class Common {
    public static function id(mixed $id): string {if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \RuntimeException('INVALID_REQUEST');return $id;}
    public static function read(string $file,int $max=8388608): array {
        clearstatcache(true,$file);$s=lstat($file);
        if(!$s||is_link($file)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0||$s['size']>$max)throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $raw=file_get_contents($file,false,null,0,$max+1);if($raw===false||strlen($raw)>$max)throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $data=json_decode($raw,true,24,JSON_THROW_ON_ERROR);if(!is_array($data))throw new \RuntimeException('PRIVATE_STATE_REQUIRED');return $data;
    }
    public static function write(string $file,array $data,?array $owner=null,bool $durable=true): void {
        $dir=dirname($file);if(!is_dir($dir)||is_link($dir))throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $tmp=$dir.'/.manager-'.bin2hex(random_bytes(12));$f=fopen($tmp,'x');if(!$f)throw new \RuntimeException('STATE_WRITE_FAILED');chmod($tmp,0600);
        try{$raw=\HorusConnectProtocol::json($data);if(fwrite($f,$raw)!==strlen($raw))throw new \RuntimeException('STATE_WRITE_FAILED');fflush($f);if($durable)fsync($f);if($owner){chown($tmp,$owner['uid']);chgrp($tmp,$owner['gid']);}fclose($f);$f=null;if(!rename($tmp,$file))throw new \RuntimeException('STATE_WRITE_FAILED');}
        finally{if(is_resource($f))fclose($f);if(is_file($tmp))unlink($tmp);}
    }
    public static function directory(string $path): void {\HorusConnectProtocol::directory($path);}
}
