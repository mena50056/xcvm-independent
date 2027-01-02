<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Api;

use XcVm\Core\Auth\ApiTokens;
use XcVm\Core\Config\{Maintenance,SettingsManager};
use XcVm\Domain\User\{ResellerAPI,ImportedResellerApi};

/** A narrow server-to-server adapter, never a general reseller/admin dispatcher. */
final class ResellerIntegrationController {
    private static function answer(int $status,array $payload): array {
        return ['status'=>$status,'headers'=>['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store',
            'X-Content-Type-Options'=>'nosniff'],'body'=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)];
    }
    private static function error(int $status,string $code): array {
        return self::answer($status,['ok'=>false,'error'=>['code'=>$code,'message'=>match($status){
            401=>'A valid reseller token is required.',403=>'This action is not permitted.',
            409=>'The requested operation conflicts with the current state.',503=>'The service is unavailable.',
            400=>'Invalid request.',default=>'The request could not be completed.'}]]);
    }
    public function index(array $request): array {
        global $db;
        try {
            if (Maintenance::active(SettingsManager::getAll())) return self::error(503,'MAINTENANCE');
            if (!preg_match('/^xct_[a-f0-9]{40}$/D',(string)($request['token']??''))) return self::error(401,'UNAUTHORIZED');
            ResellerAPIWrapper::$db=$db;ResellerAPIWrapper::$rKey=$request['token'];
            if (!ResellerAPIWrapper::createSession()) return self::error(401,'UNAUTHORIZED');
            $action=$request['action']??'';
            $permission=match($action){'capabilities','me'=>'user_info','packages'=>'packages','codes'=>'get_active_codes','issue_codes'=>'generate_active_codes',default=>null};
            if ($permission===null) return self::error(400,'UNKNOWN_ACTION');
            if (!ApiTokens::allows($permission)) return self::error(403,'SCOPE_DENIED');
            $actor=ResellerAPI::$rUserInfo;
            if (empty($actor['id'])) return self::error(401,'UNAUTHORIZED');
            if ($action==='me') {
                // Read DECIMAL as text; a formatted floating balance is not an
                // authoritative price or balance for a purchasing integration.
                $query=$db->dbh->prepare('SELECT credits FROM users WHERE id=?');$query->execute([(int)$actor['id']]);$credits=$query->fetchColumn();
                if (!is_string($credits)||!preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,4}))?$/D',$credits,$amount)) return self::error(503,'BACKEND_UNAVAILABLE');
                $rights=[];foreach(['create_line','create_mag','create_enigma','create_sub_resellers'] as $right)$rights[$right]=!empty(ResellerAPI::$rPermissions[$right]);
                return self::answer(200,['ok'=>true,'data'=>['id'=>(int)$actor['id'],'username'=>(string)$actor['username'],
                    'group_id'=>(int)$actor['member_group_id'],'credits'=>$amount[1].$amount[2].'.'.str_pad($amount[3]??'',4,'0'),'permissions'=>$rights]]);
            }
            $packages=ResellerAPIWrapper::getPackages();
            if (($packages['status']??'')!=='STATUS_SUCCESS'||!is_array($packages['data']??null)) return self::error(503,'BACKEND_UNAVAILABLE');
            $service=new ImportedResellerApi($db,$packages['data']);$input=$request['parameters']??[];
            $data=match($action){
                'capabilities'=>$service->capabilities(),
                'packages'=>$service->packages($actor),
                'codes'=>$service->listCodes($actor,$input),
                'issue_codes'=>$service->issueCodes($actor,$input['package_id'],$input['quantity'],$request['idempotency_key'],$input['trial']),
            };
            if($action==='capabilities')$data['issue_codes']=!empty($data['issue_codes'])&&ApiTokens::allows('generate_active_codes');
            return self::answer(200,['ok'=>true,'data'=>$data]);
        } catch (\Throwable $error) {
            $code=$error->getMessage();$status=match($code){
                'AUTHORIZATION_DENIED','PACKAGE_NOT_ALLOWED'=>403,
                'BACKEND_UNAVAILABLE','INDEX_NOT_READY','OWNERSHIP_TREE_TOO_LARGE'=>503,
                'INVALID_FILTER','INVALID_ISSUE_REQUEST'=>400,
                'IDEMPOTENCY_CONFLICT','INSUFFICIENT_CREDITS','SOURCE_INTEGRITY_REVIEW','PACKAGE_CHANGED','INVALID_PACKAGE_PRICE','INVALID_PACKAGE_TERM','TRIAL_LIMIT_REACHED','ISSUE_COLLISION'=>409,
                default=>500,
            };
            return self::error($status,$status===500?'INTERNAL_ERROR':$code);
        }
    }
}
