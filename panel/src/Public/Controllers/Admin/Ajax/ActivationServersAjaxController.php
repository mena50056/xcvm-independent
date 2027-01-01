<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin\Ajax;
use XcVm\Core\Auth\Authorization;
use XcVm\Domain\Management\Jobs;
use XcVm\Public\Controllers\ActivationServersUi;
final class ActivationServersAjaxController extends BaseAjaxController {
    public function index(): never {
        header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');$this->requireXhr();
        if(!Authorization::isFullAdmin()||!Authorization::check('adv','servers')){http_response_code(403);$this->fail(['error'=>'ADMIN_REQUIRED']);}
        $op=$_POST['sub']??$_GET['sub']??'list';
        if(!is_string($op)||!in_array($op,['list','get','save','toggle','history','diagnose','apply_local','key','install_prepare','install_confirm','install_status','install_cancel','install_reconcile','install_reconcile_accept'],true)){http_response_code(400);$this->fail(['error'=>'INVALID_OPERATION']);}
        $reads=in_array($op,['list','get','history','diagnose','install_status'],true);
        if(!$reads&&!ActivationServersUi::mutationAllowed()){http_response_code(403);$this->fail(['error'=>'INVALID_CSRF']);}
        if($reads&&($_SERVER['REQUEST_METHOD']??'')!=='GET'){http_response_code(405);$this->fail(['error'=>'GET_REQUIRED']);}
        try {
            $source=$reads?$_GET:$_POST;$input=['operation'=>$op];
            foreach(['id','revision','enabled','job_id','token','ssh_port','root_username','root_password','expected_hostkey','tls_cert_file','tls_key_file','key_ref','wire_key'] as $key)if(array_key_exists($key,$source)){if(!is_string($source[$key]))throw new \InvalidArgumentException('INVALID_FIELD');$input[$key]=$source[$key];}
            if($op==='save'){$raw=$source['profile']??null;if(!is_string($raw)||strlen($raw)>131072)throw new \InvalidArgumentException('INVALID_PROFILE');$shape=json_decode($raw,false,32,JSON_THROW_ON_ERROR);if(!$shape instanceof \stdClass)throw new \InvalidArgumentException('INVALID_PROFILE');$input['profile']=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
            unset($_POST['wire_key'],$_REQUEST['wire_key'],$_POST['root_password'],$_REQUEST['root_password']);
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            $answer=Jobs::activation($input);unset($input['wire_key'],$input['root_password']);$this->ok($answer);
        }catch(\Throwable $e){unset($_POST['wire_key'],$_REQUEST['wire_key'],$_POST['root_password'],$_REQUEST['root_password']);$error=$e->getMessage();http_response_code(400);$this->fail(['error'=>preg_match('/^[A-Z][A-Z0-9_]{2,90}$/D',$error)?$error:'ACTIVATION_OPERATION_FAILED']);}
    }
}
