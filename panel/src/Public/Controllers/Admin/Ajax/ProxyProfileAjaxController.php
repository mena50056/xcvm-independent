<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin\Ajax;
use XcVm\Core\Auth\Authorization;
use XcVm\Core\Proxy\{ProxyProfiles,ProxyMonitor};

final class ProxyProfileAjaxController extends BaseAjaxController {
    public static function refresh(): void {
        ProxyProfiles::refreshRouting();
        \XcVm\Core\Events\EventDispatcher::dispatch(new \XcVm\Core\Events\Server\ServerSavedEvent([]));
    }
    public function index(): never {
        if(!defined('XCVM_INDEPENDENT_LAB'))$this->fail(['error'=>'UNSUPPORTED_RUNTIME']);
        $action=(string)($_GET['sub']??'status');
        $this->gateAny(in_array($action,['status','monitor','history'],true)?[['adv','servers'],['adv','edit_server'],['adv','add_server']]:[['adv','edit_server'],['adv','add_server']]);
        header('Cache-Control: no-store');
        try {
            $profiles=ProxyProfiles::app();$id=(int)($_GET['id']??$_POST['id']??0);$action=(string)($_GET['sub']??'status');
            if($action==='status'){$this->requireXhr();$this->ok(['status'=>$profiles->status($id)]);}
            if($action==='monitor') {
                $this->requireXhr();$monitor=new ProxyMonitor($profiles);$snapshots=[];
                foreach($id?[$profiles->row($id)]:$profiles->proxies() as $row){if(!$row)throw new \InvalidArgumentException('INVALID_PROXY');$snapshot=$monitor->snapshot((int)$row['id']);$live=\XcVm\Domain\Stream\ConnectionTracker::getLiveConnections((int)$row['id'],true);$snapshot['viewers']=$live===false?null:(int)$live;$snapshots[]=$snapshot;}
                $this->ok(['proxies'=>$snapshots]);
            }
            if($action==='history'){$this->requireXhr();$this->ok(['history'=>$profiles->history($id)]);}
            if($action==='install_status') {
                $this->requireXhr();
                if(!Authorization::isFullAdmin()){http_response_code(403);$this->fail(['error'=>'ADMIN_REQUIRED']);}
                if(!is_string($_GET['job_id']??null))throw new \InvalidArgumentException('INVALID_ARGUMENTS');
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                $this->ok($this->installation(['operation'=>'install_status','profile_id'=>$id,'job_id'=>(string)($_GET['job_id']??'')]));
            }
            if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new \InvalidArgumentException('POST_REQUIRED');
            $data=$action==='save'?json_decode(file_get_contents('php://input',false,null,0,131073),true,64,JSON_THROW_ON_ERROR):$_POST;
            if(!is_array($data)||!is_string($data['csrf']??null)||!isset($_SESSION['horus_proxy_csrf'])||!hash_equals($_SESSION['horus_proxy_csrf'],$data['csrf'])){http_response_code(403);$this->fail(['error'=>'INVALID_CSRF']);}
            $actor=['id'=>(int)($GLOBALS['rUserInfo']['id']??$_SESSION['uid']??0),'name'=>(string)($GLOBALS['rUserInfo']['username']??'Admin')];
            if(in_array($action,['install_prepare','install_confirm','install_cancel'],true)) {
                $this->requireXhr();
                if(!Authorization::isFullAdmin()){http_response_code(403);$this->fail(['error'=>'ADMIN_REQUIRED']);}
                foreach($action==='install_prepare'?['revision','ssh_port','root_username','root_password','expected_hostkey','tls_mode','fresh']:['job_id','token'] as $field)if(isset($data[$field])&&!is_string($data[$field]))throw new \InvalidArgumentException('INVALID_ARGUMENTS');
                $input=$action==='install_prepare'
                    ? ['operation'=>'proxy_install_begin','profile_id'=>$id,'revision'=>(string)($data['revision']??''),
                       'ssh_port'=>(string)($data['ssh_port']??''),'root_username'=>(string)($data['root_username']??''),
                       'root_password'=>(string)($data['root_password']??''),'expected_hostkey'=>(string)($data['expected_hostkey']??''),
                       'tls_mode'=>(string)($data['tls_mode']??'later'),'fresh'=>(string)($data['fresh']??'')]
                    : ['operation'=>$action==='install_confirm'?'install_confirm':'install_cancel','profile_id'=>$id,
                       'job_id'=>(string)($data['job_id']??''),'token'=>(string)($data['token']??'')];
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                try {$result=$this->installation($input);}
                finally {$input['root_password']='';unset($data['root_password'],$_POST['root_password']);}
                $this->ok($result);
            }
            if(in_array($action,['diagnose','acknowledge','restore'],true)) {
                $this->requireXhr();$this->gate('adv','edit_server');
                if($action==='restore'){$doc=$profiles->restore($id,(string)($data['entry']??''),(string)($data['revision']??''),$actor);self::refresh();$this->ok(['id'=>$id,'revision'=>$doc['revision']]);}
                $monitor=new ProxyMonitor($profiles);
                if($action==='acknowledge'){$monitor->acknowledge($id,(string)($data['alert']??''),$actor);$this->ok(['proxy'=>$monitor->snapshot($id)]);}
                session_write_close();$this->ok(['proxy'=>$monitor->run($id,true)]);
            }
            if($action==='save') {
                $this->requireXhr();$this->gate('adv',$id?'edit_server':'add_server');
                $doc=$profiles->save($id,$data['profile']??[],(string)($data['revision']??''),$actor);self::refresh();
                $this->ok(['id'=>$doc['id'],'revision'=>$doc['revision'],'status'=>$profiles->status($doc['id'])]);
            }
            if(in_array($action,['enable','disable','delete','kill','rotate_key'],true)) {
                $this->requireXhr();$this->gate('adv','edit_server');$row=$profiles->row($id);if(!$row)throw new \InvalidArgumentException('INVALID_PROXY');
                if($action==='delete')\XcVm\Domain\Server\ServerRepository::deleteById($id);
                elseif($action==='rotate_key') {
                    if(!Authorization::isFullAdmin())$this->fail(['error'=>'ADMIN_REQUIRED']);
                    $profiles->rotateKey($id);
                } elseif($action==='kill') {
                    if(\XcVm\Core\Config\SettingsManager::get('redis_handler')) {
                        foreach((array)json_decode((string)$row['parent_id'],true) as $parent)foreach(\XcVm\Domain\Stream\ConnectionTracker::getRedisConnections(null,$parent,null,true,false,false) as $connection)if((int)($connection['proxy_id']??0)===$id)\XcVm\Domain\Stream\ConnectionTracker::closeConnection($connection);
                    } else {
                        $GLOBALS['db']->query('SELECT * FROM lines_live WHERE proxy_id=?',$id);foreach($GLOBALS['db']->get_rows() as $connection)\XcVm\Domain\Stream\ConnectionTracker::closeConnection($connection);
                    }
                } else {
                    $doc=$profiles->document($id);if(!isset($doc['profile']))throw new \InvalidArgumentException('PROFILE_NOT_CONFIGURED');
                    $profile=$doc['profile'];$profile['enabled']=$action==='enable';$profiles->save($id,$profile,$doc['revision'],$actor,$action);
                }
                self::refresh();$this->ok();
            }
            if($action==='enrollment') {
                if(!Authorization::isFullAdmin()){$this->fail(['error'=>'ADMIN_REQUIRED']);}
                if(defined('HORUS_FULL_UI'))$this->ok(\XcVm\Domain\Management\Jobs::proxyPackage($id));
                $root=dirname(MAIN_HOME,2);$urlFile=CONFIG_PATH.'proxy_main_url';
                $url=is_file($urlFile)?trim((string)file_get_contents($urlFile)):'';
                if($url==='')foreach($profiles->parents() as $row)if((int)$row['is_main']===1){$ip=$row['server_ip'];$url='https://'.(str_contains($ip,':')?'['.$ip.']':$ip).':'.(int)$row['https_broadcast_port'].'/horus-proxy/v1/sync';break;}
                $enrollment=$profiles->enrollment($id,$url,(string)@file_get_contents($root.'/tls/server.crt'));
                $pipes=[];$process=proc_open(['/usr/bin/python3',$root.'/deployment/build_proxy_package.py'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
                if(!is_resource($process))throw new \RuntimeException('PACKAGE_FAILED');
                fwrite($pipes[0],json_encode($enrollment,JSON_THROW_ON_ERROR));fclose($pipes[0]);$zip=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);
                if(proc_close($process)!==0||substr($zip,0,2)!=='PK')throw new \RuntimeException('PACKAGE_FAILED');
                $this->ok(['filename'=>'horus-proxy-'.$id.'.zip','package'=>base64_encode($zip)]);
            }
            throw new \InvalidArgumentException('INVALID_ACTION');
        }catch(\Throwable $e){$this->fail(['error'=>$e instanceof \InvalidArgumentException||in_array($e->getMessage(),['PROFILE_CONFLICT','PROBE_BUSY','CURL_UNAVAILABLE','FORBIDDEN','BUSY','STALE_PROPOSAL','INVALID_ARGUMENTS','INVALID_PROXY','INSTALL_PROFILE_REQUIRED','INSTALL_PROFILE_CHANGED','INSTALL_ALREADY_CONNECTED','INSTALL_SSH_FINGERPRINT','INSTALL_TARGET_BUSY','INSTALL_EXISTING_SERVER','INSTALL_SSH_UNAVAILABLE','INSTALL_CREDENTIALS','INSTALL_PROFILE_MISMATCH','INSTALL_ENABLE_FOR_PUBLIC_TLS','INSTALL_PUBLIC_TLS_PORT80','PROFILE_NOT_CONFIGURED','MAIN_TLS_NOT_CONFIGURED'],true)?$e->getMessage():'PROXY_OPERATION_FAILED']);}
    }
    private function installation(array $input): array {
        return defined('HORUS_FULL_UI')
            ? \XcVm\Domain\Management\Jobs::proxyInstallation($input)
            : \XcVm\Domain\Assistant\InstallationWizard::app()->handle($input);
    }
}
