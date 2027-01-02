<?php
declare(strict_types=1);
namespace XcVm\Domain\Activation;

use XcVm\Core\Auth\BruteforceGuard;
use XcVm\Core\Config\{DomainResolver,Maintenance};
use XcVm\Domain\Line\{NativeTrendActivation,NativeTrendEndpoint};
use XcVm\Domain\Migration\{LegacyMasterRequest,MasterActivationRuntime,MasterCodeActivation,MasterLegacyEndpoint,MasterLegacySelector};
use XcVm\Public\Controllers\Api\PlayerApiController;

/** One trusted route chooses exactly one engine before any activation write. */
final class ActivationDispatcher {
    public function __construct(private ActivationProfiles $profiles,private object $db) {}
    private static function response(int $status,string $body,string $type='application/json; charset=utf-8'): array {return ['status'=>$status,'headers'=>['Content-Type'=>$type,'Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff'],'body'=>$body];}
    public static function flatForm(string $body): array {
        $data=[];foreach(explode('&',$body) as $pair){if($pair==='')continue;[$field,$value]=array_pad(explode('=',$pair,2),2,'');$field=urldecode($field);$value=urldecode($value);if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D',$field)||array_key_exists($field,$data)||strlen($value)>100||preg_match('/[\x00-\x1f\x7f]/',$value))throw new \RuntimeException('AMBIGUOUS_CLIENT_FORM');$data[$field]=$value;if(count($data)>16)throw new \RuntimeException('INVALID_CLIENT_FIELD');}return $data;
    }
    public static function nativeData(array $query,string $contentType,string $body): array {
        if(strlen($body)>16384)throw new \RuntimeException('REQUEST_TOO_LARGE');$input=[];$type=strtolower(trim(explode(';',$contentType)[0]));
        if($type==='application/json'){$input=json_decode($body,true,16,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input))throw new \RuntimeException('INVALID_JSON');preg_match_all('~"(?:[^"\\\\]|\\\\.)*"~s',$body,$tokens);if(count($tokens[0])!==count($input)*2)throw new \RuntimeException('AMBIGUOUS_CLIENT_JSON');}
        elseif($type==='application/x-www-form-urlencoded')$input=self::flatForm($body);else throw new \RuntimeException('JSON_OR_FORM_REQUIRED');
        foreach($input as $field=>$value)if(array_key_exists($field,$query)&&$query[$field]!==$value)throw new \RuntimeException('AMBIGUOUS_CLIENT_INPUT');
        $data=array_merge($query,$input);if(array_diff(array_keys($data),['action','code','activation_code','pin','c','mac','mac_address','device_id','device']))throw new \RuntimeException('CLIENT_ACTION_ONLY');
        foreach($data as $value)if(!is_string($value)||strlen($value)>100||preg_match('/[\x00-\x1f\x7f]/',$value))throw new \RuntimeException('INVALID_CLIENT_FIELD');
        foreach([['code','activation_code','pin','c'],['mac','mac_address'],['device_id','device']] as $aliases){$values=[];foreach($aliases as $field)if(array_key_exists($field,$data))$values[]=$data[$field];if(count(array_unique($values,SORT_STRING))>1)throw new \RuntimeException('AMBIGUOUS_CLIENT_INPUT');}
        if(isset($data['action'])&&!in_array($data['action'],['auth','check'],true))throw new \RuntimeException('CLIENT_ACTION_ONLY');return $data;
    }
    public function execute(array $matched,array $request,string $body): array {
        global $rSettings;$n=$this->profiles->get($matched['node']['id']);$route=null;
        if(!$n['enabled']||$n['revision']!==$matched['node']['revision'])return self::response(503,'{"status":"ERROR","error_code":"ACTIVATION_UNAVAILABLE"}');
        foreach($n['routes'] as $candidate)if($candidate['id']===$matched['route']['id'])$route=$candidate;
        if(!$route||!$route['enabled'])return self::response(403,'{"status":"ERROR","error_code":"ACTIVATION_DISABLED"}');
        if(($request['protocol']??'https')!==($route['protocol']??'https'))return self::response(403,'{"status":"ERROR","error_code":"ACTIVATION_PROTOCOL_MISMATCH"}');
        if(Maintenance::active(is_array($rSettings)?$rSettings:[]))return self::response(503,'{"status":"ERROR","error_code":"MAINTENANCE"}');
        if(!empty($request['credential_headers']))return self::response(403,'{"status":"ERROR","error_code":"CLIENT_ACTION_ONLY"}');
        $scope=new ActivationScope($this->db->dbh,$route);$old=$_SERVER;$query=[];parse_str($request['query']??'',$query);
        // Only authenticated relay assertions or the local transport producer reach here.
        $_SERVER['REMOTE_ADDR']=$request['client_ip'];$_SERVER['HTTP_USER_AGENT']=$request['user_agent'];unset($_SERVER['HTTP_X_FORWARDED_FOR'],$_SERVER['HTTP_X_REAL_IP'],$_SERVER['HTTP_AUTHORIZATION'],$_SERVER['HTTP_X_API_KEY']);
        try {
            $base=DomainResolver::resolve(defined('SERVER_ID')?(int)SERVER_ID:1);
            if($route['backend']==='native_rest') {
                if(($request['method']??'')!=='POST')return self::response(405,'{"status":"ERROR","error_code":"METHOD_NOT_ALLOWED"}');
                if(strlen($body)>16384)return self::response(413,'{"status":"ERROR","error_code":"REQUEST_TOO_LARGE"}');
                $query=self::flatForm($request['query']??'');
                $data=self::nativeData($query,$request['content_type'],$body);$answer=NativeClientEngine::run($data,$scope,$base);
                if($answer['deny']){if(($data['action']??'auth')!=='check')BruteforceGuard::checkBruteforce($request['client_ip'],null,(string)($data['code']??$data['activation_code']??$data['pin']??$data['c']??''));BruteforceGuard::checkFlood($request['client_ip']);}
                return self::response($answer['status'],json_encode($answer['payload'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
            }
            if(strlen($body)>32768||!in_array($request['method'],['GET','POST'],true))return self::response(400,'{"status":"ERROR","error_code":"INVALID_REQUEST"}');
            $form=[];if(strtolower(trim(explode(';',$request['content_type'])[0]))==='application/x-www-form-urlencoded')parse_str($body,$form);
            $config=$route['backend']==='imported_trend_v1'?MasterActivationRuntime::configuration():null;
            $responseProfile=$config!==null&&$scope->context()===$config['context_id']?($config['response_profile']??'main_v1'):'main_v1';
            if($responseProfile==='trend_local_v1'&&LegacyMasterRequest::missingEnvelope($query,$form,$request['content_type'],$body))return self::response(200,'{"error":"Invalid JSON format"}');
            $payload=LegacyMasterRequest::payload($query,$form,$request['content_type'],$body);$key=$this->profiles->wireKey($route);if($key===null)throw new \RuntimeException('ACTIVATION_KEY_UNAVAILABLE');
            if($route['backend']==='native_trend_v1')$endpoint=new NativeTrendEndpoint(new NativeTrendActivation($this->db,$scope->groups()),$key,static fn(array $line,string $action,array $params):array=>(new PlayerApiController())->forNativeTrend($line,$action,$params,$scope),$base);
            else {$selector=new MasterLegacySelector($this->db->dbh,$scope->pools());$endpoint=new MasterLegacyEndpoint(new MasterCodeActivation($this->db->dbh,$scope->pools()),$scope->context(),$key,static fn(array $line,string $action,array $params,string $profile='main_v1'):array=>(new PlayerApiController())->forMasterCompatibility($line,$action,$params,$scope,$profile),$base,static fn(string $context,string $code,array $device):?string=>$selector->resolve($context,$code,$device),$responseProfile);}
            $wire=$endpoint->handle($payload,time());if(!$endpoint->wasAuthorized())BruteforceGuard::checkFlood($request['client_ip']);return self::response(200,$wire,'application/octet-stream');
        }catch(\Throwable){return self::response(400,'{"status":"ERROR","error_code":"INVALID_ACTIVATION_REQUEST"}');}
        finally{$_SERVER=$old;}
    }
}
