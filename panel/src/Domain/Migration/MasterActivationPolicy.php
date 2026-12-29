<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Pure eligibility assessment, not a vendor wire protocol or a redemption operation. */
final class MasterActivationPolicy {
    private static function flag(mixed $value): ?int {return $value===0||$value==='0'?0:($value===1||$value==='1'?1:null);}
    private static function positive(mixed $value): ?int {
        if(!is_int($value)&&!is_string($value))return null;$text=(string)$value;
        if(!preg_match('/^[1-9][0-9]*$/D',$text)||strlen($text)>strlen((string)PHP_INT_MAX)||strlen($text)===strlen((string)PHP_INT_MAX)&&strcmp($text,(string)PHP_INT_MAX)>0)return null;
        return (int)$text;
    }
    private static function unused(mixed $value): bool {return $value===null||$value===''||$value===0||is_string($value)&&preg_match('/^0+$/D',$value)===1;}
    private static function userId(mixed $value): ?string {
        if(!is_int($value)&&!is_string($value))return null;$text=(string)$value;
        return preg_match('/^(?=[0-9]*[1-9])[0-9]{1,20}$/D',$text)?ltrim($text,'0'):null;
    }
    private static function date(mixed $value,bool &$valid): ?int {
        if(self::unused($value))return null;
        $numeric=self::positive($value);if($numeric!==null)return $numeric;
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.0{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/D',$value)){$valid=false;return null;}
        $parts=date_parse($value);if($parts['error_count']||$parts['warning_count']){$valid=false;return null;}
        try{$epoch=(new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->getTimestamp();if($epoch<0){$valid=false;return null;}return $epoch;}catch(\Exception){$valid=false;return null;}
    }
    private static function devices(mixed $value,bool &$valid): array {
        if($value===null||$value===''||$value===[])return [];
        if(is_string($value)){
            if($value==='null')return [];
            if(preg_match('/^\s*[\[{]/D',$value)){
                try{$value=json_decode($value,false,512,JSON_THROW_ON_ERROR);}catch(\JsonException){$valid=false;return [];}
            }else return [$value];
        }
        if(!is_array($value)||!array_is_list($value)){$valid=false;return [];}
        foreach($value as $item)if(!is_string($item)){$valid=false;return [];}
        return $value;
    }
    private static function emptyProtocol(mixed $value): bool {return $value===null||$value===''||$value===0||$value==='0';}
    /** Inputs and the source envelope in the result are private; never send them to a client. */
    public static function inspect(string $namespace,array $code,?array $sourceUser,?array $sourcePool,int $now,string $profile='strict'): array {
        $reasons=[];$flags=[];$start=null;$expiry=null;$term=null;$devices=['mac'=>[],'serial'=>[]];
        $masterV1=$profile==='master_v1';if(!in_array($profile,['strict','master_v1'],true))$reasons[]='SOURCE_PROFILE_INVALID';
        if(!in_array($namespace,['code_active','code_grand'],true))$reasons[]='SOURCE_NAMESPACE_INVALID';
        if(!is_string($code['code']??null)||!preg_match('/^[A-Za-z0-9]{6,50}$/D',$code['code']))$reasons[]='SOURCE_CODE_FORMAT_REVIEW';
        if($now<0)$reasons[]='SOURCE_CLOCK_INVALID';
        foreach(['enabled','admin_enabled','active'] as $field){$flags[$field]=self::flag($code[$field]??null);if($flags[$field]===null)$reasons[]='SOURCE_FLAG_INVALID';}
        if($flags['enabled']===0||$flags['admin_enabled']===0)$reasons[]='SOURCE_DISABLED';
        $startValid=true;$expiryValid=true;$start=self::date($code['start_date']??null,$startValid);$expiry=self::date($code['expire_date']??null,$expiryValid);
        if(!$startValid)$reasons[]='SOURCE_START_INVALID';if(!$expiryValid)$reasons[]='SOURCE_EXPIRY_INVALID';
        $uid=$code['user_id']??null;$unused=self::unused($uid);$sourceUid=$unused?null:self::userId($uid);
        if(!$unused&&$sourceUid===null)$reasons[]='SOURCE_SUBSCRIBER_ID_INVALID';
        $bound=$flags['active']===1||!$unused||!self::unused($code['start_date']??null)||!self::unused($code['expire_date']??null);$state=$bound?'bound':'stock';
        if($bound){
            if($flags['active']===0)$reasons[]='SOURCE_ACTIVATION_STATE_CONFLICT';
            if($sourceUid===null||$sourceUser===null)$reasons[]='SOURCE_SUBSCRIBER_MISSING';
            else{
                if(self::userId($sourceUser['id']??null)!==$sourceUid)$reasons[]='SOURCE_SUBSCRIBER_MISMATCH';
                foreach(['enabled','admin_enabled'] as $field){$flag=self::flag($sourceUser[$field]??null);if($flag===null)$reasons[]='SOURCE_SUBSCRIBER_FLAG_INVALID';elseif($flag===0)$reasons[]='SOURCE_SUBSCRIBER_DISABLED';}
                $userExpiryValid=true;$userExpiry=self::date($sourceUser['exp_date']??null,$userExpiryValid);
                if(!$userExpiryValid)$reasons[]='SOURCE_SUBSCRIBER_EXPIRY_INVALID';elseif($expiryValid&&$expiry!==$userExpiry)$reasons[]='SOURCE_EXPIRY_CONFLICT';
                if($userExpiry!==null&&$userExpiry<=$now)$reasons[]='SOURCE_SUBSCRIBER_EXPIRED';
                foreach(['username','password'] as $field){
                    if(!is_string($sourceUser[$field]??null)||$sourceUser[$field]==='')$reasons[]='SOURCE_SUBSCRIBER_CREDENTIALS_INVALID';
                    $value=$code[$field]??null;if($value!==null&&$value!==''){if(!is_string($value))$reasons[]='SOURCE_CREDENTIALS_INVALID';elseif($value!==($sourceUser[$field]??null))$reasons[]='SOURCE_CREDENTIALS_CONFLICT';}
                }
                foreach(['device_id','serial_number'] as $field)if(!self::unused($sourceUser[$field]??null))$reasons[]='SOURCE_SUBSCRIBER_BINDING_UNSUPPORTED';
            }
            if($expiry!==null&&$expiry<=$now)$reasons[]='SOURCE_EXPIRED';
            if($start!==null&&$start>$now)$reasons[]='SOURCE_NOT_STARTED';
            if($start!==null&&$expiry!==null&&$start>=$expiry)$reasons[]='SOURCE_DATE_ORDER_INVALID';
        }else{
            foreach(['username','password'] as $field)if(($code[$field]??null)!==null&&$code[$field]!=='')$reasons[]='SOURCE_STOCK_CREDENTIALS_REVIEW';
            $duration=self::positive($sourcePool['duration']??null);$unit=$sourcePool['duration_unit']??null;
            if($duration===null||!in_array($unit,['hours','days','months','years'],true))$reasons[]='SOURCE_TERM_INVALID';else $term=['duration'=>$duration,'unit'=>$unit];
        }
        foreach(['mac','serial'] as $field){$valid=true;$devices[$field]=self::devices($code[$field]??null,$valid);if(!$valid)$reasons[]='SOURCE_BINDING_UNSUPPORTED';}
        if($masterV1&&(count($devices['mac'])>1||count($devices['serial'])>1))$reasons[]='SOURCE_DEVICE_LIMIT_UNSUPPORTED';
        foreach(['code'=>$code,'pool'=>$sourcePool??[]] as $origin=>$raw){
            $protocol=$raw['protocol']??null;if(!self::emptyProtocol($protocol)&&!($masterV1&&($protocol===1||$protocol==='1')))$reasons[]='UNSUPPORTED_PROTOCOL';
            if(array_key_exists('count_devices',$raw)&&($masterV1?!in_array($raw['count_devices'],[1,'1'],true):($raw['count_devices']!==null&&$raw['count_devices']!=='')))$reasons[]='SOURCE_DEVICE_LIMIT_UNSUPPORTED';
            $rotationInert=$masterV1&&array_key_exists('rotate_credentials_enabled',$raw)&&self::flag($raw['rotate_credentials_enabled'])===0;
            foreach(['active_grand','fake_time','rotate_credentials_enabled','rotate_credentials_only_offline','rotate_credentials_every_hours','active_v2_all_keys','active_v2_secret','active_protocol_id','enforce_active_access','multi'] as $field){if($rotationInert&&in_array($field,['rotate_credentials_only_offline','rotate_credentials_every_hours'],true))continue;if(!self::emptyProtocol($raw[$field]??null))$reasons[]='SOURCE_VENDOR_RULE_UNSUPPORTED';}
            if($origin==='pool'){
                if($masterV1&&array_key_exists('type',$raw)&&!in_array($raw['type'],[0,1,2,'0','1','2'],true))$reasons[]='SOURCE_POOL_TYPE_UNSUPPORTED';
                foreach(['status','enabled','admin_enabled','active'] as $field)if(array_key_exists($field,$raw)){$flag=self::flag($raw[$field]);if($flag===null)$reasons[]='SOURCE_POOL_FLAG_INVALID';elseif($flag===0)$reasons[]='SOURCE_POOL_DISABLED';}
                foreach(['mac','serial','device_id'] as $field)if(!in_array($raw[$field]??null,[null,'','[]',[]],true))$reasons[]='SOURCE_POOL_BINDING_UNSUPPORTED';
            }
        }
        if(($code['agent']??null)!==null&&$code['agent']!=='')$reasons[]='SOURCE_AGENT_BINDING_UNSUPPORTED';
        $reasons=array_values(array_unique($reasons));sort($reasons);
        return ['eligible'=>!$reasons,'state'=>$state,'reasons'=>$reasons,'start'=>$start,'expiry'=>$expiry,'term'=>$term,'devices'=>$devices,'flags'=>$flags,'source'=>['namespace'=>$namespace,'code'=>$code,'user'=>$sourceUser,'pool'=>$sourcePool]];
    }
    /** Every configured device field must be satisfied; this never binds or resets a device. */
    public static function evaluateDevice(array $policy,array $claims): array {
        if(($policy['eligible']??false)!==true)return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>$policy['reasons']??['SOURCE_POLICY_INVALID']];
        foreach(['mac','serial'] as $field){$expected=$policy['devices'][$field]??[];if($expected&&(!is_string($claims[$field]??null)||$claims[$field]===''||!in_array($claims[$field],$expected,true)))return ['eligible'=>false,'status'=>'DEVICE_MISMATCH','reasons'=>['DEVICE_MISMATCH']];}
        return ['eligible'=>true,'status'=>'SUCCESS','reasons'=>[]];
    }
}
