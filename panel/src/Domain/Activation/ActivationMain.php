<?php
declare(strict_types=1);
namespace XcVm\Domain\Activation;
use XcVm\Domain\Server\ProxyKey;

/** MAIN HTTP adapter. Unknown custom routes never replace existing application routes. */
final class ActivationMain {
    private static function local(): ActivationProfiles {return new ActivationProfiles(null,CONFIG_PATH.'horus_activation');}
    private static function probeMessage(array $matched): string {return 'activation-probe-v2|'.($matched['route']['protocol']??'https').'|'.$matched['route']['id'].'|'.$matched['node']['revision'].'|'.$matched['route']['host'].'|'.$matched['route']['port'].'|'.$matched['route']['path'];}
    public static function tryHandle(array $server,string|callable $rawBody): ?array {
        $authority=(string)($server['HTTP_HOST']??'');$parsed=parse_url('https://'.$authority);if(!is_array($parsed)||empty($parsed['host'])||isset($parsed['user'])||isset($parsed['pass'])||isset($parsed['query'])||isset($parsed['fragment'])||!in_array($parsed['path']??'',['','/'],true))return null;
        try{$host=ActivationProfiles::host(trim($parsed['host'],'[]'));}catch(\Throwable){return null;}
        $protocol=$server['HORUS_ACTIVATION_PUBLIC_SCHEME']??((!empty($server['HTTPS'])&&$server['HTTPS']!=='off')?'https':'http');
        $port=(int)($server['HORUS_ACTIVATION_PUBLIC_PORT']??$server['SERVER_PORT']??0);$path=(string)parse_url($server['REQUEST_URI']??'',PHP_URL_PATH);$matched=self::local()->match($host,$port,$path,null,null);if(!$matched)return null;
        if($protocol!==$matched['route']['protocol'])return ['status'=>403,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store'],'body'=>'{"error":"ACTIVATION_PROTOCOL_MISMATCH"}'];
        if(is_callable($rawBody))$rawBody=$rawBody();if(!is_string($rawBody)||strlen($rawBody)>32768)return ['status'=>413,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store'],'body'=>'{"error":"REQUEST_TOO_LARGE"}'];
        $probe=null;$probeKey=null;
        if(isset($server['HTTP_X_HORUS_ACTIVATION_PROBE'])){
            $probeKey=self::local()->key($matched['node']['id'],$matched['node']['generation']);
            $probe=$probeKey===null?null:ProxyKey::verifyRequest($probeKey,$matched['node']['id'],(string)$server['HTTP_X_HORUS_ACTIVATION_PROBE'],self::probeMessage($matched),(int)round(microtime(true)*1000));
            if($probe===null)return ['status'=>403,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store'],'body'=>'{"error":"PROBE_AUTH_DENIED"}'];
        }
        $old=$_SERVER;
        try {$_SERVER=$server;$_SERVER['HTTP_HOST']=$matched['node']['server_ip'];\XcVm\Infrastructure\Bootstrap\WebApiBootstrap::init('active_code');$profiles=ActivationProfiles::app();
            if($probe!==null){if(!\XcVm\Domain\Cluster\NonceStore::claim('activation-probe-'.$matched['node']['id'],hex2bin($probe['nonce']),$probe['ts']))return ['status'=>409,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store'],'body'=>'{"error":"PROBE_REPLAY_DENIED"}'];return ['status'=>200,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store'],'body'=>ProxyKey::answer($probeKey,$matched['node']['id'],$probe['nonce'],['purpose'=>'activation-probe-v2','protocol'=>$protocol,'route_id'=>$matched['route']['id'],'revision'=>$matched['node']['revision']])];}
            $request=['protocol'=>$protocol,'method'=>$server['REQUEST_METHOD']??'GET','client_ip'=>$server['REMOTE_ADDR']??'','user_agent'=>$server['HTTP_USER_AGENT']??'','content_type'=>$server['CONTENT_TYPE']??'','query'=>$server['QUERY_STRING']??'','credential_headers'=>!empty($server['HTTP_AUTHORIZATION'])||!empty($server['REDIRECT_HTTP_AUTHORIZATION'])||!empty($server['HTTP_X_API_KEY'])];
            return (new ActivationDispatcher($profiles,$GLOBALS['db']))->execute($matched,$request,$rawBody);
        }finally{$_SERVER=$old;}
    }
    public static function serveRelay(array $server,string $body): array {
        $scheme=$server['HORUS_ACTIVATION_PUBLIC_SCHEME']??((!empty($server['HTTPS'])&&$server['HTTPS']!=='off')?'https':'http');
        if($scheme!=='https')return ['status'=>403,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store'],'body'=>'{"error":"HTTPS_REQUIRED"}'];
        $old=$_SERVER;
        try {
            $auth=ActivationRelayProtocol::authenticate(self::local(),$server,$body,(int)round(microtime(true)*1000));$r=$auth['request'];$_SERVER=$server;
            if($r['operation']==='relay'&&filter_var($r['client_ip']??'',FILTER_VALIDATE_IP)){$_SERVER['REMOTE_ADDR']=$r['client_ip'];unset($_SERVER['HTTP_X_FORWARDED_FOR'],$_SERVER['HTTP_X_REAL_IP']);}
            \XcVm\Infrastructure\Bootstrap\WebApiBootstrap::init('active_code');$profiles=ActivationProfiles::app();
            [$status,$answer]=ActivationRelayProtocol::serve($profiles,$server,$body,(int)round(microtime(true)*1000),static fn($node,$nonce,$stamp)=>\XcVm\Domain\Cluster\NonceStore::claim($node,$nonce,$stamp),static fn($matched,$request,$raw)=>(new ActivationDispatcher($profiles,$GLOBALS['db']))->execute($matched,$request,$raw));
            return ['status'=>$status,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff'],'body'=>$answer];
        }catch(\Throwable){return ['status'=>403,'headers'=>['Content-Type'=>'application/json','Cache-Control'=>'no-store'],'body'=>'{"error":"ACTIVATION_AUTH_DENIED"}'];}
        finally{$_SERVER=$old;}
    }
    /** A signed no-code readiness probe. It never invokes a client activation action. */
    private static function probeRoute(array $node,array $route,string $key,float $deadline): void {
        $remaining=$deadline-microtime(true);if($remaining<=0)throw new \RuntimeException('LOCAL_PROBE_TIMEOUT');
        $protocol=$route['protocol']??'https';$secure=$protocol==='https';
        $context=stream_context_create($secure?['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$route['host'],'SNI_enabled'=>true,'disable_compression'=>true]]:[]);
        $address=(str_contains($node['server_ip'],':')?'['.$node['server_ip'].']':$node['server_ip']).':'.$route['port'];
        $socket=@stream_socket_client(($secure?'tls':'tcp').'://'.$address,$errno,$message,min(2,$remaining),STREAM_CLIENT_CONNECT,$context);if(!$socket)throw new \RuntimeException($secure?'LOCAL_TLS_UNAVAILABLE':'LOCAL_HTTP_UNAVAILABLE');
        try {
            $remaining=min(2,$deadline-microtime(true));if($remaining<=0)throw new \RuntimeException('LOCAL_PROBE_TIMEOUT');stream_set_timeout($socket,(int)$remaining,(int)(($remaining-(int)$remaining)*1000000));
            $id=$node['id'];$nonce=bin2hex(random_bytes(16));$stamp=(int)round(microtime(true)*1000);$matched=['node'=>$node,'route'=>$route];$signature=ProxyKey::requestAuth($key,$id,$stamp,$nonce,self::probeMessage($matched));$host=str_contains($route['host'],':')?'['.$route['host'].']':$route['host'];
            $request='POST '.$route['path']." HTTP/1.0\r\nHost: ".$host.':'.$route['port']."\r\nContent-Type: application/json\r\nContent-Length: 0\r\nConnection: close\r\nAccept-Encoding: identity\r\nX-Horus-Activation-Probe: ".$signature."\r\n\r\n";
            if(fwrite($socket,$request)!==strlen($request))throw new \RuntimeException('LOCAL_PROBE_WRITE_FAILED');$raw=stream_get_contents($socket,16385);if(!is_string($raw)||strlen($raw)>16384||!preg_match('~^HTTP/1\.[01] 200 ~',$raw))throw new \RuntimeException('LOCAL_ROUTE_UNAVAILABLE');$parts=explode("\r\n\r\n",$raw,2);$answer=json_decode($parts[1]??'',true,16,JSON_THROW_ON_ERROR);
            if(!is_string($answer['payload']??null)||!is_string($answer['mac']??null)||!hash_equals(ProxyKey::responseMac($key,$id,$nonce,$answer['payload']),$answer['mac']))throw new \RuntimeException('LOCAL_PROBE_SIGNATURE_INVALID');$payload=json_decode($answer['payload'],true,8,JSON_THROW_ON_ERROR);if(($payload['purpose']??'')!=='activation-probe-v2'||($payload['protocol']??'')!==$protocol||($payload['route_id']??'')!==$route['id']||($payload['revision']??'')!==$node['revision'])throw new \RuntimeException('LOCAL_PROBE_REVISION_INVALID');
        }finally{fclose($socket);}
    }
    public static function applyLocal(int $id): array {
        $profiles=ActivationProfiles::app();$node=$profiles->get($id);if($node['target_role']!=='main')throw new \RuntimeException('MAIN_TARGET_REQUIRED');
        $enrollment=$profiles->enrollment($id,['main_url'=>'https://'.(str_contains($node['server_ip'],':')?'['.$node['server_ip'].']':$node['server_ip'])]);$key=hex2bin($enrollment['key']);$error='';$deadline=microtime(true)+15;
        try {
            if(!$node['routes'])throw new \RuntimeException('NO_ACTIVATION_ROUTES');
            foreach($node['routes'] as $route){
                while(true){try{self::probeRoute($node,$route,$key,$deadline);break;}catch(\RuntimeException $probeError){if(!in_array($probeError->getMessage(),['LOCAL_ROUTE_UNAVAILABLE','LOCAL_HTTP_UNAVAILABLE'],true)||microtime(true)+0.2>=$deadline)throw $probeError;usleep(200000);}}
            }
        }catch(\Throwable $e){$error=preg_match('/^[A-Z0-9_]+$/D',$e->getMessage())?$e->getMessage():'LOCAL_PROBE_FAILED';}
        $profiles->acknowledge($id,['revision'=>$node['revision'],'config_version'=>$node['config_version'],'ready'=>$error==='','error'=>$error]);return $profiles->diagnose($id);
    }
}
