<?php
declare(strict_types=1);

/** Stateless machine API entry. Unmatched requests never consume their body. */
final class HorusResellerApiListener {
    public const PATH = '/api/reseller/v1';
    public const MAX_BODY = 32768;
    private const ACTIONS = ['capabilities','me','packages','codes','issue_codes'];

    public static function matches(array $server): bool {
        return parse_url((string)($server['REQUEST_URI'] ?? ''), PHP_URL_PATH) === self::PATH;
    }
    public static function error(int $status, string $code, string $message): array {
        return self::answer($status, ['ok'=>false,'error'=>['code'=>$code,'message'=>$message]]);
    }
    public static function answer(int $status, array $payload): array {
        return ['status'=>$status,'headers'=>['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store',
            'X-Content-Type-Options'=>'nosniff'], 'body'=>json_encode($payload, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)];
    }
    private static function query(string $query): array {
        if (strlen($query)>8192) throw new RuntimeException('INVALID_REQUEST');
        $output=[];
        foreach (explode('&',$query) as $pair) {
            if ($pair==='') continue;
            [$key,$value]=array_pad(explode('=',$pair,2),2,'');$key=urldecode($key);$value=urldecode($value);
            if (!preg_match('/^[a-z_]{1,32}$/D',$key)||array_key_exists($key,$output)
                ||strlen($value)>256||preg_match('/[\x00-\x1f\x7f]/',$value)) throw new RuntimeException('INVALID_REQUEST');
            $output[$key]=$value;
        }
        return $output;
    }
    private static function json(string $body): array {
        try {$object=json_decode($body,false,8,JSON_THROW_ON_ERROR);} catch (Throwable) {throw new RuntimeException('INVALID_JSON');}
        if (!$object instanceof stdClass) throw new RuntimeException('INVALID_JSON');
        $data=get_object_vars($object);
        foreach ($data as $key=>$value) if (!is_string($key)||!preg_match('/^[a-z_]{1,32}$/D',$key)
            ||!(is_string($value)||is_int($value)||is_bool($value)||$value===null)
            ||is_string($value)&&(strlen($value)>256||preg_match('/[\x00-\x1f\x7f]/',$value))) throw new RuntimeException('INVALID_REQUEST');
        // Tokenize complete strings so escaped keys cannot hide duplicates and
        // strings containing punctuation are never treated as structural JSON.
        preg_match_all('~"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]|[^\s{}\[\]:,"]+~s',$body,$found);
        $seen=[];$tokens=$found[0];
        for ($index=1;$index<count($tokens)-1;$index+=4) {
            try {$key=json_decode($tokens[$index],true,8,JSON_THROW_ON_ERROR);} catch (Throwable) {throw new RuntimeException('INVALID_JSON');}
            if (!is_string($key)||isset($seen[$key])) throw new RuntimeException('DUPLICATE_FIELD');
            $seen[$key]=true;
        }
        return $data;
    }
    private static function number(mixed $value,int $minimum,int $maximum): int {
        if (!(is_int($value)||is_string($value)&&preg_match('/^[0-9]{1,9}$/D',$value))
            ||$value<$minimum||$value>$maximum) throw new RuntimeException('INVALID_REQUEST');
        return (int)$value;
    }
    /** $dispatch is entered only for this exact path and a bounded request. */
    public static function route(array $server, callable $readBody, callable $dispatch): ?array {
        if (!self::matches($server)) return null;
        $scheme=$server['HORUS_ACTIVATION_PUBLIC_SCHEME']??null;
        if ($scheme===null) {
            require_once __DIR__.'/ActivationPublicListener.php';
            $server=HorusActivationPublicListener::resolve($server);$scheme=$server['HORUS_ACTIVATION_PUBLIC_SCHEME'];
        }
        if ($scheme!=='https') return self::error(403,'HTTPS_REQUIRED','HTTPS is required.');
        $method=$server['REQUEST_METHOD']??'GET';
        if (!in_array($method,['GET','POST'],true)) {
            $answer=self::error(405,'METHOD_NOT_ALLOWED','Use GET or POST.');$answer['headers']['Allow']='GET, POST';return $answer;
        }
        $primary=(string)($server['HTTP_AUTHORIZATION']??'');$alternate=(string)($server['REDIRECT_HTTP_AUTHORIZATION']??'');
        if ($primary!==''&&$alternate!==''&&!hash_equals($primary,$alternate)
            ||!empty($server['HTTP_X_API_KEY'])) return self::error(400,'CONFLICTING_CREDENTIALS','Use one Authorization bearer token.');
        $authorization=$primary!==''?$primary:$alternate;
        if (!preg_match('/^Bearer (xct_[a-f0-9]{40})$/D',$authorization,$match)) return self::error(401,'UNAUTHORIZED','A reseller bearer token is required.');
        $length=$server['CONTENT_LENGTH']??null;
        if ($length!==null&&(!is_scalar($length)||!preg_match('/^[0-9]{1,10}$/D',(string)$length))) return self::error(400,'INVALID_REQUEST','Invalid request.');
        if ($length!==null&&(int)$length>self::MAX_BODY) return self::error(413,'REQUEST_TOO_LARGE','Request body is too large.');
        try {
            $query=self::query((string)($server['QUERY_STRING']??''));
            if (array_intersect(array_keys($query),['api_key','token','access_token','authorization'])) throw new RuntimeException('CONFLICTING_CREDENTIALS');
            if ($method==='POST'&&$query) throw new RuntimeException('INVALID_REQUEST');
            if ($method==='POST'&&strtolower(trim(explode(';',(string)($server['CONTENT_TYPE']??''))[0]))!=='application/json')
                return self::error(415,'JSON_REQUIRED','Use application/json.');
            $body=$readBody();
            if (!is_string($body)) throw new RuntimeException('INVALID_REQUEST');
            if (strlen($body)>self::MAX_BODY) return self::error(413,'REQUEST_TOO_LARGE','Request body is too large.');
            if ($method==='GET'&&$body!=='') throw new RuntimeException('INVALID_REQUEST');
            $data=$method==='POST'?self::json($body):$query;
            if (array_intersect(array_keys($data),['api_key','token','access_token','authorization'])) throw new RuntimeException('CONFLICTING_CREDENTIALS');
            $action=$data['action']??'';
            if (!is_string($action)||!in_array($action,self::ACTIONS,true)) throw new RuntimeException('UNKNOWN_ACTION');
            if ($method==='GET'&&$action==='issue_codes') {
                $answer=self::error(405,'METHOD_NOT_ALLOWED','Issuing codes requires POST.');$answer['headers']['Allow']='POST';return $answer;
            }
            unset($data['action']);
            $allowed=$action==='codes'?['page','per_page','status','search']:($action==='issue_codes'?['package_id','quantity','trial']:[]);
            if (array_diff(array_keys($data),$allowed)) throw new RuntimeException('INVALID_REQUEST');
            if ($action==='codes') {
                $data['page']=self::number($data['page']??1,1,100000);
                $data['per_page']=self::number($data['per_page']??25,1,100);
                $data['status']=$data['status']??'all';$data['search']=$data['search']??'';
                if (!is_string($data['status'])||!in_array($data['status'],['all','stock','active','expired','review'],true)
                    ||!is_string($data['search'])||strlen($data['search'])>80||preg_match('/[^A-Za-z0-9_-]/',$data['search'])) throw new RuntimeException('INVALID_REQUEST');
            }
            if ($action==='issue_codes') {
                $data['package_id']=self::number($data['package_id']??null,1,2147483647);
                $data['quantity']=self::number($data['quantity']??1,1,100);$data['trial']=$data['trial']??false;
                if (!is_bool($data['trial'])) throw new RuntimeException('INVALID_REQUEST');
                $idempotency=$server['HTTP_IDEMPOTENCY_KEY']??'';
                if (!is_string($idempotency)||!preg_match('/^[A-Za-z0-9_-]{16,96}$/D',$idempotency)) throw new RuntimeException('IDEMPOTENCY_KEY_REQUIRED');
            }
            return $dispatch(['action'=>$action,'parameters'=>$data,'token'=>$match[1],
                'ip'=>(string)($server['REMOTE_ADDR']??''),'idempotency_key'=>$idempotency??'']);
        } catch (Throwable $error) {
            $code=$error->getMessage();
            if (!in_array($code,['INVALID_REQUEST','INVALID_JSON','DUPLICATE_FIELD','CONFLICTING_CREDENTIALS','UNKNOWN_ACTION','IDEMPOTENCY_KEY_REQUIRED'],true))
                return self::error(500,'INTERNAL_ERROR','The request could not be completed.');
            return self::error(400,$code,'Invalid request.');
        }
    }
    public static function emit(array $answer): void {
        http_response_code($answer['status']);foreach($answer['headers'] as $name=>$value)header($name.': '.$value);echo $answer['body'];
    }
}
