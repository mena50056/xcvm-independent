<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/ui-shared/Wire.php';
require __DIR__.'/Access.php';require __DIR__.'/Database.php';require __DIR__.'/Files.php';require __DIR__.'/Services.php';
use Horus\Ui\Wire;
$state=(string)getenv('XCVM_LAB_STATE');$grantId=(string)getenv('HORUS_UI_GRANT');$client=(string)getenv('HORUS_UI_CLIENT');
if(!$state||!preg_match('/^[a-f0-9]{24}$/D',$grantId)||!filter_var($client,FILTER_VALIDATE_IP))exit(1);
$uiSession=(string)getenv('HORUS_UI_SESSION');if(!preg_match('/^[a-f0-9]{64}$/D',$uiSession))exit(1);session_id($uiSession);
require dirname(__DIR__).'/ConnectProtocol.php';
$grantFile=$state.'/ui-runtime/grants.json';$grant=HorusConnectProtocol::load($grantFile)[$grantId]??null;
if(!$grant||empty($grant['enabled'])||!in_array('ui.application',$grant['capabilities']??[],true))exit(1);
$mainRoot=dirname(__DIR__,2);$booted=false;$database=$files=$services=null;$identityFingerprint=null;$identityUser=null;$identityPermissions=[];$codeGroups=[];$codeReady=false;$codeId=null;$scope=null;
try {
    while(($frame=Wire::read(STDIN))!==null) {
        $id=$frame['id']??'';if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new UnexpectedValueException('INVALID_REQUEST_ID');
        $reply=['id'=>$id];$beforeFiles=get_included_files();ob_start();
        try {
            $grant=HorusConnectProtocol::load($grantFile)[$grantId]??null;if(!$grant||empty($grant['enabled'])||!in_array('ui.application',$grant['capabilities']??[],true)||!empty($grant['expires'])&&$grant['expires']<=time())throw new RuntimeException('RUNTIME_GRANT_REVOKED');
            $operation=$frame['operation']??'';$context=Wire::native($frame['context']??[]);if(!is_array($context))throw new InvalidArgumentException('INVALID_CONTEXT');
            foreach(['get'=>'_GET','post'=>'_POST','cookie'=>'_COOKIE','session'=>'_SESSION'] as $field=>$global)$GLOBALS[$global]=is_array($context[$field]??null)?$context[$field]:[];
            $server=is_array($context['server']??null)?$context['server']:[];
            $_SERVER['REMOTE_ADDR']=$client;$_SERVER['HTTPS']='on';
            foreach(['REQUEST_URI','REQUEST_METHOD','HTTP_HOST','HTTP_X_REQUESTED_WITH','HTTP_USER_AGENT','HTTP_ACCEPT_LANGUAGE','XC_CODE','XC_SCOPE'] as $name)if(isset($server[$name])&&is_string($server[$name])&&strlen($server[$name])<=4096)$_SERVER[$name]=$server[$name];
            if(!$booted){
                if($operation!=='access.resolve'){ $codeId=(int)($context['code_id']??$grant['main_code_id']??0);define('HORUS_MAIN_CODE_ID',$codeId); }
                require dirname(__DIR__).'/bootstrap.php';require $mainRoot.'/panel/src/bootstrap.php';XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);XC_Bootstrap::defineStatusConstants();
                $paths=\XcVm\Core\Config\ConstantsInitializer::paths(MAIN_HOME);$roots=['tmp'=>TMP_PATH,'backups'=>MAIN_HOME.'backups/','images'=>IMAGES_PATH,'content'=>MAIN_HOME.'content/','storage'=>MAIN_HOME.'storage/','signals'=>MAIN_HOME.'signals/'];
                foreach($roots as $path)if(!is_dir($path))@mkdir($path,0700,true);
                $files=new Horus\Ui\Main\Files($roots);$database=new Horus\Ui\Main\Database(fn($migration)=>$migration?XC_VM::db_connect(true):$GLOBALS['db']->dbh);
                $services=new Horus\Ui\Main\Services($files,(string)($grant['ui_root']??''),$mainRoot);$booted=true;
            }
            if($operation==='access.resolve'){
                $parameters=Wire::native($frame['params']??[]);$name=$parameters['code']??'';
                if(defined('HORUS_MAIN_CODE_ID')||!is_string($name)||!preg_match('/^[A-Za-z0-9_-]{4,128}$/D',$name))throw new InvalidArgumentException('INVALID_ACCESS_CODE_LOOKUP');
                $value=Horus\Ui\Main\Access::publicInfo(Horus\Ui\Main\Access::find($GLOBALS['db']->dbh,$name,true),$client);
                Wire::write(STDOUT,$reply+['ok'=>true,'value'=>Wire::value($value)]);continue;
            }
            if($codeId===null)throw new RuntimeException('LOOKUP_CONNECTION_ONLY');
            if(!$codeReady){
                $code=Horus\Ui\Main\Access::find($GLOBALS['db']->dbh,$codeId);
                if(!$code||!Horus\Ui\Main\Access::allowed($code,$client))throw new RuntimeException('MAIN_GUI_ACCESS_CODE_UNAVAILABLE');
                $scope=$code['scope'];$codeGroups=array_map('intval',json_decode((string)$code['groups'],true)?:[]);$codeReady=true;
            }
            if((int)($context['code_id']??$grant['main_code_id']??0)!==$codeId||($_SERVER['XC_SCOPE']??$scope)!==$scope)throw new RuntimeException('GUI_SCOPE_CHANGED');
            $_FILES=$files->uploadedContext(is_array($context['files']??null)?$context['files']:[]);
            \XcVm\Core\Http\RequestManager::set(is_array($context['request']??null)?$context['request']:array_replace_recursive($_GET,$_POST));
            global $rUserInfo,$rPermissions;$userKey=$scope==='reseller'?'reseller':'hash';$verifyKey=$scope==='reseller'?'rverify':'verify';$fingerprint=hash('sha256',json_encode([$_SESSION[$userKey]??null,$_SESSION[$verifyKey]??null]));
            if($fingerprint!==$identityFingerprint&&isset($_SESSION[$userKey],$_SESSION[$verifyKey])){
                $candidate=\XcVm\Domain\User\UserRepository::getRegisteredUserById((int)$_SESSION[$userKey]);
                if(!$candidate||(int)$candidate['status']!==1||!in_array((int)$candidate['member_group_id'],$codeGroups,true)||!hash_equals(md5($candidate['username'].'||'.$candidate['password']),(string)($_SESSION[$verifyKey]??'')))throw new RuntimeException('ADMIN_SESSION_REVOKED');
                $identityUser=$candidate;$identityPermissions=\XcVm\Core\Auth\AuthRepository::getPermissions((int)$candidate['member_group_id']);$identityPermissions['advanced']=json_decode((string)($identityPermissions['allowed_pages']??''),true)?:[];
                if(empty($identityPermissions[$scope==='reseller'?'is_reseller':'is_admin']))throw new RuntimeException('ADMIN_SESSION_REVOKED');
            }
            if($scope==='reseller'&&$identityUser&&$fingerprint!==$identityFingerprint){$identityPermissions=array_merge($identityPermissions,\XcVm\Core\Auth\AuthRepository::getGroupPermissions((int)$identityUser['id']));$identityUser['reports']=array_map('intval',array_merge([$identityUser['id']],$identityPermissions['all_reports']??[]));}
            if(!isset($_SESSION[$userKey],$_SESSION[$verifyKey])){$identityUser=null;$identityPermissions=[];}$identityFingerprint=$fingerprint;$rUserInfo=$identityUser;$rPermissions=$identityPermissions;
            if($rUserInfo){$timezone=trim((string)($rUserInfo['timezone']??''),'" ');if(in_array($timezone,timezone_identifiers_list(),true))date_default_timezone_set($timezone);\XcVm\Core\Localization\Translator::setLanguage((string)($rUserInfo['lang']??'en'));}
            $params=Wire::native($frame['params']??[],fn($ref)=>$services->native($ref));$operation=$frame['operation']??'';if(!is_array($params)||!is_string($operation))throw new InvalidArgumentException('INVALID_OPERATION');
            if(str_starts_with($operation,'database.'))$value=$database->run($operation,$params);
            elseif(str_starts_with($operation,'files.'))$value=$files->run($operation,$params);
            elseif(str_starts_with($operation,'service.'))$value=$services->run($operation,$params);
            elseif($operation==='redis.open')$value=XC_VM::redis_connect();
            elseif($operation==='redis.batch'){
                $redis=$params['reference']??null;$mode=$params['mode']??null;$commands=$params['commands']??[];
                if(!$redis instanceof Redis||!in_array($mode,[Redis::MULTI,Redis::PIPELINE],true)||!is_array($commands)||count($commands)>20000)throw new InvalidArgumentException('INVALID_REDIS_BATCH');
                $redis->multi($mode);
                try{foreach($commands as $command){$method=$command['method']??'';$args=$command['args']??[];if(!is_string($method)||!is_array($args)||!method_exists($redis,$method)||in_array(strtolower($method),['connect','pconnect','auth','rawcommand','config','slaveof','replicaof','module','migrate','restore','multi','exec','discard'],true))throw new InvalidArgumentException('REDIS_METHOD_DENIED');$redis->$method(...$args);}$value=$redis->exec();}
                catch(Throwable $error){$redis->discard();throw $error;}
            }
            elseif($operation==='core.call'){
                $method=$params['method']??'';$allowed=['config_server','install_id','identity_present','env_fingerprint','panel_pk','cluster_info','cluster_init','cluster_sign','cluster_verify','cluster_token_issue','cluster_session','cluster_node_gen','cluster_lease_issue','cluster_open_sealed','cluster_pack','cluster_pin','cluster_pinned','config_pack','cluster_lease_verify','cluster_lease_state','db_dump','db_restore','config_set_redis'];
                if(!in_array($method,$allowed,true))throw new InvalidArgumentException('CORE_CAPABILITY_DENIED');$args=$services->argument($params['args']??[]);$value=XC_VM::$method(...$args);
            }elseif($operation==='health')$value=['role'=>'main-data-worker','gui_rendering'=>false,'pid'=>getmypid(),'php'=>PHP_VERSION,'databases_local'=>IndependentLabNetwork::databasesLocal(),'signals_last'=>is_file(CONFIG_PATH.'signals.last')?filemtime(CONFIG_PATH.'signals.last'):null,'volumes'=>['panel'=>['total'=>disk_total_space(MAIN_HOME),'free'=>disk_free_space(MAIN_HOME)],'tmp'=>['total'=>disk_total_space(TMP_PATH),'free'=>disk_free_space(TMP_PATH)]]];
            else throw new InvalidArgumentException('UNKNOWN_RUNTIME_OPERATION');
            foreach(get_included_files() as $included)if(str_contains(str_replace('\\','/',$included),'/Public/Views/')||str_contains(str_replace('\\','/',$included),'/Public/Controllers/Admin/')||str_contains(str_replace('\\','/',$included),'/Public/Controllers/Reseller/'))throw new RuntimeException('GUI_CODE_FORBIDDEN_ON_MAIN_WORKER');
            $reply+=['ok'=>true,'value'=>Wire::value($value,fn($object)=>$services->object($object))];
        }catch(PDOException $e){$reply+=['ok'=>false,'error'=>['type'=>'pdo','message'=>$e->getMessage(),'state'=>(string)$e->getCode(),'info'=>$e->errorInfo??[]]];}
        catch(RedisException $e){$reply+=['ok'=>false,'error'=>['type'=>'redis','message'=>$e->getMessage()]];}
        catch(Throwable $e){$reply+=['ok'=>false,'error'=>['type'=>'runtime','message'=>$e->getMessage()]];}
        finally{$noise=ob_get_clean();if($noise!=='')error_log('Horus data operation produced suppressed output; grant='.substr($grantId,0,8));}
        Wire::write(STDOUT,$reply);
    }
}catch(Throwable $e){error_log('Horus data link closed: '.get_class($e));}
finally{if($database)$database->rollback();if($files)$files->closeAll();}
