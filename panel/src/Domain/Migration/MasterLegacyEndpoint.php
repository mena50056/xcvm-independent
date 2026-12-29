<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Server-bound /api/active adapter. No client field can select a database or source. */
final class MasterLegacyEndpoint {
    private bool $authorized=false;
    public function __construct(private readonly MasterCodeActivation $activation,private readonly string $context,private readonly string $wireKey,private readonly \Closure $catalog,private readonly string $playbackBase,private readonly \Closure $selectCode) {
        $url=parse_url($playbackBase);
        if(!is_array($url)||!in_array($url['scheme']??'', ['https','http'],true)||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment']))throw new \RuntimeException('MASTER_ENDPOINT_CONFIG');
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
            if(!is_string($exactCode))return $this->encode(['status'=>101,'message'=>'Activation unavailable.','error_code'=>'NOT_FOUND']);
            $auth=$this->activation->activate($this->context,$exactCode,$device,$now,$first);
            if(($auth['status']??'')!=='SUCCESS')return $this->encode(['status'=>in_array($auth['status']??'', ['EXPIRED','SOURCE_EXPIRED'],true)?104:101,'message'=>'Activation unavailable.','error_code'=>$auth['status']??'SOURCE_REVIEW_REQUIRED']);
            $line=$this->activation->admitContext($this->context,(string)$auth['source_record_id'],(string)$auth['username'],(string)$auth['password'],$now);
            if(!is_array($line))return $this->encode(['status'=>101,'message'=>'Activation unavailable.','error_code'=>'RUNTIME_GRANT_INVALID']);
            $this->authorized=true;
            if($first)return $this->encode(['status'=>'ACTIVE','message'=>'The Code is active','expire'=>'The code expiration date is :- '.(($line['exp_date']??null)===null?'Unlimited':date('d-m-Y H-i-sa',(int)$line['exp_date'])),'user_agent'=>'iptv.AGENT1.0','code_id'=>$auth['source_record_id'],'user'=>$line['username'],'password'=>$line['password']]);
            return $this->encode($this->content($r,$line));
        }catch(\Throwable){$this->authorized=false;return $this->encode(['status'=>101,'message'=>'Invalid or unavailable activation request.']);}
    }
    public function wasAuthorized(): bool {return $this->authorized;}
    private function encode(array $response): string {return LegacyMasterRequest::encodeResponse($response,$this->wireKey);}
    private function content(array $request,array $line): array {
        return (new \XcVm\Domain\Line\TrendV1Catalog($this->catalog,$this->playbackBase))->content($request,$line);
    }
}
