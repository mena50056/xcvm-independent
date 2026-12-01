<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Common.php';

final class Queue {
    public function __construct(private string $state) {}
    private function clientKey(): string {
        $file=$this->state.'/reply.key';$lock=fopen($file.'.lock','c');chmod($file.'.lock',0600);flock($lock,LOCK_EX);
        try{if(!is_file($file)){$f=fopen($file,'x');chmod($file,0600);$key=sodium_crypto_box_keypair();fwrite($f,$key);fflush($f);fsync($f);fclose($f);}if(is_link($file)||(fileperms($file)&0077)!==0||strlen($key=(string)file_get_contents($file))!==SODIUM_CRYPTO_BOX_KEYPAIRBYTES)throw new \RuntimeException('PRIVATE_STATE_REQUIRED');return $key;}
        finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public function send(string $id,string $operation,array $data,array $actor): string {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \HorusConnectError(400,'INVALID_REQUEST');if(!in_array($operation,['create','renew','period','suspend','activate','reset','customer','ack','retry','monitor_policy','monitor_ack'],true))throw new \HorusConnectError(400,'INVALID_OPERATION');
        $config=Common::read($this->state.'/control.json',8192);$key=base64_decode($config['worker_public'],true);if($key===false||strlen($key)!==32)throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $request=['id'=>$id,'operation'=>$operation,'data'=>$data,'actor'=>$actor['username'],'version'=>$actor['version'],'result_key'=>base64_encode(sodium_crypto_box_publickey($this->clientKey())),'at'=>time()];$raw=\HorusConnectProtocol::json($request);if(strlen($raw)>32768)throw new \HorusConnectError(413,'REQUEST_TOO_LARGE');
        $sealed=sodium_crypto_box_seal($raw,$key);Common::write($this->state.'/request-'.$id.'.json',['sealed'=>base64_encode($sealed),'mac'=>hash_hmac('sha256',$sealed,$config['request_key'])]);return $id;
    }
    public function snapshot(): array {$s=is_file($this->state.'/snapshot.json')?Common::read($this->state.'/snapshot.json'):['panels'=>[],'audit'=>[],'jobs'=>[],'worker_ready'=>false];if(is_file($this->state.'/heartbeat.json'))$s+=Common::read($this->state.'/heartbeat.json',8192);return $s;}
    public function operations(): array {return is_file($this->state.'/operations.json')?Common::read($this->state.'/operations.json',524288):['ready'=>false];}
    public function clients(string $ids): array {
        if(strlen($ids)>1250)throw new \HorusConnectError(400,'INVALID_PANEL_ID');$requested=array_values(array_unique(explode(',',$ids)));if(count($requested)>50)throw new \HorusConnectError(400,'INVALID_PANEL_ID');foreach($requested as $id)if(!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$id))throw new \HorusConnectError(400,'INVALID_PANEL_ID');
        $known=$this->operations()['panel_flags']??[];foreach($requested as $id)if(!isset($known[$id])){$known=array_fill_keys(array_column($this->snapshot()['panels'],'id'),true);break;}$out=[];
        foreach($requested as $id){if(!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$id))throw new \HorusConnectError(400,'INVALID_PANEL_ID');if(!isset($known[$id]))throw new \HorusConnectError(404,'PANEL_NOT_FOUND');$file=$this->state.'/operations-'.$id.'.json';$out[]=is_file($file)?Common::read($file,65536):['id'=>$id,'pending'=>true];}return ['clients'=>$out];
    }
    public function result(string $id): array {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \HorusConnectError(400,'INVALID_REQUEST');$path=$this->state.'/result-'.$id.'.json';if(!is_file($path))return ['id'=>$id,'state'=>'queued','phase'=>'queued'];$job=Common::read($path,65536);
        if(isset($job['credentials_sealed'])){$sealed=base64_decode($job['credentials_sealed'],true);unset($job['credentials_sealed']);$raw=$sealed===false?false:sodium_crypto_box_seal_open($sealed,$this->clientKey());if($raw===false)throw new \RuntimeException('RESULT_KEY_MISMATCH');$job['credentials']=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}return $job;
    }
}
