<?php
declare(strict_types=1);
namespace Horus\Lifecycle;

final class Types {
    public const ACTIONS=['install','connect','reinstall'];
    public static function id(mixed $id): string {
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \InvalidArgumentException('INVALID_JOB');
        return $id;
    }
    public static function target(array $input,array $policy=[]): array {
        $ip=$input['ip']??'';$port=filter_var($input['ssh_port']??22,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
        if(!is_string($ip)||!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)||!$port)throw new \InvalidArgumentException('INVALID_SERVER');
        $public=filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
        $number=(int)sprintf('%u',ip2long($ip));
        foreach([['100.64.0.0',10],['198.18.0.0',15],['224.0.0.0',4],['240.0.0.0',4],['0.0.0.0',8]] as [$network,$bits]){if(($number>>(32-$bits))===((int)sprintf('%u',ip2long($network))>>(32-$bits)))throw new \InvalidArgumentException('SERVER_ADDRESS_NOT_ALLOWED');}
        $exception=in_array($ip,$policy['test_addresses']??[],true);
        if((!$public&&!$exception)||in_array($ip,$policy['denied_addresses']??[],true)||str_starts_with($ip,'127.')||str_starts_with($ip,'169.254.')||$ip==='0.0.0.0')throw new \InvalidArgumentException('SERVER_ADDRESS_NOT_ALLOWED');
        $action=$input['action']??'';
        if(!in_array($action,self::ACTIONS,true))throw new \InvalidArgumentException('INVALID_ACTION');
        return ['ip'=>$ip,'ssh_port'=>$port,'action'=>$action];
    }
    public static function confirmation(array $job): string {
        return (($job['needs_host_confirmation']??false)?'TRUST ':($job['action']==='reinstall'?'RESET ':'CONNECT ')).$job['ip'];
    }
    public static function projection(array $job): array {
        $keys=['id','panel','action','ip','ssh_port','state','phase','created','updated','error','fingerprint','fingerprint_changed','previous_fingerprint','plan','main_url','expires','backup','rollback','needs_host_confirmation'];
        $out=array_intersect_key($job,array_flip($keys));if(isset($out['plan']))$out['plan']=array_intersect_key($out['plan'],array_flip(['os','installed','free_bytes','summary','streams','lines','runtime_ready']));return $out;
    }
}
