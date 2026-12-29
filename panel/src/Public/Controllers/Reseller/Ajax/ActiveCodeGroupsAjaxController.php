<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Reseller\Ajax;

use XcVm\Domain\Line\ActiveCodeGroupService;
use XcVm\Public\Controllers\ActiveCodeGroupsUi;

final class ActiveCodeGroupsAjaxController extends BaseResellerAjaxController {
    public function index(): void {
        header('Content-Type: application/json');header('Cache-Control: no-store');
        if(!ActiveCodeGroupsUi::allowedRequest()){$this->answer(false,['error'=>'INVALID_REQUEST'],403);}
        [$actor,$permissions]=$this->begin();if(empty($permissions['create_line']))$this->answer(false,['error'=>'NO_PERMISSIONS'],403);
        $sub=$_POST['sub']??'';$body=$_POST['data']??'{}';
        if(!is_string($sub)||!in_array($sub,['list','save','archive','delete','generate'],true)||!is_string($body)||strlen($body)>65536)$this->answer(false,['error'=>'INVALID_REQUEST'],400);
        try{
            $shape=json_decode($body,false,16,JSON_THROW_ON_ERROR);if(!$shape instanceof \stdClass)throw new \InvalidArgumentException('INVALID_REQUEST');$data=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            if($sub==='list')$this->answer(true,['groups'=>ActiveCodeGroupService::listGroups($actor,false,$data)]);
            if($sub==='archive'&&!is_bool($data['archived']??null))throw new \InvalidArgumentException('INVALID_REQUEST');
            $id=$data['id']??null;if($sub!=='save'&&(!is_int($id)||$id<1))throw new \InvalidArgumentException('INVALID_GROUP');
            $result=match($sub){
                'save'=>ActiveCodeGroupService::save($data,$actor,false),
                'archive'=>ActiveCodeGroupService::archive($id,$actor,false,($data['archived']??true)===true),
                'delete'=>ActiveCodeGroupService::delete($id,$actor,false),
                'generate'=>ActiveCodeGroupService::generate($id,$data,$actor,false),
            };
            $this->answer(($result['status']??'')==='SUCCESS',($result['status']??'')==='SUCCESS'?['data'=>$result]:['error'=>$result['status']??'GROUP_ACTION_FAILED','message'=>$result['message']??'']);
        }catch(\Throwable $error){$code=$error->getMessage();$this->answer(false,['error'=>preg_match('/^[A-Z][A-Z0-9_]{1,80}$/D',$code)?$code:'GROUP_ACTION_FAILED']);}
    }
    private function answer(bool $result,array $data=[],int $status=200): never {http_response_code($status);echo json_encode(['result'=>$result]+$data,JSON_THROW_ON_ERROR);exit;}
}
