<?php
declare(strict_types=1);
namespace XcVm\Domain\Activation;
use XcVm\Domain\Server\ProxyKey;

/** Existing HMAC framing with independent activation-only keys and a closed purpose. */
final class ActivationRelayProtocol {
    public const PATH='/horus-activation/v1/relay';
    public const MAX_BODY=65536;
    public const MAX_RESPONSE=4194304;
    public static function authenticate(ActivationProfiles $profiles,array $server,string $body,int $nowMs): array {
        if(($server['REQUEST_METHOD']??'')!=='POST'||strlen($body)>self::MAX_BODY||strtolower(trim(explode(';',(string)($server['CONTENT_TYPE']??''))[0]))!=='application/json')throw new \RuntimeException('INVALID_ACTIVATION_ENVELOPE');
        $r=json_decode($body,true,24,JSON_THROW_ON_ERROR);if(!is_array($r)||($r['schema']??0)!==1||($r['purpose']??'')!=='activation-relay-v1'||!in_array($r['operation']??'',['relay','sync','ack'],true)||!is_int($r['node_id']??null)||$r['node_id']<1||!is_int($r['generation']??null)||$r['generation']<1||(string)($server['HTTP_X_HORUS_ACTIVATION_NODE']??'')!==(string)$r['node_id'])throw new \RuntimeException('INVALID_ACTIVATION_ENVELOPE');
        $key=$profiles->key($r['node_id'],$r['generation']);$verified=$key===null?null:ProxyKey::verifyRequest($key,$r['node_id'],(string)($server['HTTP_X_HORUS_ACTIVATION_AUTH']??''),$body,$nowMs);if(!$verified)throw new \RuntimeException('ACTIVATION_SIGNATURE_REQUIRED');
        return ['request'=>$r,'key'=>$key,'verified'=>$verified];
    }
    public static function serve(ActivationProfiles $profiles,array $server,string $body,int $nowMs,callable $claim,callable $dispatch): array {
        try{$auth=self::authenticate($profiles,$server,$body,$nowMs);}catch(\Throwable){return [403,'{"error":"ACTIVATION_AUTH_DENIED"}'];}
        $r=$auth['request'];$v=$auth['verified'];if(!$claim('activation-'.$r['node_id'],hex2bin($v['nonce']),$v['ts']))return [409,'{"error":"ACTIVATION_REPLAY_OR_STATE_UNAVAILABLE"}'];
        $id=$r['node_id'];$node=$profiles->get($id);$operation=$r['operation'];
        try {
            if(in_array($operation,['sync','ack'],true)) {
                if(isset($r['report']))$profiles->acknowledge($id,$r['report']);
                $result=['schema'=>1,'purpose'=>'activation-relay-v1','operation'=>$operation,'config'=>$profiles->wire($id)];
            } else {
                if(!$node['enabled']||!is_string($r['revision']??null)||!hash_equals($node['revision'],$r['revision']))throw new \RuntimeException('ACTIVATION_REVISION_UNAVAILABLE');
                foreach(['route_id','host','path','method','client_ip','user_agent','content_type','query','body_base64'] as $field)if(!is_string($r[$field]??null))throw new \RuntimeException('INVALID_ACTIVATION_REQUEST');
                if(!array_key_exists('protocol',$r))$r['protocol']='https'; // Old signed HTTPS-only agents cannot opt into a cleartext listener.
                if(!is_int($r['port']??null)||!in_array($r['protocol'],['http','https'],true)||!filter_var($r['client_ip'],FILTER_VALIDATE_IP)||strlen($r['user_agent'])>512||preg_match('/[\x00-\x1f\x7f]/',$r['user_agent'])||strlen($r['content_type'])>128||strlen($r['query'])>16384||!in_array($r['method'],['GET','POST'],true))throw new \RuntimeException('INVALID_ACTIVATION_REQUEST');
                $matched=$profiles->match($r['host'],$r['port'],$r['path'],$id,$r['protocol']);if(!$matched||!$matched['route']['enabled']||$matched['route']['id']!==$r['route_id'])throw new \RuntimeException('ACTIVATION_ROUTE_UNAVAILABLE');
                $raw=base64_decode($r['body_base64'],true);if($raw===false||base64_encode($raw)!==$r['body_base64']||strlen($raw)>32768)throw new \RuntimeException('INVALID_ACTIVATION_REQUEST');
                $response=$dispatch($matched,$r,$raw);if(strlen($response['body'])>self::MAX_RESPONSE)throw new \RuntimeException('ACTIVATION_RESPONSE_TOO_LARGE');
                $result=['schema'=>1,'purpose'=>'activation-relay-v1','operation'=>'relay','status'=>$response['status'],'content_type'=>$response['headers']['Content-Type'],'headers'=>['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff'],'body_base64'=>base64_encode($response['body'])];
            }
        }catch(\Throwable $e){$result=['schema'=>1,'purpose'=>'activation-relay-v1','operation'=>$operation,'status'=>503,'content_type'=>'application/json','headers'=>['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff'],'body_base64'=>base64_encode('{"status":"ERROR","error_code":"ACTIVATION_UNAVAILABLE"}')];}
        return [200,ProxyKey::answer($auth['key'],$id,$v['nonce'],$result)];
    }
}
