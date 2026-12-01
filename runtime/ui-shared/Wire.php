<?php
declare(strict_types=1);
namespace Horus\Ui;

final class Wire {
    public const PATH='/horus-connect/v2/runtime';
    public const UPGRADE='horus-ui-core-v1';
    public const MAX_FRAME=67108864;
    public static function signature(string $secret,string $id,string $stamp,string $nonce,string $client,string $session,string $origin): string {
        return hash_hmac('sha256',implode("\n",['HORUS-UI-CORE-V1','GET',self::PATH,$id,$stamp,$nonce,$client,$session,$origin]),$secret);
    }
    public static function value(mixed $value,?callable $object=null,int $depth=0): mixed {
        if($depth>48)throw new \UnexpectedValueException('VALUE_DEPTH');
        if($value===null||is_bool($value)||is_int($value)||is_float($value)&&is_finite($value))return $value;
        if(is_string($value))return preg_match('//u',$value)===1&&!preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$value)?$value:['$horus'=>'bytes','value'=>base64_encode($value)];
        if(is_array($value)) {
            if(array_key_exists('$horus',$value)) {
                $entries=[];foreach($value as $key=>$item)$entries[]=[self::value($key,$object,$depth+1),self::value($item,$object,$depth+1)];
                return ['$horus'=>'map','entries'=>$entries];
            }
            $result=[];foreach($value as $key=>$item)$result[$key]=self::value($item,$object,$depth+1);return $result;
        }
        if($value instanceof \stdClass)return ['$horus'=>'object','value'=>self::value((array)$value,$object,$depth+1)];
        if((is_object($value)||is_resource($value))&&$object!==null)return $object($value);
        throw new \UnexpectedValueException('UNSUPPORTED_WIRE_VALUE');
    }
    public static function native(mixed $value,?callable $object=null,int $depth=0): mixed {
        if($depth>48)throw new \UnexpectedValueException('VALUE_DEPTH');
        if(!is_array($value))return $value;
        if(isset($value['$horus'])) {
            if($value['$horus']==='bytes'){$decoded=base64_decode($value['value']??'',true);if($decoded===false)throw new \UnexpectedValueException('INVALID_BYTES');return $decoded;}
            if($value['$horus']==='map'){$result=[];foreach($value['entries']??[] as $pair){if(!is_array($pair)||count($pair)!==2)throw new \UnexpectedValueException('INVALID_MAP');$key=self::native($pair[0],$object,$depth+1);if(!is_int($key)&&!is_string($key))throw new \UnexpectedValueException('INVALID_MAP_KEY');$result[$key]=self::native($pair[1],$object,$depth+1);}return $result;}
            if($value['$horus']==='object')return (object)self::native($value['value']??[],$object,$depth+1);
            if($object!==null)return $object($value);
            throw new \UnexpectedValueException('UNKNOWN_WIRE_OBJECT');
        }
        $result=[];foreach($value as $key=>$item)$result[$key]=self::native($item,$object,$depth+1);return $result;
    }
    public static function exact($stream,int $bytes,bool $allowEof=false): ?string {
        $result='';while(strlen($result)<$bytes){$chunk=fread($stream,min(1048576,$bytes-strlen($result)));if($chunk===false||$chunk===''){if($allowEof&&$result===''&&feof($stream))return null;throw new \RuntimeException('DATA_LINK_CLOSED_CHECK_STATE');}$result.=$chunk;}return $result;
    }
    public static function read($stream,int $maximum=self::MAX_FRAME): ?array {
        $header=self::exact($stream,4,true);if($header===null)return null;$length=unpack('Nlength',$header)['length'];
        if($length<2||$length>min(self::MAX_FRAME,$maximum))throw new \UnexpectedValueException('FRAME_SIZE');
        $value=json_decode(self::exact($stream,$length),true,64,JSON_THROW_ON_ERROR);
        if(!is_array($value))throw new \UnexpectedValueException('FRAME_OBJECT_REQUIRED');return $value;
    }
    public static function write($stream,array $value): void {
        $data=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if(strlen($data)>self::MAX_FRAME)throw new \UnexpectedValueException('FRAME_SIZE');
        self::bytes($stream,pack('N',strlen($data)).$data);fflush($stream);
    }
    public static function bytes($stream,string $data): void {
        $offset=0;$length=strlen($data);while($offset<$length){$written=fwrite($stream,substr($data,$offset,min(1048576,$length-$offset)));if(!$written)throw new \RuntimeException('DATA_LINK_CLOSED_CHECK_STATE');$offset+=$written;}
    }
}
