<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Lossless migration evidence only. This class never redeems a code or changes a line. */
final class MasterCodeRecords {
    private const TABLE='horus_migration_code_records';
    private const BINDINGS='horus_migration_code_bindings';
    private const NAMESPACES=['code_active','code_grand'];
    public function __construct(private readonly \PDO $pdo,private readonly string $importScope) {
        self::mysql($pdo);
        if(!preg_match('/^[a-f0-9]{64}$/D',$importScope))throw new \RuntimeException('MASTER_RECORD_SCOPE');
    }
    private static function mysql(\PDO $pdo): void {
        if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')throw new \RuntimeException('MASTER_RECORD_MYSQL_REQUIRED');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
    }
    /** Explicit setup only: MySQL DDL must not implicitly commit a caller's transaction. */
    public static function createSchema(\PDO $pdo): void {
        self::mysql($pdo);
        if($pdo->inTransaction())throw new \RuntimeException('MASTER_RECORD_DDL_TRANSACTION');
        $pdo->exec('CREATE TABLE IF NOT EXISTS `'.self::TABLE.'` (
            import_scope CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_namespace VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_ordinal BIGINT UNSIGNED NOT NULL, activation_code VARBINARY(255) NULL,
            source_body LONGBLOB NOT NULL, source_sha BINARY(32) NOT NULL,
            original_expiry_json BLOB NOT NULL, canonical_expiry_json BLOB NOT NULL,
            native_subscriber_id INT UNSIGNED NULL, native_activation_id INT UNSIGNED NULL,
            review_reasons_json MEDIUMTEXT NOT NULL,
            PRIMARY KEY(import_scope,source_namespace,source_id),
            KEY idx_master_record_code(import_scope,activation_code,source_namespace)
        ) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE IF NOT EXISTS `'.self::BINDINGS.'` (
            import_scope CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_namespace VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_field VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            element_ordinal INT NOT NULL, value_json LONGBLOB NOT NULL,
            PRIMARY KEY(import_scope,source_namespace,source_id,source_field,element_ordinal)
        ) ENGINE=InnoDB');
    }
    private static function json(mixed $value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);}
    private static function envelope(array $row,string $key): array {return ['present'=>array_key_exists($key,$row),'value'=>$row[$key]??null];}
    private static function sourceId(mixed $id): ?string {
        if(!is_string($id)&&!is_int($id))return null;
        $id=(string)$id;return preg_match('/^(?=[0-9]*[1-9])[0-9]{1,20}$/D',$id)?$id:null;
    }
    private static function nativeId(mixed $id): ?int {
        if($id===null)return null;
        if((!is_int($id)&&!is_string($id))||!preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id)||(float)$id>4294967295)throw new \RuntimeException('MASTER_RECORD_MAPPING');
        return (int)$id;
    }
    /** Comparison is diagnostic only: both original date representations remain separately stored. */
    private static function dateKey(mixed $value): ?string {
        if($value===null||$value===''||$value===0||$value==='0')return 'none';
        if(is_int($value)&&$value>0||is_string($value)&&ctype_digit($value)){$digits=ltrim((string)$value,'0');return $digits===''?'none':'epoch:'.$digits;}
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/D',$value))return null;
        $parts=date_parse($value);if($parts['warning_count']||$parts['error_count'])return null;
        try{$date=new \DateTimeImmutable($value,new \DateTimeZone('UTC'));$fraction=rtrim($date->format('u'),'0');return 'epoch:'.$date->getTimestamp().($fraction===''?'':'.'.$fraction);}catch(\Exception){return null;}
    }
    /**
     * records: {source_namespace,source_ordinal,source_body}; body is the unchanged staged JSON.
     * subscriberMap[source user id]: {native_id,source_expiry}; aliases[namespace:source id]: native code id.
     * A caller-owned transaction is mandatory; no begin/commit/rollback occurs here.
     */
    public function ingest(iterable $records,array $subscriberMap=[],array $nativeAliases=[]): array {
        if(!$this->pdo->inTransaction())throw new \RuntimeException('MASTER_RECORD_TRANSACTION_REQUIRED');
        $insert=$this->pdo->prepare('INSERT INTO `'.self::TABLE.'` VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        $existing=$this->pdo->prepare('SELECT source_ordinal,activation_code,source_body,source_sha,original_expiry_json,canonical_expiry_json,native_subscriber_id,native_activation_id,review_reasons_json FROM `'.self::TABLE.'` WHERE import_scope=? AND source_namespace=? AND source_id=?');
        $binding=$this->pdo->prepare('INSERT INTO `'.self::BINDINGS.'` VALUES(?,?,?,?,?,?)');
        $existingBindings=$this->pdo->prepare('SELECT source_field,element_ordinal,value_json FROM `'.self::BINDINGS.'` WHERE import_scope=? AND source_namespace=? AND source_id=?');
        $lineExists=$this->pdo->prepare('SELECT id FROM `lines` WHERE id=?');$knownLines=[];
        $aliasLookup=$this->pdo->prepare('SELECT activation_code,subscriber_id FROM activation_codes WHERE id=?');
        $verifyLine=static function(int $id)use($lineExists,&$knownLines):void{if(isset($knownLines[$id]))return;$lineExists->execute([$id]);if($lineExists->fetchColumn()===false)throw new \RuntimeException('MASTER_RECORD_NATIVE_LINE_MISSING');$knownLines[$id]=true;};
        $counts=['records'=>0,'inserted'=>0,'existing'=>0,'bindings'=>0,'native_aliases'=>0,'subscriber_links'=>0,'expiry_conflicts'=>0];
        foreach($records as $record){
            $ns=$record['source_namespace']??null;$ordinal=$record['source_ordinal']??null;$body=$record['source_body']??null;
            if(!in_array($ns,self::NAMESPACES,true)||(!is_int($ordinal)&&!is_string($ordinal))||!preg_match('/^[0-9]{1,19}$/D',(string)$ordinal)||!is_string($body))throw new \RuntimeException('MASTER_RECORD_INPUT');
            $raw=json_decode($body,true,512,JSON_THROW_ON_ERROR);if(!is_array($raw)||array_is_list($raw)||($id=self::sourceId($raw['id']??null))===null)throw new \RuntimeException('MASTER_RECORD_SOURCE_ID');
            $reasons=['LEGACY_REDEMPTION_UNSUPPORTED'];$code=$raw['code']??null;
            if(!is_string($code)){if(is_int($code))$code=(string)$code;else $code=null;$reasons[]='CODE_VALUE_NOT_STRING';}
            if($code!==null&&strlen($code)>255){$code=null;$reasons[]='CODE_VALUE_TOO_LONG';}
            if($code===null||!preg_match('/^[A-Za-z0-9]{6,50}$/D',$code))$reasons[]='CODE_FORMAT_REVIEW';
            $uid=$raw['user_id']??null;$nativeSubscriber=null;$canonical=['present'=>false,'value'=>null];
            $unused=$uid===null||$uid===''||$uid===0||is_string($uid)&&preg_match('/^0+$/D',$uid)===1;
            if(!$unused){
                $sourceUid=self::sourceId($uid);
                if($sourceUid===null)$reasons[]='SOURCE_SUBSCRIBER_ID_INVALID';
                elseif(!array_key_exists($sourceUid,$subscriberMap))$reasons[]='SOURCE_SUBSCRIBER_MISSING';
                else{
                    $map=$subscriberMap[$sourceUid];if(!is_array($map)||!array_key_exists('native_id',$map))throw new \RuntimeException('MASTER_RECORD_MAPPING');
                    $nativeSubscriber=self::nativeId($map['native_id']);if($nativeSubscriber===null)throw new \RuntimeException('MASTER_RECORD_MAPPING');$verifyLine($nativeSubscriber);$canonical=self::envelope($map,'source_expiry');
                    $originalKey=self::dateKey($raw['expire_date']??null);$canonicalKey=self::dateKey($canonical['value']);
                    if($originalKey===null||$canonicalKey===null)$reasons[]='SOURCE_EXPIRY_UNPARSEABLE';
                    elseif($originalKey!=='none'&&$originalKey!==$canonicalKey)$reasons[]='SUBSCRIBER_EXPIRY_CONFLICT';
                }
            }
            if($unused&&(!empty($raw['active'])||!empty($raw['start_date'])||!empty($raw['expire_date'])))$reasons[]='SOURCE_SUBSCRIBER_MISSING';
            $nativeAlias=self::nativeId($nativeAliases[$ns.':'.$id]??null);
            if($nativeAlias!==null){$aliasLookup->execute([$nativeAlias]);$alias=$aliasLookup->fetch(\PDO::FETCH_ASSOC);if(!$alias||$code===null||$alias['activation_code']!==$code)throw new \RuntimeException('MASTER_RECORD_NATIVE_ALIAS_MISMATCH');$aliasLine=self::nativeId($alias['subscriber_id']);if($aliasLine===null||$nativeSubscriber!==null&&$aliasLine!==$nativeSubscriber)throw new \RuntimeException('MASTER_RECORD_NATIVE_ALIAS_MISMATCH');$verifyLine($aliasLine);}
            if(!empty($raw['protocol']))$reasons[]='SOURCE_PROTOCOL_REQUIRES_COMPATIBILITY';
            $bindings=[];
            foreach($raw as $field=>$value){
                if(!is_string($field)||!preg_match('/mac|serial|^device_ids?$/i',$field))continue;
                if(strlen($field)>128)throw new \RuntimeException('MASTER_RECORD_BINDING_FIELD');
                $bindings[]=[$field,-1,self::json($value)];$elements=$value;
                if(is_string($value)){try{$decoded=json_decode($value,true,512,JSON_THROW_ON_ERROR);if(is_array($decoded))$elements=$decoded;}catch(\JsonException){}}
                if(is_array($elements)&&array_is_list($elements))foreach($elements as $n=>$element)$bindings[]=[$field,$n,self::json($element)];
                if(!in_array($value,[null,'','[]','{}','null',[]],true))$reasons[]='SOURCE_BINDINGS_REQUIRES_COMPATIBILITY';
            }
            $reasons=array_values(array_unique($reasons));sort($reasons);
            $original=self::json(['expire_date'=>self::envelope($raw,'expire_date'),'start_date'=>self::envelope($raw,'start_date')]);$canonical=self::json($canonical);$review=self::json($reasons);$sha=hash('sha256',$body,true);
            $args=[$this->importScope,$ns,$id,(string)$ordinal,$code,$body,$sha,$original,$canonical,$nativeSubscriber,$nativeAlias,$review];
            try{$insert->execute($args);$new=true;}
            catch(\PDOException $e){
                if((int)($e->errorInfo[1]??0)!==1062)throw $e;
                $existing->execute([$this->importScope,$ns,$id]);$old=$existing->fetch(\PDO::FETCH_ASSOC);
                $wanted=['source_ordinal'=>(string)$ordinal,'activation_code'=>$code,'source_body'=>$body,'source_sha'=>$sha,'original_expiry_json'=>$original,'canonical_expiry_json'=>$canonical,'native_subscriber_id'=>$nativeSubscriber,'native_activation_id'=>$nativeAlias,'review_reasons_json'=>$review];
                foreach($wanted as $key=>$value)if(!$old||($old[$key]===null?null:(string)$old[$key])!==($value===null?null:(string)$value))throw new \RuntimeException('MASTER_RECORD_SOURCE_CHANGED',0,$e);
                $expectedBindings=[];foreach($bindings as [$field,$n,$value])$expectedBindings[self::json([$field,$n])]=$value;
                $existingBindings->execute([$this->importScope,$ns,$id]);
                $bindingsChanged=false;while($oldBinding=$existingBindings->fetch(\PDO::FETCH_ASSOC)){$key=self::json([$oldBinding['source_field'],(int)$oldBinding['element_ordinal']]);if(!array_key_exists($key,$expectedBindings)||$expectedBindings[$key]!==$oldBinding['value_json'])$bindingsChanged=true;unset($expectedBindings[$key]);}
                if($bindingsChanged||$expectedBindings)throw new \RuntimeException('MASTER_RECORD_SOURCE_CHANGED',0,$e);
                $new=false;
            }
            if($new)foreach($bindings as [$field,$n,$value])$binding->execute([$this->importScope,$ns,$id,$field,$n,$value]);
            $counts['records']++;$counts[$new?'inserted':'existing']++;$counts['bindings']+=count($bindings);$counts['native_aliases']+=(int)($nativeAlias!==null);$counts['subscriber_links']+=(int)($nativeSubscriber!==null);$counts['expiry_conflicts']+=(int)in_array('SUBSCRIBER_EXPIRY_CONFLICT',$reasons,true);
        }
        return $counts;
    }
    /** Returns identifiers and diagnostic flags only; never a credential or redemption authority. */
    public function resolve(string $code,?string $namespace=null): array {
        $base=['redemption_supported'=>false,'native_api_unchanged'=>true];
        if($namespace!==null&&!in_array($namespace,self::NAMESPACES,true))return $base+['status'=>'SOURCE_NAMESPACE_INVALID'];
        if($namespace===null){
            $q=$this->pdo->prepare('SELECT source_namespace FROM `'.self::TABLE.'` WHERE import_scope=? AND activation_code=? GROUP BY source_namespace LIMIT 2');$q->execute([$this->importScope,$code]);$names=$q->fetchAll(\PDO::FETCH_COLUMN);
            if(count($names)>1)return $base+['status'=>'SOURCE_CONTEXT_REQUIRED'];
            if(!$names)return $base+['status'=>'NOT_FOUND'];$namespace=$names[0];
        }
        $q=$this->pdo->prepare('SELECT source_id,native_subscriber_id,native_activation_id,review_reasons_json FROM `'.self::TABLE.'` WHERE import_scope=? AND source_namespace=? AND activation_code=? LIMIT 2');$q->execute([$this->importScope,$namespace,$code]);$rows=$q->fetchAll(\PDO::FETCH_ASSOC);
        if(count($rows)>1)return $base+['status'=>'AMBIGUOUS_SOURCE_RECORD','source_namespace'=>$namespace];
        if(!$rows)return $base+['status'=>'NOT_FOUND'];$row=$rows[0];
        return $base+['status'=>'SOURCE_RECORD','source_namespace'=>$namespace,'source_id'=>$row['source_id'],'native_subscriber_id'=>$row['native_subscriber_id']===null?null:(int)$row['native_subscriber_id'],'native_activation_id'=>$row['native_activation_id']===null?null:(int)$row['native_activation_id'],'native_alias_metadata_only'=>$row['native_activation_id']!==null,'review_reasons'=>json_decode($row['review_reasons_json'],true,512,JSON_THROW_ON_ERROR)];
    }
}
