<?php
declare(strict_types=1);
namespace Horus\Ui\Frontend;
require_once dirname(__DIR__,2).'/runtime/ui-shared/Wire.php';
use Horus\Ui\Wire;
final class AuthenticationExpired extends \RuntimeException {}

/** One TLS connection per GUI request, never a transparent write retry. */
final class Transport {
    private $socket=null;
    private bool $failed=false;
    public function __construct(private array $config,private string $client,private string $session,private ?\Closure $context=null,private array $limits=[]) {}
    public function connect(): void {
        if($this->socket!==null)return;if($this->failed)throw new \RuntimeException('MAIN_LINK_LOST_CHECK_STATE');
        $url=parse_url($this->config['main_url']??'');$host=$url['host']??'';$port=$url['port']??443;
        if(($url['scheme']??'')!=='https'||!$host||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment'])||!in_array($url['path']??'',['','/'],true))throw new \InvalidArgumentException('HTTPS_MAIN_ORIGIN_REQUIRED');
        $ssl=['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host,'SNI_enabled'=>true,'disable_compression'=>true];
        if(!empty($this->config['ca_file'])){
            $ssl['cafile']=$this->config['ca_file'];
            // A cached public leaf/intermediate chain does not contain its root.
            // Retain system trust alongside private CA trust with full identity checks.
            $locations=openssl_get_cert_locations();$capath=(string)ini_get('openssl.capath');
            if($capath==='')$capath=(string)($locations['default_cert_dir']??'');
            if($capath!=='')$ssl['capath']=$capath;
        }
        $context=stream_context_create(['ssl'=>$ssl]);$address=(str_contains($host,':')?'['.$host.']':$host).':'.$port;
        $socket=@stream_socket_client('tls://'.$address,$error,$message,max(1,min(5,(int)($this->limits['connect_seconds']??5))),STREAM_CLIENT_CONNECT,$context);
        if(!$socket){$this->failed=true;throw new \RuntimeException('MAIN_TLS_LINK_UNAVAILABLE');}
        stream_set_timeout($socket,max(1,min(300,(int)($this->limits['read_seconds']??300))));$stamp=(string)time();$nonce=bin2hex(random_bytes(16));$key=$this->config['key_id']??'';$origin=$this->config['origin']??'';
        if(!preg_match('/^[a-f0-9]{24}$/D',$key)||!preg_match('/^[a-f0-9]{64}$/D',$this->config['secret']??'')||!preg_match('/^[a-f0-9]{64}$/D',$this->session)||!filter_var($this->client,FILTER_VALIDATE_IP)||!preg_match('~^https://[^/\x00-\x20]+$~D',$origin))throw new \InvalidArgumentException('PRIVATE_RUNTIME_IDENTITY_REQUIRED');
        $signature=Wire::signature($this->config['secret'],$key,$stamp,$nonce,$this->client,$this->session,$origin);
        $headers=['GET '.Wire::PATH.' HTTP/1.1','Host: '.$host.($port!==443?':'.$port:''),'Connection: Upgrade','Upgrade: '.Wire::UPGRADE,'X-Horus-Key: '.$key,'X-Horus-Time: '.$stamp,'X-Horus-Nonce: '.$nonce,'X-Horus-Client: '.$this->client,'X-Horus-Session: '.$this->session,'X-Horus-Origin: '.$origin,'X-Horus-Signature: '.$signature];
        try {
            Wire::bytes($socket,implode("\r\n",$headers)."\r\n\r\n");$line=fgets($socket,512);if(!is_string($line)||!preg_match('~^HTTP/1\.[01] 101 ~',$line))throw new \RuntimeException('MAIN_RUNTIME_LINK_DENIED');
            $response=[];$bytes=0;while(($line=fgets($socket,1024))!==false){$bytes+=strlen($line);if($bytes>8192)throw new \RuntimeException('MAIN_RUNTIME_HEADERS');if($line==="\r\n")break;$pair=explode(':',trim($line),2);if(count($pair)===2)$response[strtolower($pair[0])]=trim($pair[1]);}
            if(strtolower($response['upgrade']??'')!==Wire::UPGRADE||strtolower($response['connection']??'')!=='upgrade')throw new \RuntimeException('MAIN_RUNTIME_UPGRADE_INVALID');
            $this->socket=$socket;
        }catch(\Throwable $error){fclose($socket);$this->failed=true;throw $error;}
    }
    public function call(string $operation,array $params=[],?\Closure $encodeObject=null,?\Closure $decodeObject=null): mixed {
        $this->connect();$id=bin2hex(random_bytes(16));
        try {
            Wire::write($this->socket,['id'=>$id,'operation'=>$operation,'params'=>Wire::value($params,$encodeObject),'context'=>Wire::value($this->context?->__invoke()??[],$encodeObject)]);
            $reply=Wire::read($this->socket,max(1024,min(Wire::MAX_FRAME,(int)($this->limits['frame_bytes']??Wire::MAX_FRAME))));if(!$reply||($reply['id']??null)!==$id||!is_bool($reply['ok']??null))throw new \RuntimeException('MAIN_RUNTIME_RESPONSE_INVALID');
        }catch(\Throwable $e){$timedOut=isset($this->limits['read_seconds'])&&is_resource($this->socket)&&!empty(stream_get_meta_data($this->socket)['timed_out']);$this->failed=true;if(is_resource($this->socket))fclose($this->socket);$this->socket=null;throw new \RuntimeException($timedOut?'MAIN_RUNTIME_TIMEOUT':'MAIN_LINK_LOST_CHECK_STATE_BEFORE_RETRY',0,$e);}
        if(!$reply['ok']){
            if(($reply['error']['message']??'')==='ADMIN_SESSION_REVOKED')throw new AuthenticationExpired('ADMIN_SESSION_REVOKED');
            if(($reply['error']['type']??'')==='pdo'){if(!class_exists(DatabaseFailure::class))throw new \RuntimeException('MAIN_BACKEND_DATA_UNAVAILABLE');throw new DatabaseFailure($reply['error']['message']??'Database operation failed',(string)($reply['error']['state']??'HY000'),$reply['error']['info']??[]);}
            if(($reply['error']['type']??'')==='redis'){if(!class_exists(\RedisException::class))throw new \RuntimeException('MAIN_BACKEND_DATA_UNAVAILABLE');throw new \RedisException((string)($reply['error']['message']??'Redis operation failed'));}
            throw new \RuntimeException((string)($reply['error']['message']??'MAIN_RUNTIME_OPERATION_FAILED'));
        }
        return Wire::native($reply['value']??null,$decodeObject);
    }
    public function close(): void {if(is_resource($this->socket))fclose($this->socket);$this->socket=null;$this->failed=true;}
    public function __destruct(){$this->close();}
}
