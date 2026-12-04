<?php
declare(strict_types=1);
namespace Horus\Lifecycle;
require_once __DIR__.'/Types.php';
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';

/** The PHP pool can submit only its own encrypted requests; it executes no SSH. */
final class ClientQueue {
    private array $config;
    public function __construct(private string $state) {
        $this->config=\HorusConnectProtocol::load($state.'/control.json');
        if(!preg_match('/^[a-f0-9]{64}$/D',$this->config['request_key']??'')||strlen(base64_decode($this->config['worker_public']??'',true)?:'')!==32)throw new \RuntimeException('CONTROL_NOT_CONFIGURED');
    }
    public function send(string $operation,array $data,string $actor,string $version,?string $confirmationPassword=null): string {
        if(!in_array($operation,['prepare','confirm','cancel','ack','account_password','maintenance'],true))throw new \InvalidArgumentException('INVALID_CONTROL_OPERATION');
        if(in_array($operation,['account_password','maintenance','confirm'],true)&&$confirmationPassword===null)throw new \HorusConnectError(400,'CONFIRM_PASSWORD_REQUIRED');
        if($confirmationPassword!==null&&(strlen($confirmationPassword)<1||strlen($confirmationPassword)>1024||str_contains($confirmationPassword,"\0")))throw new \HorusConnectError(400,'CONFIRM_PASSWORD_REQUIRED');
        $keyfile=$this->state.'/control-client.key';
        $lock=fopen($this->state.'/control-client.lock','c');chmod($this->state.'/control-client.lock',0600);flock($lock,LOCK_EX);
        try{
            if(!is_file($keyfile)){
                $key=sodium_crypto_box_keypair();$handle=fopen($keyfile,'x');chmod($keyfile,0600);fwrite($handle,$key);fflush($handle);fsync($handle);fclose($handle);
            }
            if(is_link($keyfile)||(fileperms($keyfile)&0077)!==0||strlen($key=(string)file_get_contents($keyfile))!==SODIUM_CRYPTO_BOX_KEYPAIRBYTES)throw new \RuntimeException('CONTROL_CLIENT_KEY');
        }finally{flock($lock,LOCK_UN);fclose($lock);}
        $id=bin2hex(random_bytes(16));$request=['id'=>$id,'panel'=>$this->config['panel'],'actor'=>$actor,'version'=>$version,'operation'=>$operation,'data'=>$data,'at'=>time(),'result_key'=>base64_encode(sodium_crypto_box_publickey($key))];
        if($confirmationPassword!==null){
            $context=['protocol'=>'HORUS-CLIENT-CONFIRM-V1','id'=>$id,'panel'=>$request['panel'],'actor'=>$actor,'version'=>$version,'operation'=>$operation,'data_sha256'=>hash('sha256',\HorusConnectProtocol::json($data)),'at'=>$request['at'],'password'=>$confirmationPassword];
            $proof=\HorusConnectProtocol::json($context);$request['confirmation']=base64_encode(sodium_crypto_box_seal($proof,base64_decode($this->config['worker_public'],true)));
            sodium_memzero($proof);sodium_memzero($confirmationPassword);unset($context);
        }
        $body=\HorusConnectProtocol::json($request);if(strlen($body)>65536)throw new \HorusConnectError(413,'REQUEST_TOO_LARGE');$sealed=sodium_crypto_box_seal($body,base64_decode($this->config['worker_public'],true));
        \HorusConnectProtocol::write($this->state.'/control-request-'.$id.'.json',['sealed'=>base64_encode($sealed),'mac'=>hash_hmac('sha256',$sealed,$this->config['request_key'])]);
        return $id;
    }
    public function status(): array {
        $path=$this->state.'/control-status.json';$result=is_file($path)?\HorusConnectProtocol::load($path):['job'=>null,'ready'=>false];
        if(isset($result['credentials_sealed'])){
            $cipher=base64_decode($result['credentials_sealed'],true);$keyfile=$this->state.'/control-client.key';unset($result['credentials_sealed']);
            if($cipher!==false&&is_file($keyfile)&&!is_link($keyfile)){$plain=sodium_crypto_box_seal_open($cipher,(string)file_get_contents($keyfile));if($plain!==false)$result['credentials']=json_decode($plain,true,8,JSON_THROW_ON_ERROR);}
        }
        return $result;
    }
}
