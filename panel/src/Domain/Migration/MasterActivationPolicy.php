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
    /** A comparison copy only: the original V1 binding representation is never edited. */
    private static function boundDevice(string $field,mixed $value): ?string {
        if(!is_string($value)||$value===''||strlen($value)>255||preg_match('/\p{Cc}/u',$value)!==0)return null;
        if($field==='mac')return preg_match('/^(?:[a-fA-F0-9]{12}|(?:[a-fA-F0-9]{2}:){5}[a-fA-F0-9]{2})$/D',$value)?strtolower(str_replace(':','',$value)):null;
        return preg_match('/\S/u',$value)===1?strtolower($value):null;
    }
    private static function boundLimit(mixed $value): ?int {return $value===0||$value==='0'?0:self::positive($value);}
    private static function boundDeviceId16(mixed $value): ?string {
        if(!is_string($value)||!preg_match('/^[a-fA-F0-9]{16}$/D',$value))return null;
        $canonical=strtolower($value);return in_array($canonical,[str_repeat('0',16),str_repeat('f',16)],true)?null:$canonical;
    }
    private static function provenV1NormalPool(?array $pool,array $code): bool {
        if($pool===null||($id=self::userId($pool['id']??null))===null||$id!==self::userId($code['pool_id']??null))return false;
        return in_array($pool['type']??null,[0,'0'],true)||array_key_exists('unicode',$pool)&&$pool['unicode']==='';
    }
    /**
     * Read-only eligibility to reuse an already activated original subscriber.
     * Native mapping, current row/baseline and uniqueness proofs belong to the caller.
     * The result contains private credentials/source evidence and is never a response.
     */
    public static function inspectBoundReuse(string $namespace,array $code,?array $sourceUser,?array $sourcePool,int $now,string $profile='master_v1'): array {
        $policy=self::inspect($namespace,$code,$sourceUser,$sourcePool,$now,$profile);$reasons=$policy['reasons'];$notices=[];
        $subscriberAuthority=$profile==='master_v1'&&$policy['state']==='bound';
        if($subscriberAuthority){
            // Trend V1's already-active path reads users.exp_date. Historical
            // code ledger fields remain evidence, not a second countdown.
            $ledgerReasons=['SOURCE_START_INVALID','SOURCE_EXPIRY_INVALID','SOURCE_NOT_STARTED','SOURCE_DATE_ORDER_INVALID','SOURCE_EXPIRED','SOURCE_EXPIRY_CONFLICT'];
            foreach($reasons as $reason)if(in_array($reason,$ledgerReasons,true))$notices[]=$reason;
            $reasons=array_values(array_diff($reasons,$ledgerReasons));
            if(!array_key_exists('expire_date',$code)||$code['expire_date']!==null&&self::unused($code['expire_date']))$notices[]='SOURCE_CODE_EXPIRY_LEDGER_UNSPECIFIED';
            $effectiveExpiry=null;$valid=true;
            if(!is_array($sourceUser)||!array_key_exists('exp_date',$sourceUser)||$sourceUser['exp_date']==='')$reasons[]='SOURCE_BOUND_EXPIRY_REQUIRED';
            elseif($sourceUser['exp_date']!==null){
                if($sourceUser['exp_date']===0||is_string($sourceUser['exp_date'])&&preg_match('/^0+$/D',$sourceUser['exp_date'])){$effectiveExpiry=0;$reasons[]='SOURCE_SUBSCRIBER_EXPIRED';}
                else{
                    $effectiveExpiry=self::date($sourceUser['exp_date'],$valid);
                    if(!$valid||$effectiveExpiry===null)$reasons[]='SOURCE_SUBSCRIBER_EXPIRY_INVALID';
                    elseif($effectiveExpiry<=$now)$reasons[]='SOURCE_SUBSCRIBER_EXPIRED';
                }
            }
            $policy['expiry']=$effectiveExpiry;$policy['expiry_authority']='source_subscriber';
        }
        if($profile!=='master_v1')$reasons[]='SOURCE_BOUND_REUSE_PROFILE_REQUIRED';
        if($policy['state']!=='bound'||($policy['flags']['active']??null)!==1)$reasons[]='SOURCE_BOUND_REUSE_ONLY';
        if(!$subscriberAuthority)foreach([[$code,'expire_date'],[$sourceUser,'exp_date']] as [$raw,$field])if(!is_array($raw)||!array_key_exists($field,$raw)||$raw[$field]!==null&&self::unused($raw[$field]))$reasons[]='SOURCE_BOUND_EXPIRY_REQUIRED';
        foreach(['username','password'] as $field)if(!is_string($code[$field]??null)||$code[$field]===''||preg_match('/[\x00-\x1f\x7f]/',$code[$field]))$reasons[]='SOURCE_BOUND_CREDENTIALS_REQUIRED';
        $limit=self::boundLimit($sourceUser['max_connections']??null);
        if($limit===null)$reasons[]='SOURCE_BOUND_CONNECTION_LIMIT_REVIEW';
        if(array_key_exists('max_connections',$code)&&$code['max_connections']!==null&&$code['max_connections']!==''){
            $codeLimit=self::boundLimit($code['max_connections']);
            if($subscriberAuthority){if($codeLimit===null)$notices[]='SOURCE_CODE_MAX_CONNECTIONS_INVALID';elseif($limit!==null&&$codeLimit!==$limit)$notices[]='SOURCE_CODE_MAX_CONNECTIONS_DIFFERS';}
            elseif($codeLimit===null||$codeLimit!==$limit)$reasons[]='SOURCE_BOUND_CONNECTION_LIMIT_REVIEW';
        }
        $comparison=['mac'=>null,'serial'=>null];$deviceKind='v1_mac';
        if($profile==='master_v1'&&self::provenV1NormalPool($sourcePool,$code)&&count($policy['devices']['mac'])===1&&count($policy['devices']['serial'])===1){
            $macId=self::boundDeviceId16($policy['devices']['mac'][0]);$serialId=self::boundDeviceId16($policy['devices']['serial'][0]);
            if($macId!==null&&$serialId!==null&&hash_equals($macId,$serialId))$deviceKind='v1_device_id16';
        }
        foreach(['mac','serial'] as $field){
            $values=$policy['devices'][$field];
            if(count($values)!==1){$reasons[]='SOURCE_BOUND_BINDING_REQUIRED';continue;}
            $comparison[$field]=$deviceKind==='v1_device_id16'?self::boundDeviceId16($values[0]):self::boundDevice($field,$values[0]);
            if($comparison[$field]===null)$reasons[]='SOURCE_BOUND_DEVICE_REVIEW';
        }
        $reasons=array_values(array_unique($reasons));sort($reasons);
        $policy['eligible']=!$reasons;$policy['reasons']=$reasons;$policy['bound_reuse']=true;
        $notices=array_values(array_unique($notices));sort($notices);$policy['ledger_notices']=$notices;
        $policy['bound_max_connections']=$limit;$policy['bound_devices']=$comparison;$policy['bound_device_kind']=$deviceKind;return $policy;
    }
    /** Match only existing singleton V1 bindings; never claim, reset, or persist a device. */
    public static function evaluateBoundDevice(array $policy,array $claims): array {
        if(($policy['eligible']??false)!==true||($policy['bound_reuse']??false)!==true||($policy['state']??'')!=='bound')return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>!empty($policy['reasons'])?$policy['reasons']:['SOURCE_BOUND_REUSE_ONLY']];
        $kind=$policy['bound_device_kind']??'v1_mac';
        if(!in_array($kind,['v1_mac','v1_device_id16'],true))return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>['SOURCE_BOUND_DEVICE_REVIEW']];
        if($kind==='v1_device_id16'){
            $code=$policy['source']['code']??null;$pool=$policy['source']['pool']??null;
            if(!is_array($code)||!is_array($pool)||!self::provenV1NormalPool($pool,$code)||($policy['expiry_authority']??null)!=='source_subscriber')return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>['SOURCE_BOUND_DEVICE_REVIEW']];
            $original=[];foreach(['mac','serial'] as $field){$values=$policy['devices'][$field]??[];if(count($values)!==1||($original[$field]=self::boundDeviceId16($values[0]))===null||$original[$field]!==($policy['bound_devices'][$field]??null))return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>['SOURCE_BOUND_DEVICE_REVIEW']];}
            if(!hash_equals($original['mac'],$original['serial']))return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>['SOURCE_BOUND_DEVICE_REVIEW']];
        }
        foreach(['mac','serial'] as $field){
            $expected=$policy['bound_devices'][$field]??null;$actual=$kind==='v1_device_id16'?self::boundDeviceId16($claims[$field]??null):self::boundDevice($field,$claims[$field]??null);
            $canonical=$kind==='v1_device_id16'?self::boundDeviceId16($expected):self::boundDevice($field,$expected);
            if(!is_string($expected)||$canonical!==$expected)return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>['SOURCE_BOUND_DEVICE_REVIEW']];
            if($actual===null||!hash_equals($expected,$actual))return ['eligible'=>false,'status'=>'DEVICE_MISMATCH','reasons'=>['DEVICE_MISMATCH']];
        }
        return ['eligible'=>true,'status'=>'SUCCESS','reasons'=>[]];
    }
    /** Every configured device field must be satisfied; this never binds or resets a device. */
    public static function evaluateDevice(array $policy,array $claims): array {
        if(($policy['eligible']??false)!==true)return ['eligible'=>false,'status'=>'SOURCE_POLICY_BLOCKED','reasons'=>$policy['reasons']??['SOURCE_POLICY_INVALID']];
        foreach(['mac','serial'] as $field){$expected=$policy['devices'][$field]??[];if($expected&&(!is_string($claims[$field]??null)||$claims[$field]===''||!in_array($claims[$field],$expected,true)))return ['eligible'=>false,'status'=>'DEVICE_MISMATCH','reasons'=>['DEVICE_MISMATCH']];}
        return ['eligible'=>true,'status'=>'SUCCESS','reasons'=>[]];
    }
}
