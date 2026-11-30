<?php
declare(strict_types=1);

/** Shared, dependency-free protocol for the optional hosted management UI. */
final class HorusConnectError extends RuntimeException {
    public function __construct(public readonly int $status, string $code) { parent::__construct($code); }
}

final class HorusConnectProtocol {
    public const PATH = '/horus-connect/v1/rpc';
    public const MAX_BODY = 1048576;
    public const OPERATIONS = ['session.status','streams.list','streams.options','streams.detail','streams.save','streams.control','streams.delete','streams.preview','sources.probe','catalog.status','catalog.search','catalog.channel','catalog.refresh','import.review','import.apply'];
    public const WRITES = ['streams.save','streams.control','streams.delete','catalog.refresh','import.apply'];

    public static function json(array $data): string { return json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
    public static function directory(string $path): void {
        if (!is_dir($path) && !mkdir($path,0700,true) && !is_dir($path)) throw new HorusConnectError(503,'STATE_UNAVAILABLE');
        if (is_link($path)) throw new HorusConnectError(503,'STATE_UNAVAILABLE');
        chmod($path,0700);
    }
    public static function load(string $file): array {
        if (!is_file($file) || is_link($file) || (fileperms($file)&0077)!==0) throw new HorusConnectError(503,'PRIVATE_CONFIG_REQUIRED');
        $data=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new HorusConnectError(503,'PRIVATE_CONFIG_REQUIRED');
        return $data;
    }
    public static function write(string $file,array $data): void {
        self::directory(dirname($file)); $tmp=$file.'.'.bin2hex(random_bytes(8));
        $handle=fopen($tmp,'x'); if (!$handle) throw new HorusConnectError(503,'STATE_UNAVAILABLE');
        chmod($tmp,0600); fwrite($handle,self::json($data)); fflush($handle); fclose($handle);
        if (!rename($tmp,$file)) {unlink($tmp);throw new HorusConnectError(503,'STATE_UNAVAILABLE');}
    }
    public static function signature(string $key,string $id,string $time,string $nonce,string $ip,string $body): string {
        return hash_hmac('sha256',implode("\n",['HORUS-CONNECT-V1','POST',self::PATH,$id,$time,$nonce,$ip,hash('sha256',$body)]),$key);
    }
    /** All browser identity fields are covered by the signature. No forwarded header is trusted implicitly. */
    public static function authenticate(array $server,string $body,array $grants,string $state,?int $now=null): array {
        $now??=time(); $id=$server['HTTP_X_HORUS_KEY']??'';$stamp=$server['HTTP_X_HORUS_TIME']??'';
        $nonce=$server['HTTP_X_HORUS_NONCE']??'';$ip=$server['HTTP_X_HORUS_CLIENT']??'';$sig=$server['HTTP_X_HORUS_SIGNATURE']??'';
        if (!preg_match('/^[a-f0-9]{24}$/D',$id) || !ctype_digit($stamp) || abs($now-(int)$stamp)>300 || !preg_match('/^[a-f0-9]{32}$/D',$nonce) || !filter_var($ip,FILTER_VALIDATE_IP) || !preg_match('/^[a-f0-9]{64}$/D',$sig)) throw new HorusConnectError(401,'INVALID_SIGNATURE');
        $grant=$grants[$id]??null;
        if (!is_array($grant) || empty($grant['enabled']) || (isset($grant['expires']) && (int)$grant['expires']<=$now) || !preg_match('/^[a-f0-9]{64}$/D',(string)($grant['secret']??''))) throw new HorusConnectError(401,'INVALID_SIGNATURE');
        $expected=self::signature($grant['secret'],$id,$stamp,$nonce,$ip,$body);
        if (!hash_equals($expected,$sig)) throw new HorusConnectError(401,'INVALID_SIGNATURE');
        self::directory($state.'/nonces/'.$id);
        $file=$state.'/nonces/'.$id.'/'.$nonce;
        $handle=@fopen($file,'x'); if (!$handle) throw new HorusConnectError(409,'REPLAYED_REQUEST');
        chmod($file,0600); fwrite($handle,(string)$now); fclose($handle);
        // A small directory per integration, bounded by the five-minute replay window.
        foreach (glob($state.'/nonces/'.$id.'/*')?:[] as $old) if (filemtime($old)<$now-600) @unlink($old);
        $grant['key_id']=$id;$grant['client_ip']=$ip;return $grant;
    }
    public static function request(string $body): array {
        if (strlen($body)>self::MAX_BODY) throw new HorusConnectError(413,'REQUEST_TOO_LARGE');
        try {$r=json_decode($body,true,24,JSON_THROW_ON_ERROR);} catch (JsonException) {throw new HorusConnectError(400,'INVALID_JSON');}
        if (!is_array($r) || !in_array($r['operation']??null,self::OPERATIONS,true) || !is_array($r['params']??null) || !preg_match('/^[a-f0-9-]{36}$/D',(string)($r['request_id']??''))) throw new HorusConnectError(400,'INVALID_REQUEST');
        return $r;
    }
    public static function authorize(array $grant,string $op): void {
        if (!in_array($op,$grant['operations']??[],true)) throw new HorusConnectError(403,'OPERATION_FORBIDDEN');
    }
    /** Serialize writes per grant. An interrupted mutation remains uncertain, never executed twice. */
    public static function execute(string $state,string $key,array $request,callable $handler): array {
        if (!in_array($request['operation'],self::WRITES,true)) return $handler();
        $dir=$state.'/results/'.$key;self::directory($dir);
        $lock=fopen($dir.'/lock','c');chmod($dir.'/lock',0600);
        if (!$lock || !flock($lock,LOCK_EX)) throw new HorusConnectError(503,'STATE_UNAVAILABLE');
        try {
            $file=$dir.'/'.$request['request_id'].'.json';$hash=hash('sha256',self::json($request));
            if (is_file($file)) {
                $cached=self::load($file);
                if (!hash_equals($cached['hash'],$hash)) throw new HorusConnectError(409,'IDEMPOTENCY_CONFLICT');
                if (!isset($cached['result'])) throw new HorusConnectError(409,'RESULT_UNCERTAIN_REVIEW_STATE');
                return $cached['result'];
            }
            self::write($file,['hash'=>$hash,'created'=>time()]);
            // Only callers with a fresh signature and current grant/actor permissions reach here.
            $result=$handler();self::write($file,['hash'=>$hash,'created'=>time(),'result'=>$result]);return $result;
        } finally {flock($lock,LOCK_UN);fclose($lock);}
    }
}
