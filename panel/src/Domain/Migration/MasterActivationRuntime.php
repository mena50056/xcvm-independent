<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Explicit server configuration only. Request fields never configure compatibility. */
final class MasterActivationRuntime {
    public static function configuration(): ?array {
        $path=getenv('HORUS_MASTER_ACTIVATION_CONFIG');
        if(!is_string($path)||$path===''||!is_file($path)||is_link($path)||realpath($path)!==$path||filesize($path)>32768)return null;
        if(DIRECTORY_SEPARATOR==='/'&&(fileperms($path)&0077)!==0)return null;
        try{$c=json_decode((string)file_get_contents($path),true,16,JSON_THROW_ON_ERROR);}catch(\Throwable){return null;}
        if(!is_array($c)||($c['schema']??null)!==1||($c['enabled']??false)!==true||($c['path']??null)!=='/api/active'||($c['profile']??null)!=='master_v1')return null;
        if(!is_string($c['context_id']??null)||!preg_match('/^[A-Za-z0-9_-]{24,96}$/D',$c['context_id'])||!is_string($c['wire_key']??null)||$c['wire_key']===''||strlen($c['wire_key'])>1024)return null;
        if(array_key_exists('response_profile',$c)&&!\XcVm\Domain\Line\TrendV1Catalog::validResponseProfile($c['response_profile']))return null;
        return $c;
    }
    public static function service(object $db): ?MasterCodeActivation {
        return ($db->dbh??null) instanceof \PDO?new MasterCodeActivation($db->dbh):null;
    }
}
