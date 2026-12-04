<?php
declare(strict_types=1);
namespace Horus\Maintenance;
require_once dirname(__DIR__).'/lifecycle/ClientQueue.php';

/** Tenant pool submits encrypted commands; privileged paths and SSH never enter HTTP. */
final class ClientQueue {
    public function __construct(private string $state) {}
    public function status(): array {
        $path=$this->state.'/maintenance-status.json';
        if(!is_file($path)||is_link($path))return ['enabled'=>false,'paired'=>false,'current'=>['main'=>null,'ui'=>null,'nodes'=>[]],'release'=>null,'checkpoints'=>[],'job'=>null,'history'=>[]];
        $value=\HorusConnectProtocol::load($path);
        return array_intersect_key($value,array_flip(['enabled','paired','current','release','checkpoints','job','history','last_request','error']));
    }
    public function request(array $input,string $actor,string $version): string {
        $operation=$input['operation']??null;$id=$input['idempotency_key']??null;
        if(!in_array($operation,['update','restore'],true)||!is_string($id)||!preg_match('/^[a-f0-9]{32,64}$/D',$id))throw new \HorusConnectError(400,'INVALID_MAINTENANCE_REQUEST');
        $target=$operation==='update'?'release_id':'checkpoint_id';$value=$input[$target]??null;
        if(!is_string($value)||!preg_match($operation==='update'?'/^[a-f0-9]{64}$/D':'/^[a-f0-9]{32}$/D',$value))throw new \HorusConnectError(400,'INVALID_MAINTENANCE_REQUEST');
        $password=$input['account_password']??null;
        if(!is_string($password))throw new \HorusConnectError(400,'CONFIRM_PASSWORD_REQUIRED');
        return (new \Horus\Lifecycle\ClientQueue($this->state))->send('maintenance',['operation'=>$operation,$target=>$value,'idempotency_key'=>$id],$actor,$version,$password);
    }
}
