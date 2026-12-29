<?php
declare(strict_types=1);
namespace XcVm\Domain\Line;

use XcVm\Domain\Migration\LegacyMasterRequest;

/** The native backend shares Trend framing and catalog projection, never imported IDs. */
final class NativeTrendEndpoint {
    private bool $authorized = false;
    private readonly TrendV1Catalog $projection;
    public function __construct(private readonly NativeTrendActivation $activation, private readonly string $wireKey,
        \Closure $catalog, string $playbackBase) {
        $this->projection = new TrendV1Catalog($catalog, $playbackBase);
    }
    public function wasAuthorized(): bool {return $this->authorized;}
    private function encode(array $response): string {return LegacyMasterRequest::encodeResponse($response, $this->wireKey);}
    public function handle(string $encoded, int $now): string {
        $this->authorized = false;
        try {
            $request = LegacyMasterRequest::parseEncoded($encoded, $this->wireKey);
            $device = ['mac'=>strtolower(str_replace(':','',$request['mac'])), 'serial'=>strtolower($request['sn']),
                'device_id'=>strtolower($request['sn'])];
            $first = in_array($request['mode'], ['active','app_active'], true);
            $auth = $this->activation->activate((string)$request['code'], $device, $now, $first);
            if (($auth['status'] ?? '') !== 'SUCCESS') return $this->encode(['status'=>($auth['status'] ?? '') === 'EXPIRED' ? 104 : 101,
                'message'=>'Activation unavailable.', 'error_code'=>$auth['status'] ?? 'INVALID_CODE']);
            $line = $auth['line'] ?? null;
            if (!is_array($line)) throw new \RuntimeException('NATIVE_TREND_ADMISSION_REQUIRED');
            $admitted = $this->activation->admit((int)$auth['code_id'], (string)$line['username'], (string)$line['password'], $now, $device);
            if (!is_array($admitted) || (int)$admitted['id'] !== (int)$line['id']) throw new \RuntimeException('NATIVE_TREND_ADMISSION_REQUIRED');
            $admitted['_native_trend_admission'] = ['code_id'=>(int)$auth['code_id'], 'device'=>$device];
            $this->authorized = true;
            if ($first) return $this->encode(['status'=>'ACTIVE', 'message'=>'The Code is active',
                'expire'=>'The code expiration date is :- '.(($admitted['exp_date'] ?? null) === null ? 'Unlimited' : date('d-m-Y H-i-sa', (int)$admitted['exp_date'])),
                'user_agent'=>'iptv.AGENT1.0', 'code_id'=>(int)$auth['code_id'], 'user'=>$admitted['username'], 'password'=>$admitted['password']]);
            return $this->encode($this->projection->content($request, $admitted));
        } catch (\Throwable) {
            $this->authorized = false;
            return $this->encode(['status'=>101, 'message'=>'Invalid or unavailable activation request.']);
        }
    }
}
