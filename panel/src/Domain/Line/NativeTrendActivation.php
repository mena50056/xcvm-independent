<?php
declare(strict_types=1);
namespace XcVm\Domain\Line;

use XcVm\Core\Database\DatabaseHandler;

/** Native-only compatibility selector. No source namespace or ungrouped voucher fallback. */
final class NativeTrendActivation {
    private object $db;
    public function __construct(object $db, private int|array|null $serverGroupId=null) {
        if (!$db instanceof DatabaseHandler || is_int($serverGroupId) && $serverGroupId < 1 || is_array($serverGroupId) && (!array_is_list($serverGroupId) || array_filter($serverGroupId,static fn($id)=>!is_int($id)||$id<1))) {
            throw new \InvalidArgumentException('A native database and valid server group scope are required.');
        }
        $this->db=$db;
    }
    private function wire(): void {
        ActiveCodeService::setDb($this->db);
        ActiveCodeGroupService::setDb($this->db);
    }
    public function activate(string $requestCode,array $deviceInfo,int $now,bool $allowFirst=true): array {
        $this->wire();
        $claims=ActiveCodeService::groupDeviceClaims($deviceInfo);
        if ($claims===null || strlen($requestCode)>100 || preg_match('/[\x00-\x20\x7f]/',$requestCode)) {
            return ['status'=>'DEVICE_MISMATCH','message'=>'Invalid native application claims.'];
        }
        $code=strtoupper($requestCode);
        $mac=ActiveCodeGroupService::canonicalIdentity($claims['mac'],'mac');
        $serial=ActiveCodeGroupService::canonicalIdentity($claims['serial'],'serial');
        $params=[$code,$mac??'', $requestCode,$serial??'',$requestCode];
        $scope='';
        if($this->serverGroupId!==null){$groups=is_array($this->serverGroupId)?$this->serverGroupId:[$this->serverGroupId];if(!$groups)return ['status'=>'INVALID_CODE','message'=>'No unique native application code.'];$scope=' AND g.id IN ('.implode(',',array_fill(0,count($groups),'?')).')';$params=array_merge($params,$groups);}
        $rows=$this->db->fetchAll("SELECT a.id,a.activation_code FROM activation_codes a JOIN activation_code_groups g ON g.id=a.group_id WHERE ((g.lookup_type='code' AND BINARY a.activation_code=BINARY ?) OR (g.lookup_type='mac' AND BINARY a.activation_code=BINARY ? AND (g.family_key IS NOT NULL AND g.family_key<>'' AND BINARY g.family_key=BINARY ?)) OR (g.lookup_type='serial' AND BINARY a.activation_code=BINARY ? AND (g.family_key IS NOT NULL AND g.family_key<>'' AND BINARY g.family_key=BINARY ?)))".$scope.' LIMIT 2',...$params)?:[];
        if(count($rows)!==1)return ['status'=>count($rows)>1?'AMBIGUOUS_CODE':'INVALID_CODE','message'=>'No unique native application code.'];
        $groups=$this->serverGroupId===null?null:(is_array($this->serverGroupId)?$this->serverGroupId:[$this->serverGroupId]);
        return ActiveCodeService::activateGroupedCode((int)$rows[0]['id'],$claims,$now,$allowFirst,false,true,$groups,(string)$rows[0]['activation_code']);
    }
    public function admit(int $nativeCodeId,string $username,string $password,int $now,array $deviceInfo=[]): ?array {
        $this->wire();
        if($nativeCodeId<1||$username===''||$password==='')return null;
        if($this->serverGroupId!==null){$groups=is_array($this->serverGroupId)?$this->serverGroupId:[$this->serverGroupId];if(!$groups||!$this->db->fetchOne('SELECT id FROM activation_codes WHERE id=? AND group_id IN ('.implode(',',array_fill(0,count($groups),'?')).')',$nativeCodeId,...$groups))return null;}
        $groups=$this->serverGroupId===null?null:(is_array($this->serverGroupId)?$this->serverGroupId:[$this->serverGroupId]);
        $result=ActiveCodeService::activateGroupedCode($nativeCodeId,$deviceInfo,$now,false,true,true,$groups);
        if(($result['status']??null)!=='SUCCESS'||!hash_equals((string)$result['line']['username'],$username)||!hash_equals((string)$result['line']['password'],$password))return null;
        return $result['line'];
    }
}
