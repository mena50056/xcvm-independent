<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Api;

use XcVm\Core\Auth\BruteforceGuard;
use XcVm\Core\Config\DomainResolver;
use XcVm\Core\Config\Maintenance;
use XcVm\Domain\Migration\{MasterActivationRuntime,MasterLegacyEndpoint,MasterLegacySelector};

/** Legacy wire endpoint, disabled until its server-owned source context is configured. */
final class MasterActiveApiController extends BaseApiController {
    public function index(): void {
        global $db,$rSettings;
        header('Cache-Control: no-store');header('Content-Type: application/octet-stream');header('X-Content-Type-Options: nosniff');
        $config=MasterActivationRuntime::configuration();$service=is_object($db)?MasterActivationRuntime::service($db):null;
        if($config===null||$service===null){$this->deny=false;http_response_code(404);return;}
        if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','POST'],true)){http_response_code(405);return;}
        if(Maintenance::active(is_array($rSettings)?$rSettings:[])){http_response_code(503);return;}
        $payload=$_POST['json']??$_GET['json']??null;
        if(!is_string($payload)||strlen($payload)>21848||isset($_POST['json'],$_GET['json'])&&$_POST['json']!==$_GET['json']){http_response_code(400);return;}
        try {
            $base=DomainResolver::resolve(defined('SERVER_ID')?(int)SERVER_ID:1);
            $selector=new MasterLegacySelector($db->dbh);
            $endpoint=new MasterLegacyEndpoint($service,$config['context_id'],$config['wire_key'],static fn(array $line,string $action,array $params):array=>(new PlayerApiController())->forMasterCompatibility($line,$action,$params),$base,static fn(string $context,string $code,array $device):?string=>$selector->resolve($context,$code,$device));
            $answer=$endpoint->handle($payload,time());$this->deny=!$endpoint->wasAuthorized();echo $answer;
        }catch(\Throwable){http_response_code(503);}
    }
}
