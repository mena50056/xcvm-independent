<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Server-bound /api/active adapter. No client field can select a database or source. */
final class MasterLegacyEndpoint {
    private bool $authorized=false;
    public function __construct(private readonly MasterCodeActivation $activation,private readonly string $context,private readonly string $wireKey,private readonly \Closure $catalog,private readonly string $playbackBase,private readonly \Closure $selectCode,private readonly string $responseProfile='main_v1') {
        $url=parse_url($playbackBase);
        if(!\XcVm\Domain\Line\TrendV1Catalog::validResponseProfile($responseProfile)||!is_array($url)||!in_array($url['scheme']??'', ['https','http'],true)||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment']))throw new \RuntimeException('MASTER_ENDPOINT_CONFIG');
    }
    public function handle(string $encoded,int $now): string {
        $this->authorized=false;
        try {
            $r=LegacyMasterRequest::parseEncoded($encoded,$this->wireKey);
            // This normalization belongs to the documented V1 device wire format;
            // code bytes and the preserved source binding values are never changed.
            $device=['mac'=>strtolower(str_replace(':','',$r['mac'])),'serial'=>strtolower($r['sn'])];
            $first=in_array($r['mode'],['active','app_active'],true);
            $exactCode=($this->selectCode)($this->context,(string)$r['code'],$device);
            if(!is_string($exactCode))return $this->encode($this->failure($r,'NOT_FOUND'));
            $auth=$this->activation->activate($this->context,$exactCode,$device,$now,$first);
            if(($auth['status']??'')!=='SUCCESS')return $this->encode($this->failure($r,$auth['status']??'SOURCE_REVIEW_REQUIRED'));
            $line=$this->activation->admitContext($this->context,(string)$auth['source_record_id'],(string)$auth['username'],(string)$auth['password'],$now);
            if(!is_array($line))return $this->encode($this->failure($r,'RUNTIME_GRANT_INVALID'));
            $this->authorized=true;
            if($first){
                $expiry='The code expiration date is :- '.(($line['exp_date']??null)===null?'Unlimited':date('d-m-Y H-i-sa',(int)$line['exp_date']));
                if($this->responseProfile==='trend_local_v1'){
                    $id=self::legacyId((string)$auth['source_record_id']);
                    if(empty($auth['new_activation']))return $this->encode(['status'=>'ACTIVE','message'=>'Welcome to Trend Active Code','user_agent'=>'iptv.AGENT1.0','code_id'=>$id,'user'=>$line['username'],'password'=>$line['password'],'expire'=>$expiry]);
                    return $this->encode(['status'=>'ACTIVE','message'=>'The Code is active','expire'=>$expiry,'user_agent'=>'iptv.AGENT1.0','code_id'=>$id,'user'=>$line['username'],'password'=>$line['password']]);
                }
                return $this->encode(['status'=>'ACTIVE','message'=>'The Code is active','expire'=>$expiry,'user_agent'=>'iptv.AGENT1.0','code_id'=>$auth['source_record_id'],'user'=>$line['username'],'password'=>$line['password']]);
            }
            return $this->encode($this->content($r,$line));
        }catch(\Throwable){$this->authorized=false;return $this->encode(['status'=>101,'message'=>'Invalid or unavailable activation request.']);}
    }
    public function wasAuthorized(): bool {return $this->authorized;}
    private function encode(array $response): string {
        // A trusted LOCAL-compatible catalog page may contain 5000 rich rows.
        // This changes only the output bound, never framing or key material.
        return LegacyMasterRequest::encodeResponse($response,$this->wireKey,
            $this->responseProfile==='trend_local_v1'?33554432:4194304);
    }
    private static function legacyId(string $id): int|string {
        $max=(string)PHP_INT_MAX;
        $jsonSafe='9007199254740991';
        if(strlen($max)>strlen($jsonSafe)||strlen($max)===strlen($jsonSafe)&&strcmp($max,$jsonSafe)>0)$max=$jsonSafe;
        return preg_match('/^[1-9][0-9]*$/D',$id)&&(strlen($id)<strlen($max)||strlen($id)===strlen($max)&&strcmp($id,$max)<=0)?(int)$id:$id;
    }
    private function failure(array $request,string $reason): array {
        if($this->responseProfile!=='trend_local_v1')return ['status'=>in_array($reason,['EXPIRED','SOURCE_EXPIRED'],true)?104:101,'message'=>'Activation unavailable.','error_code'=>$reason];
        $mode=$request['mode'];$detail=$mode==='movie'&&!isset($request['cat_id']);
        if(in_array($reason,['EXPIRED','SOURCE_EXPIRED'],true)){
            $message=match($mode){'active','app_active'=>'The Code is expired','category'=>'Expired Code 1','channel'=>'Expired Code 2','movie'=>$detail?'Expired Code 5':'Expired Code 3','series'=>'Expired Code 4','episode'=>'Expired Code 6',default=>'The Code is expired'};
            return ['status'=>104,'message'=>$message];
        }
        if($reason==='NOT_FOUND')return ['status'=>101,'message'=>match($mode){'active'=>'Error Code 1','app_active'=>'Error App Code 1','category'=>'Error Code 3','channel'=>'Error Code 5','movie'=>$detail?'Error Code 13':'Error Code 7','series'=>'Error Code 9','episode'=>'Error Code 11',default=>'Activation unavailable.'}];
        return ['status'=>101,'message'=>'Activation unavailable.'];
    }
    private function content(array $request,array $line): array {
        return (new \XcVm\Domain\Line\TrendV1Catalog($this->catalog,$this->playbackBase,$this->responseProfile))->content($request,$line);
    }
}
