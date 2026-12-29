<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Api;

use XcVm\Core\Auth\BruteforceGuard;
use XcVm\Core\Config\DomainResolver;
use XcVm\Core\Config\Maintenance;
use XcVm\Domain\Line\{NativeTrendGateway,NativeTrendActivation,NativeTrendEndpoint};
use XcVm\Domain\Migration\{MasterActivationRuntime,MasterLegacyEndpoint,MasterLegacySelector,LegacyMasterRequest};

/** Server-selected imported or native Trend backend. Neither falls back to the other. */
final class MasterActiveApiController extends BaseApiController {
    public function index(): void {
        global $db,$rSettings;
        header('Cache-Control: no-store');header('Content-Type: application/octet-stream');header('X-Content-Type-Options: nosniff');
        if(!(($db->dbh??null) instanceof \PDO)){$this->deny=false;http_response_code(404);return;}
        $external=NativeTrendGateway::externalSelected();
        $config=$external?MasterActivationRuntime::configuration():(new NativeTrendGateway($db->dbh))->configuration();
        $service=$external?MasterActivationRuntime::service($db):null;
        if($config===null||($external&&$service===null)){$this->deny=false;http_response_code(404);return;}
        if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','POST'],true)){http_response_code(405);return;}
        if(Maintenance::active(is_array($rSettings)?$rSettings:[])){http_response_code(503);return;}
        if((int)($_SERVER['CONTENT_LENGTH']??0)>32768){http_response_code(400);return;}
        $input=fopen('php://input','rb');$body=is_resource($input)?stream_get_contents($input,32769):'';if(is_resource($input))fclose($input);
        try{$payload=LegacyMasterRequest::payload($_GET,$_POST,(string)($_SERVER['CONTENT_TYPE']??''),is_string($body)?$body:'');}catch(\Throwable){http_response_code(400);return;}
        try {
            $base=DomainResolver::resolve(defined('SERVER_ID')?(int)SERVER_ID:1);
            if($external){
                $selector=new MasterLegacySelector($db->dbh);
                $endpoint=new MasterLegacyEndpoint($service,$config['context_id'],$config['wire_key'],static fn(array $line,string $action,array $params):array=>(new PlayerApiController())->forMasterCompatibility($line,$action,$params),$base,static fn(string $context,string $code,array $device):?string=>$selector->resolve($context,$code,$device));
            }else{
                $endpoint=new NativeTrendEndpoint(new NativeTrendActivation($db),$config['wire_key'],static fn(array $line,string $action,array $params):array=>(new PlayerApiController())->forNativeTrend($line,$action,$params),$base);
            }
            $answer=$endpoint->handle($payload,time());$this->deny=!$endpoint->wasAuthorized();echo $answer;
        }catch(\Throwable){http_response_code(503);}
    }
}
