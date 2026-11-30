<?php
declare(strict_types=1);
namespace XcVm\Domain\Stream;

use XcVm\Core\Util\PublicAddress;
use XcVm\Domain\Server\ProxyRoute;

/** Preview routing never falls back to an origin when its proxy is required. */
final class AdminPreview {
    public static function publicBase(int $origin, array $servers, string $scheme): ?array {
        $server=$servers[$origin]??null;
        if (!$server || empty($server['enabled']) || empty($server['server_online']) || (int)($server['server_type']??0)!==0) return null;
        $target=$origin;
        $proxied=!empty($server['enable_proxy']);
        if ($proxied) {
            $ids=[];
            foreach ($servers as $id=>$proxy) {
                if ((int)($proxy['server_type']??0)===1 && !empty($proxy['enabled']) && !empty($proxy['server_online']) && (int)($proxy[$scheme.'_broadcast_port']??0)>0 && in_array($origin,array_map('intval',(array)($proxy['parent_id']??[])),true)) $ids[]=(int)$id;
            }
            if (!$ids) return null;
            sort($ids,SORT_NUMERIC);$target=$ids[0];
        }
        $edge=$servers[$target];$port=(int)($edge[$scheme.'_broadcast_port']??0);
        $host=trim(explode(',',(string)($edge['domain_name']??''))[0]) ?: (string)($edge['server_ip']??'');
        if (!in_array($scheme,['https','http'],true) || $port<1 || $port>65535 || $host==='' || preg_match('/[\s\/\\\\@?#]/',$host)) return null;
        $base=$scheme.'://'.PublicAddress::forUrl($host).':'.$port.'/';
        // Always name the parent, including MAIN: the edge's default host may
        // point at another server in a multi-host configuration.
        if ($proxied) $base.=ProxyRoute::segment($target,$origin,$servers).'/';
        return ['base'=>$base,'proxied'=>$proxied];
    }

    /** Pure selection; the controller alone mints the viewer token. */
    public static function select(array $stream, array $rows, array $servers, string $type, string $scheme): array {
        if ($type==='timeshift') {
            $id=(int)($stream['tv_archive_server_id']??0);
            if ($id<1 || (int)($stream['tv_archive_duration']??0)<1) return ['state'=>'archive_unavailable'];
            $route=self::publicBase($id,$servers,$scheme);
            return $route ? ['state'=>'ready','server_id'=>$id,'route'=>$route,'on_demand'=>false] : ['state'=>'server_or_proxy_unavailable'];
        }
        if (!$rows) return ['state'=>'unassigned'];
        $online=[];
        foreach ($rows as $row) {
            $server=$servers[(int)$row['server_id']]??[];
            if (!empty($server['enabled']) && !empty($server['server_online']) && (int)($server['server_type']??0)===0) $online[]=$row;
        }
        if (!$online) return ['state'=>'server_offline'];
        usort($online,static fn($a,$b)=>(int)$a['server_id']<=>(int)$b['server_id']);
        $ready=[];$starting=false;$failed=false;$blocked=null;
        foreach ($online as $row) {
            $status=(int)($row['stream_status']??0);$demand=!empty($row['on_demand']) && $type==='live';
            $running=(int)($row['pid']??0)>0 && $status===0 && empty($row['to_analyze']);
            if ($running || ($demand && $status!==1)) {
                $id=(int)$row['server_id'];$route=self::publicBase($id,$servers,$scheme);
                if (!$route) {$blocked=!empty($servers[$id]['enable_proxy'])?'proxy_unavailable':'server_or_proxy_unavailable';continue;}
                $ready[]=['state'=>'ready','server_id'=>$id,'route'=>$route,'on_demand'=>$demand&&!$running];
            }
            if ($status===2 || !empty($row['to_analyze'])) $starting=true;
            if ($status===1) $failed=true;
        }
        if ($ready) return $ready[0];
        return ['state'=>$blocked??($starting?'preparing':($failed?'source_failed':'stopped'))];
    }
}
