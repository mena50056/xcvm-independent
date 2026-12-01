<?php
declare(strict_types=1);
namespace Horus\Ui\Main;

/** Native GUI codes only; subscriber, API and player routes stay on MAIN. */
final class Access {
    public static function find(\PDO $pdo, int|string $value, bool $byCode=false): ?array {
        $query=$pdo->prepare('SELECT `id`, `code`, `type`, `groups`, `whitelist` FROM `access_codes` WHERE '.($byCode?'`code`':'`id`').'=? AND `enabled`=1');
        $query->execute([$value]);$row=$query->fetch(\PDO::FETCH_ASSOC);
        if(!$row||!in_array((int)$row['type'],[0,1],true))return null;
        $row['id']=(int)$row['id'];$row['scope']=(int)$row['type']===1?'reseller':'admin';
        return $row;
    }
    public static function allowed(array $code,string $client): bool {
        $ips=array_values(array_filter(json_decode((string)($code['whitelist']??''),true)?:[],static fn($ip)=>is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP)));
        if(!$ips)return true;
        foreach($ips as $ip)if(inet_pton($ip)===inet_pton($client))return true;
        return false;
    }
    public static function publicInfo(?array $code,string $client): ?array {
        return $code&&self::allowed($code,$client)?array_intersect_key($code,array_flip(['id','code','scope'])):null;
    }
}
