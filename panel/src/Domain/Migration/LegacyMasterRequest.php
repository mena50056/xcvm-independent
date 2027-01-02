<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Known-key legacy framing only; no key discovery, context selection or activation. */
final class LegacyMasterRequest {
    private const MAX_JSON=16384;
    private const MAX_RESPONSE=4194304;
    private const MODES=['active','app_active','category','channel','movie','series','episode'];
    private const FIELDS=['mode','code','mac','sn','model','cat_id','cat_type','id','series_id','from','lenght'];
    private static function key(string $key): void {
        if($key===''||strlen($key)>1024)throw new \RuntimeException('LEGACY_MASTER_CONFIGURED_KEY');
    }
    private static function xorBytes(string $data,string $key): string {
        $length=strlen($data);return $length===0?'':$data^substr(str_repeat($key,intdiv($length+strlen($key)-1,strlen($key))),0,$length);
    }
    /** Only the trusted legacy profile uses LOCAL's missing-input response. */
    public static function missingEnvelope(array $query,array $form,string $contentType,string $body): bool {
        if(strlen($body)>32768)return false;
        foreach([$query,$form] as $input)if(array_key_exists('json',$input)&&$input['json']!==null)return false;
        $type=strtolower(trim(explode(';',$contentType,2)[0]));
        if((str_contains($type,'/json')||str_contains($type,'+json'))&&trim($body)!==''){
            try{$outer=json_decode($body,false,4,JSON_THROW_ON_ERROR);}catch(\JsonException){return false;}
            if(!$outer instanceof \stdClass)return false;
            if(property_exists($outer,'json')&&$outer->json!==null)return false;
        }
        return true;
    }
    /** Laravel's legacy input('json') accepted query, form and JSON envelopes. */
    public static function payload(array $query,array $form,string $contentType,string $body): string {
        if(strlen($body)>32768)throw new \RuntimeException('LEGACY_MASTER_ENVELOPE');
        $values=[];
        foreach([$query,$form] as $input)if(array_key_exists('json',$input)){
            if(!is_string($input['json']))throw new \RuntimeException('LEGACY_MASTER_ENVELOPE');
            $values[]=$input['json'];
        }
        $type=strtolower(trim(explode(';',$contentType,2)[0]));
        if((str_contains($type,'/json')||str_contains($type,'+json'))&&trim($body)!==''){
            // One string key/value permits JSON escapes without ambiguous duplicates.
            if(!preg_match('~^\s*\{\s*"(?:\\\\.|[^"\\\\])*"\s*:\s*"(?:\\\\.|[^"\\\\])*"\s*\}\s*$~sD',$body))throw new \RuntimeException('LEGACY_MASTER_ENVELOPE');
            try{$outer=json_decode($body,true,4,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new \RuntimeException('LEGACY_MASTER_ENVELOPE');}
            if(!is_array($outer)||count($outer)!==1||!is_string($outer['json']??null))throw new \RuntimeException('LEGACY_MASTER_ENVELOPE');
            $values[]=$outer['json'];
        }
        if(!$values||$values[0]===''||strlen($values[0])>4*intdiv(self::MAX_JSON+2,3))throw new \RuntimeException('LEGACY_MASTER_ENVELOPE');
        foreach($values as $value)if($value!==$values[0])throw new \RuntimeException('LEGACY_MASTER_ENVELOPE');
        return $values[0];
    }
    public static function parseEncoded(string $encoded,string $configuredKey): array {
        self::key($configuredKey);
        if($encoded===''||strlen($encoded)>4*intdiv(self::MAX_JSON+2,3)||strlen($encoded)%4!==0||!preg_match('~^[A-Za-z0-9!)]*\({0,2}$~D',$encoded))throw new \RuntimeException('LEGACY_MASTER_BASE64');
        $base64=strtr($encoded,['!'=>'+',')'=>'/','('=>'=']);$cipher=base64_decode($base64,true);
        if($cipher===false||base64_encode($cipher)!==$base64||strlen($cipher)>self::MAX_JSON)throw new \RuntimeException('LEGACY_MASTER_BASE64');
        $json=self::xorBytes($cipher,$configuredKey);
        try{$object=json_decode($json,false,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new \RuntimeException('LEGACY_MASTER_JSON');}
        if(!$object instanceof \stdClass)throw new \RuntimeException('LEGACY_MASTER_OBJECT');
        $request=get_object_vars($object);
        foreach($request as $field=>$value){
            if(!is_string($field)||!in_array($field,self::FIELDS,true))throw new \RuntimeException('LEGACY_MASTER_FIELD');
            if(!is_string($value)&&!is_int($value))throw new \RuntimeException('LEGACY_MASTER_TYPE');
            if(is_string($value)&&(strlen($value)>512||preg_match('/\p{Cc}/u',$value)))throw new \RuntimeException('LEGACY_MASTER_VALUE');
            if(in_array($field,['cat_id','id','series_id','from','lenght'],true)&&(!preg_match('/^[0-9]{1,20}$/D',(string)$value)))throw new \RuntimeException('LEGACY_MASTER_SELECTOR');
            if(!in_array($field,['cat_id','id','series_id','from','lenght'],true)&&!is_string($value)&&!($field==='code'&&is_int($value)))throw new \RuntimeException('LEGACY_MASTER_TYPE');
        }
        foreach(['mode','code','mac','sn'] as $field)if(!array_key_exists($field,$request))throw new \RuntimeException('LEGACY_MASTER_REQUIRED');
        if(!in_array($request['mode'],self::MODES,true))throw new \RuntimeException('LEGACY_MASTER_MODE');
        if(is_int($request['code'])?$request['code']<0:($request['code']===''||strlen($request['code'])>255))throw new \RuntimeException('LEGACY_MASTER_CODE');
        // All accepted values are flat scalars. Tokenize strings atomically so escaped
        // property names are compared after decoding, including duplicate JSON keys.
        preg_match_all('~"(?:\\\\.|[^"\\\\])*"|[{}\[\]:,]|[^\s{}\[\]:,"]+~s',$json,$tokens);
        $seen=[];$tokens=$tokens[0];
        for($i=1;$i<count($tokens)-1;$i+=4){
            try{$field=json_decode($tokens[$i],true,8,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new \RuntimeException('LEGACY_MASTER_JSON');}
            if(!is_string($field)||isset($seen[$field]))throw new \RuntimeException('LEGACY_MASTER_DUPLICATE_FIELD');
            $seen[$field]=true;
        }
        return $request;
    }
    private static function responseTree(mixed $value,int $depth=0): void {
        if($depth>32)throw new \RuntimeException('LEGACY_MASTER_RESPONSE');
        if(is_array($value)){foreach($value as $child)self::responseTree($child,$depth+1);return;}
        if($value!==null&&!is_scalar($value)||is_float($value)&&!is_finite($value))throw new \RuntimeException('LEGACY_MASTER_RESPONSE');
    }
    /** The original controller returns raw XOR(JSON), not Base64, in responses. */
    public static function encodeResponse(array $response,string $configuredKey,int $maximumBytes=self::MAX_RESPONSE): string {
        // Only server-selected profiles may enlarge responses; request parsing is unchanged.
        if(!in_array($maximumBytes,[self::MAX_RESPONSE,33554432],true))throw new \RuntimeException('LEGACY_MASTER_RESPONSE_LIMIT');
        self::key($configuredKey);self::responseTree($response);
        try{$json=json_encode($response,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new \RuntimeException('LEGACY_MASTER_RESPONSE');}
        if(strlen($json)>$maximumBytes)throw new \RuntimeException('LEGACY_MASTER_RESPONSE_SIZE');
        return self::xorBytes($json,$configuredKey);
    }
}
