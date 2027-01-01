<?php
declare(strict_types=1);
namespace XcVm\Domain\Assistant;

use XcVm\Core\Auth\Authorization;
use XcVm\Domain\Activation\ActivationProfiles;

/** Fixed, permission-checked MAIN capability. No customer codes or private keys are returned. */
final class ActivationAdministration {
    public static function handle(array $input): array {
        global $rUserInfo;
        if(!Authorization::isFullAdmin()||!Authorization::check('adv','servers'))throw new \RuntimeException('ADMIN_REQUIRED');
        $op=$input['operation']??'';
        if(!is_string($op)||!in_array($op,['list','get','save','toggle','history','diagnose','apply_local','key','install_prepare','install_confirm','install_status','install_cancel','install_reconcile','install_reconcile_accept'],true))throw new \InvalidArgumentException('INVALID_OPERATION');
        $profiles=ActivationProfiles::app();$actor=['id'=>(int)($rUserInfo['id']??0),'name'=>(string)($rUserInfo['username']??'')];
        if($op==='list'){
            global $db;$pending=(new ActivationInstallation(new InstallationStore(CONFIG_PATH.'assistant-install'),$db->dbh))->pending($actor['id']);
            return ['nodes'=>$profiles->list(),'options'=>$profiles->options(),'installations'=>$pending];
        }
        if($op==='key'){
            $ref=$input['key_ref']??null;$key=$input['wire_key']??null;
            if(!is_string($ref)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$ref)||!is_string($key)||strlen($key)<8||strlen($key)>4096||preg_match('/[\x00-\x1f\x7f]/',$key))throw new \InvalidArgumentException('INVALID_KEY');
            try{$profiles->storeKey($ref,$key);}finally{if($key!=='')sodium_memzero($key);unset($input['wire_key']);}
            return ['configured'=>true,'key_ref'=>$ref];
        }
        if(str_starts_with($op,'install_')){
            if(!InstallationWizard::allowed())throw new \RuntimeException('INSTALL_PERMISSION_REQUIRED');
            $input['operation']='activation_'.$op;
            return InstallationWizard::app()->handle($input);
        }
        $raw=$input['id']??null;$id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>$op==='save'?0:1]]);
        if($id===false)throw new \InvalidArgumentException('INVALID_ACTIVATION_NODE');
        if($op==='get')return ['node'=>$profiles->get($id)];
        if($op==='history')return ['history'=>$profiles->history($id)];
        if($op==='diagnose')return ['diagnostics'=>$profiles->diagnose($id)];
        $revision=$input['revision']??null;
        if(!is_string($revision)||($id>0&&!preg_match('/^[a-f0-9]{64}$/D',$revision))||($id===0&&$revision!==''))throw new \InvalidArgumentException('INVALID_REVISION');
        if($op==='apply_local'){
            if(!hash_equals($profiles->get($id)['revision'],$revision))throw new \RuntimeException('ACTIVATION_REVISION_CONFLICT');
            return ['diagnostics'=>\XcVm\Domain\Activation\ActivationMain::applyLocal($id)];
        }
        if($op==='save'){
            if(!is_array($input['profile']??null))throw new \InvalidArgumentException('INVALID_PROFILE');
            return ['node'=>$profiles->save($id,$input['profile'],$revision,$actor)];
        }
        $node=$profiles->get($id);$enabled=$input['enabled']??null;
        if(!in_array($enabled,['0','1'],true))throw new \InvalidArgumentException('INVALID_FIELD');
        $profile=array_intersect_key($node,array_flip(['name','server_id','server_ip','routes','limits']));$profile['enabled']=$enabled==='1';
        return ['node'=>$profiles->save($id,$profile,$revision,$actor)];
    }
}
