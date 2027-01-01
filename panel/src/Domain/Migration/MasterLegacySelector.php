<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** V1 code/MAC/serial selection inside one server-bound source, never across sources. */
final class MasterLegacySelector {
    public function __construct(private readonly \PDO $pdo,private readonly ?array $allowedPools=null) {
        if($allowedPools!==null&&(!array_is_list($allowedPools)||array_filter($allowedPools,static fn($id)=>!is_int($id)||$id<1)))throw new \InvalidArgumentException('INVALID_IMPORTED_POOL_SCOPE');
    }
    private static function emptyFamily(mixed $v): bool {return in_array($v,[null,'','[]',[]],true);}
    private static function families(mixed $value): array {
        if(self::emptyFamily($value))return [];
        if(is_string($value)){try{$value=json_decode($value,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){return [];}}
        if(!is_array($value)||!array_is_list($value))return [];
        foreach($value as $v)if(!is_string($v)&&!is_int($v))return [];
        return array_map('strval',$value);
    }
    /** Returns exact stored bytes only to the trusted activation adapter. */
    public function resolve(string $contextId,string $requestCode,array $claims): ?string {
        $q=$this->pdo->prepare('SELECT import_scope,source_namespace,profile FROM horus_master_activation_contexts WHERE context_id=? AND enabled=1');$q->execute([$contextId]);$context=$q->fetch(\PDO::FETCH_ASSOC);
        if(!$context||$context['profile']!=='master_v1')return null;
        $lookup=$this->pdo->prepare('SELECT r.source_id,r.activation_code,r.source_body,r.source_sha,c.body,c.body_sha FROM horus_migration_code_records r JOIN horus_master_activation_contracts c ON c.import_scope=r.import_scope AND c.source_namespace=r.source_namespace AND c.source_id=r.source_id WHERE r.import_scope=? AND r.source_namespace=? AND r.activation_code=CAST(? AS BINARY) LIMIT 3');
        $find=function(array $values,string $kind)use($lookup,$context,$requestCode):?string{
            $matches=[];
            foreach(array_unique($values) as $value){
                if(!is_string($value)||$value===''||strlen($value)>255)continue;
                $lookup->execute([$context['import_scope'],$context['source_namespace'],$value]);
                foreach($lookup->fetchAll(\PDO::FETCH_ASSOC) as $r){
                    if(!hash_equals($r['source_sha'],hash('sha256',$r['source_body'],true))||!hash_equals($r['body_sha'],hash('sha256',$r['body'],true)))throw new \RuntimeException('SOURCE_INTEGRITY_REVIEW');
                    $contract=json_decode($r['body'],true,64,JSON_THROW_ON_ERROR);$pool=$contract['raw_pool']??null;if(!is_array($pool))continue;
                    if($this->allowedPools!==null&&!in_array((int)($pool['id']??0),$this->allowedPools,true))continue;
                    $type=$pool['type']??0;$families=self::families($pool['unicode']??null);
                    $normal=(string)$type==='0'||self::emptyFamily($pool['unicode']??null);
                    $eligible=$kind==='normal'?$normal:(!$normal&&in_array($requestCode,$families,true)&&(string)$type===($kind==='mac'?'1':'2'));
                    if($eligible)$matches[$r['source_id']]=$r['activation_code'];
                }
            }
            if(count($matches)>1)throw new \RuntimeException('AMBIGUOUS_SOURCE_RECORD');
            return $matches?reset($matches):null;
        };
        // Preserve the original protocol's explicit-code, serial, MAC priority.
        foreach([$requestCode,$claims['serial']??'',$claims['mac']??''] as $value){$answer=$find([$value],'normal');if($answer!==null)return $answer;}
        $mac=(string)($claims['mac']??'');$macValues=[$mac];
        if(preg_match('/^[a-f0-9]{12}$/D',$mac)){$colon=implode(':',str_split($mac,2));$macValues=[$mac,strtoupper($mac),$colon,strtoupper($colon)];}
        $answer=$find($macValues,'mac');if($answer!==null)return $answer;
        $serial=(string)($claims['serial']??'');return $find([$serial,strtoupper($serial)],'serial');
    }
}
