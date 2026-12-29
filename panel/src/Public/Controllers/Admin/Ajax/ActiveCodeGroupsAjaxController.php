<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin\Ajax;

use XcVm\Core\Auth\Authorization;
use XcVm\Domain\Line\ActiveCodeGroupService;
use XcVm\Public\Controllers\ActiveCodeGroupsUi;

final class ActiveCodeGroupsAjaxController extends BaseAjaxController {
    public function index(): never {
        header('Cache-Control: no-store');$this->gate('adv','users');
        if(!ActiveCodeGroupsUi::allowedRequest()){http_response_code(403);$this->fail(['error'=>'INVALID_REQUEST']);}
        $sub=$_POST['sub']??'';$body=$_POST['data']??'{}';
        if(!is_string($sub)||!in_array($sub,['list','save','archive','delete','generate'],true)||!is_string($body)||strlen($body)>65536){http_response_code(400);$this->fail(['error'=>'INVALID_REQUEST']);}
        try{
            $shape=json_decode($body,false,16,JSON_THROW_ON_ERROR);if(!$shape instanceof \stdClass)throw new \InvalidArgumentException('INVALID_REQUEST');$data=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            if($sub==='save'&&(int)($data['id']??0)===0)$this->gate('adv','add_user');
            elseif(in_array($sub,['save','archive','delete'],true))$this->gateAny([['adv','edit_user'],['adv','mass_edit_lines']]);
            elseif($sub==='generate')$this->gate('adv','add_user');
            $actor=$GLOBALS['rUserInfo']??[];
            if($sub==='list')$this->ok(['groups'=>ActiveCodeGroupService::listGroups($actor,true,$data)]);
            if($sub==='archive'&&!is_bool($data['archived']??null))throw new \InvalidArgumentException('INVALID_REQUEST');
            $id=$data['id']??null;if($sub!=='save'&&(!is_int($id)||$id<1))throw new \InvalidArgumentException('INVALID_GROUP');
            $result=match($sub){
                'save'=>ActiveCodeGroupService::save($data,$actor,true),
                'archive'=>ActiveCodeGroupService::archive($id,$actor,true,($data['archived']??true)===true),
                'delete'=>ActiveCodeGroupService::delete($id,$actor,true),
                'generate'=>ActiveCodeGroupService::generate($id,$data,$actor,true),
            };
            if(($result['status']??'')==='SUCCESS')$this->ok(['data'=>$result]);$this->fail(['error'=>$result['status']??'GROUP_ACTION_FAILED','message'=>$result['message']??'']);
        }catch(\Throwable $error){$code=$error->getMessage();$this->fail(['error'=>preg_match('/^[A-Z][A-Z0-9_]{1,80}$/D',$code)?$code:'GROUP_ACTION_FAILED']);}
    }
}
