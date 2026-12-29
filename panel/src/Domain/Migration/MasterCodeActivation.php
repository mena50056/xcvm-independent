<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Source-scoped runtime grants. Immutable migration records and original subscribers are never updated. */
final class MasterCodeActivation {
    private const CONTEXT='horus_master_activation_contexts';
    private const CONTRACT='horus_master_activation_contracts';
    private const STATE='horus_master_activation_states';
    private const FIELDS=['member_id','bouquet_order_custom','bouquet','allowed_outputs','max_connections','is_restreamer','is_trial','is_mag','is_e2','is_stalker','is_isplock','allowed_ips','allowed_ua','pair_id','force_server_id','as_number','isp_desc','forced_country','bypass_ua','package_id','is_activecode'];
    public function __construct(private readonly \PDO $pdo) {
        if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')throw new \RuntimeException('MASTER_ACTIVATION_MYSQL_REQUIRED');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
    }
    public static function createSchema(\PDO $pdo): void {
        if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql'||$pdo->inTransaction())throw new \RuntimeException('MASTER_ACTIVATION_DDL_TRANSACTION');
        $pdo->exec('CREATE TABLE IF NOT EXISTS `'.self::CONTEXT.'` (
            context_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            import_scope CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_namespace VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            profile VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, enabled TINYINT NOT NULL,
            UNIQUE KEY(import_scope,source_namespace)
        ) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE IF NOT EXISTS `'.self::CONTRACT.'` (
            import_scope CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_namespace VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            body LONGBLOB NOT NULL, body_sha BINARY(32) NOT NULL,
            PRIMARY KEY(import_scope,source_namespace,source_id)
        ) ENGINE=InnoDB');
        $pdo->exec('CREATE TABLE IF NOT EXISTS `'.self::STATE.'` (
            import_scope CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_namespace VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            source_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            alias_line_id INT UNSIGNED NOT NULL, start_date BIGINT NOT NULL, expiry BIGINT NULL,
            claimed_mac VARBINARY(255) NOT NULL, claimed_serial VARBINARY(255) NOT NULL,
            source_sha BINARY(32) NOT NULL, contract_sha BINARY(32) NOT NULL, alias_sha BINARY(32) NOT NULL,
            PRIMARY KEY(import_scope,source_namespace,source_id), UNIQUE KEY(alias_line_id)
        ) ENGINE=InnoDB');
    }
    public static function isRuntimeUsername(string $username): bool {return strncasecmp($username,'hmv1_',5)===0&&preg_match('/^hmv1_[a-f0-9]{24}$/iD',$username)===1;}
    private static function json(mixed $v): string {return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);}
    private function query(string $sql,array $args=[]): \PDOStatement {$q=$this->pdo->prepare($sql);$q->execute($args);return $q;}
    private function txRequired(): void {if(!$this->pdo->inTransaction())throw new \RuntimeException('MASTER_ACTIVATION_TRANSACTION_REQUIRED');}
    private static function id(string $id): bool {return preg_match('/^(?=[0-9]*[1-9])[0-9]{1,20}$/D',$id)===1;}
    private static function reference(mixed $id): ?string {return (is_int($id)||is_string($id))&&self::id((string)$id)?(string)$id:null;}
    /** Server provisioning only. The caller owns the transaction; only enabled may change on replay. */
    public function provisionContext(string $contextId,string $importScope,string $namespace,bool $enabled=true,string $profile='master_v1'): void {
        $this->txRequired();
        if(!preg_match('/^[A-Za-z0-9_-]{24,96}$/D',$contextId)||!preg_match('/^[a-f0-9]{64}$/D',$importScope)||!in_array($namespace,['code_active','code_grand'],true)||$profile!=='master_v1')throw new \RuntimeException('MASTER_ACTIVATION_CONTEXT_INPUT');
        $old=$this->query('SELECT * FROM `'.self::CONTEXT.'` WHERE context_id=? FOR UPDATE',[$contextId])->fetch(\PDO::FETCH_ASSOC);
        if($old){if($old['import_scope']!==$importScope||$old['source_namespace']!==$namespace||$old['profile']!==$profile)throw new \RuntimeException('MASTER_ACTIVATION_CONTEXT_CHANGED');$this->query('UPDATE `'.self::CONTEXT.'` SET enabled=? WHERE context_id=?',[(int)$enabled,$contextId]);}
        else $this->query('INSERT INTO `'.self::CONTEXT.'` VALUES(?,?,?,?,?)',[$contextId,$importScope,$namespace,$profile,(int)$enabled]);
        if(!$enabled){
            $aliases=$this->query('SELECT l.id,l.username FROM `'.self::STATE.'` s JOIN `lines` l ON l.id=s.alias_line_id WHERE s.import_scope=? AND s.source_namespace=? FOR UPDATE',[$importScope,$namespace])->fetchAll(\PDO::FETCH_ASSOC);
            foreach($aliases as $alias)if(self::isRuntimeUsername($alias['username']))$this->query('UPDATE `lines` SET enabled=0 WHERE id=?',[$alias['id']]);
        }
    }
    /** Immutable, server-generated evidence. No client may supply any part of this contract. */
    public function putContract(string $contextId,string $sourceId,array $contract): void {
        $this->txRequired();$ctx=$this->context($contextId);
        if(!$ctx||!self::id($sourceId)||!preg_match('/^[a-f0-9]{64}$/D',$contract['source_sha']??''))throw new \RuntimeException('MASTER_ACTIVATION_CONTRACT_INPUT');
        foreach(['raw_source_user','raw_pool','native_subscriber_id','line_template','blocked_reasons'] as $field)if(!array_key_exists($field,$contract))throw new \RuntimeException('MASTER_ACTIVATION_CONTRACT_INPUT');
        foreach(['raw_source_user','raw_pool'] as $field)if($contract[$field]!==null&&!is_array($contract[$field]))throw new \RuntimeException('MASTER_ACTIVATION_CONTRACT_INPUT');
        if($contract['native_subscriber_id']!==null&&(!is_int($contract['native_subscriber_id'])||$contract['native_subscriber_id']<1)||!is_array($contract['line_template'])||!is_array($contract['blocked_reasons'])||!array_is_list($contract['blocked_reasons']))throw new \RuntimeException('MASTER_ACTIVATION_CONTRACT_INPUT');
        foreach($contract['blocked_reasons'] as $reason)if(!is_string($reason)||!preg_match('/^[A-Z][A-Z0-9_]{0,79}$/D',$reason))throw new \RuntimeException('MASTER_ACTIVATION_CONTRACT_INPUT');
        foreach($contract['line_template'] as $field=>$value)if(!in_array($field,self::FIELDS,true)||!is_scalar($value)&&$value!==null)throw new \RuntimeException('MASTER_ACTIVATION_TEMPLATE_INPUT');
        $body=self::json($contract);$key=[$ctx['import_scope'],$ctx['source_namespace'],$sourceId];
        $old=$this->query('SELECT body,body_sha FROM `'.self::CONTRACT.'` WHERE import_scope=? AND source_namespace=? AND source_id=? FOR UPDATE',$key)->fetch(\PDO::FETCH_ASSOC);
        if($old){if($old['body']!==$body||!hash_equals($old['body_sha'],hash('sha256',$body,true)))throw new \RuntimeException('MASTER_ACTIVATION_CONTRACT_CHANGED');return;}
        $this->query('INSERT INTO `'.self::CONTRACT.'` VALUES(?,?,?,?,?)',[...$key,$body,hash('sha256',$body,true)]);
    }
    private function context(string $id): array|false {return $this->query('SELECT * FROM `'.self::CONTEXT.'` WHERE context_id=? LOCK IN SHARE MODE',[$id])->fetch(\PDO::FETCH_ASSOC);}
    private static function denied(array $reasons,string $status='SOURCE_REVIEW_REQUIRED'): array {$reasons=array_values(array_unique($reasons));sort($reasons);return ['status'=>$status,'reasons'=>$reasons];}
    private static function equal(mixed $a,mixed $b): bool {return $a===null||$b===null?$a===$b:(string)$a===(string)$b;}
    private static function aliasHash(array $line,array $template): string {
        $values=[];foreach([...self::FIELDS,'username','password','exp_date','enabled','admin_enabled','admin_notes'] as $field){
            // Native GeoIP discovery may update informational ISP data without changing access rights.
            if((int)$line['is_isplock']===0&&in_array($field,['isp_desc','as_number'],true))continue;
            $values[$field]=$line[$field]===null?null:(string)$line[$field];
        }
        // First-country locking can narrow a source-unrestricted grant; explicit source countries stay fixed.
        if(in_array($template['forced_country']??null,[null,'','ALL'],true))$values['forced_country']='SOURCE_UNRESTRICTED';
        return hash('sha256',self::json($values),true);
    }
    /** Verify the original raw fields AND every preserved binding element, not just the code index. */
    private function bindingIntegrity(array $record,array $raw): bool {
        $expected=[];
        foreach($raw as $field=>$value){
            if(!is_string($field)||!preg_match('/mac|serial|^device_ids?$/i',$field))continue;
            $expected[self::json([$field,-1])]=self::json($value);$elements=$value;
            if(is_string($value)){try{$decoded=json_decode($value,true,512,JSON_THROW_ON_ERROR);if(is_array($decoded))$elements=$decoded;}catch(\JsonException){}}
            if(is_array($elements)&&array_is_list($elements))foreach($elements as $n=>$element)$expected[self::json([$field,$n])]=self::json($element);
        }
        $q=$this->query('SELECT source_field,element_ordinal,value_json FROM horus_migration_code_bindings WHERE import_scope=? AND source_namespace=? AND source_id=?',[$record['import_scope'],$record['source_namespace'],$record['source_id']]);
        while($row=$q->fetch(\PDO::FETCH_ASSOC)){$key=self::json([$row['source_field'],(int)$row['element_ordinal']]);if(!array_key_exists($key,$expected)||$expected[$key]!==$row['value_json'])return false;unset($expected[$key]);}
        return !$expected;
    }
    private function evidence(array $ctx,array $record,int $now): array {
        $key=[$ctx['import_scope'],$ctx['source_namespace'],$record['source_id']];
        $saved=$this->query('SELECT * FROM `'.self::CONTRACT.'` WHERE import_scope=? AND source_namespace=? AND source_id=? FOR UPDATE',$key)->fetch(\PDO::FETCH_ASSOC);
        if(!$saved||!hash_equals($record['source_sha'],hash('sha256',$record['source_body'],true))||!hash_equals($saved['body_sha'],hash('sha256',$saved['body'],true)))return ['reasons'=>['SOURCE_INTEGRITY_REVIEW']];
        $raw=json_decode($record['source_body'],true,512,JSON_THROW_ON_ERROR);$contract=json_decode($saved['body'],true,512,JSON_THROW_ON_ERROR);
        if(!is_array($raw)||!is_array($contract)||($contract['source_sha']??null)!==bin2hex($record['source_sha'])||(string)($raw['id']??'')!==$record['source_id']||($raw['code']??null)!==$record['activation_code']||!$this->bindingIntegrity($record,$raw)||!self::equal($record['native_subscriber_id'],$contract['native_subscriber_id']??null))return ['reasons'=>['SOURCE_INTEGRITY_REVIEW']];
        $policy=MasterActivationPolicy::inspect($ctx['source_namespace'],$raw,$contract['raw_source_user'],$contract['raw_pool'],$now,$ctx['profile']);
        $reasons=array_merge($contract['blocked_reasons'],$policy['reasons']);$parent=null;
        if($record['native_activation_id']!==null)$reasons[]='SOURCE_NATIVE_ACTIVATION_ALIAS_REVIEW';
        $sourcePoolId=self::reference($raw['pool_id']??null);$contractPoolId=is_array($contract['raw_pool'])?self::reference($contract['raw_pool']['id']??null):null;
        if($sourcePoolId===null||$contractPoolId===null||$sourcePoolId!==$contractPoolId)$reasons[]='SOURCE_POOL_MAPPING_REVIEW';
        if($policy['state']==='bound'){
            // A companion must not multiply the still-live canonical subscriber's connection budget.
            $reasons[]='SOURCE_SHARED_SUBSCRIBER_BUDGET_REVIEW';
            $parent=$this->query('SELECT * FROM `lines` WHERE id=? FOR UPDATE',[$contract['native_subscriber_id']])->fetch(\PDO::FETCH_ASSOC);
            if(!$parent||!$contract['raw_source_user'])$reasons[]='NATIVE_SUBSCRIBER_MISSING';
            else{
                foreach(['username','password','enabled','admin_enabled'] as $field)if(!self::equal($parent[$field],$contract['raw_source_user'][$field]??null))$reasons[]='NATIVE_SUBSCRIBER_CHANGED';
                if(!self::equal($parent['exp_date'],$policy['expiry']))$reasons[]='NATIVE_SUBSCRIBER_CHANGED';
                foreach($contract['native_business_baseline']??[] as $field=>$value)if(!in_array($field,self::FIELDS,true)||!self::equal($parent[$field]??null,$value))$reasons[]='NATIVE_SUBSCRIBER_CHANGED';
                $count=$this->query('SELECT COUNT(*) FROM horus_migration_code_records WHERE import_scope=? AND native_subscriber_id=?',[$ctx['import_scope'],$parent['id']])->fetchColumn();
                if((int)$count!==1)$reasons[]='SOURCE_SUBSCRIBER_SHARED';
            }
        }elseif($contract['native_subscriber_id']!==null)$reasons[]='SOURCE_SUBSCRIBER_STATE_CONFLICT';
        return ['reasons'=>$reasons,'policy'=>$policy,'contract'=>$contract,'contract_sha'=>$saved['body_sha'],'parent'=>$parent];
    }
    private static function claims(array $claims): ?array {
        $out=[];foreach(['mac','serial'] as $field){$v=$claims[$field]??'';if(!is_string($v)||strlen($v)>255||preg_match('/[\x00-\x1f\x7f]/',$v))return null;$out[$field]=$v;}
        return $out;
    }
    private function alias(array $state,array $record,array $e,int $now): array|false {
        if(!hash_equals($state['source_sha'],$record['source_sha'])||!hash_equals($state['contract_sha'],$e['contract_sha'])||$state['expiry']!==null&&(int)$state['expiry']<=$now||$state['expiry']!==null&&(int)$state['expiry']<=(int)$state['start_date'])return false;
        if($e['policy']['state']==='bound'&&!self::equal($state['expiry'],$e['policy']['expiry']))return false;
        $line=$this->query('SELECT * FROM `lines` WHERE id=? FOR UPDATE',[$state['alias_line_id']])->fetch(\PDO::FETCH_ASSOC);
        return $line&&self::isRuntimeUsername($line['username'])&&(int)$line['enabled']===1&&(int)$line['admin_enabled']===1&&self::equal($line['exp_date'],$state['expiry'])&&hash_equals($state['alias_sha'],self::aliasHash($line,$e['contract']['line_template']))?$line:false;
    }
    /** Exact namespace lookup; this operation owns its transaction and never falls back to native codes. */
    public function activate(string $contextId,string $exactCode,array $claims,int $now,bool $allowFirstActivation=true): array {
        if($this->pdo->inTransaction())throw new \RuntimeException('MASTER_ACTIVATION_NESTED_TRANSACTION');
        $this->pdo->beginTransaction();
        try{$result=$this->activateInTransaction($contextId,$exactCode,$claims,$now,$allowFirstActivation);if($result['status']==='SUCCESS')$this->pdo->commit();else $this->pdo->rollBack();return $result;}
        catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw new \RuntimeException('MASTER_ACTIVATION_FAILED',0,$e);}
    }
    private function activateInTransaction(string $contextId,string $code,array $claims,int $now,bool $allowFirst): array {
        $ctx=$this->context($contextId);if(!$ctx||(int)$ctx['enabled']!==1)return self::denied(['SOURCE_CONTEXT_REQUIRED'],'SOURCE_CONTEXT_REQUIRED');
        $claims=self::claims($claims);if($claims===null||$now<0||strlen($code)>255)return self::denied(['SOURCE_REQUEST_INVALID']);
        $rows=$this->query('SELECT * FROM horus_migration_code_records WHERE import_scope=? AND source_namespace=? AND activation_code=CAST(? AS BINARY) LIMIT 2 FOR UPDATE',[$ctx['import_scope'],$ctx['source_namespace'],$code])->fetchAll(\PDO::FETCH_ASSOC);
        if(!$rows)return self::denied([],'NOT_FOUND');if(count($rows)!==1)return self::denied(['AMBIGUOUS_SOURCE_RECORD']);$record=$rows[0];
        $e=$this->evidence($ctx,$record,$now);if($e['reasons'])return self::denied($e['reasons']);
        if($claims['mac']===''||$claims['serial']==='')return self::denied(['MISSING_DEVICE'],'MISSING_DEVICE');
        $device=MasterActivationPolicy::evaluateDevice($e['policy'],$claims);if(!$device['eligible'])return self::denied($device['reasons'],$device['status']);
        $key=[$ctx['import_scope'],$ctx['source_namespace'],$record['source_id']];
        $state=$this->query('SELECT * FROM `'.self::STATE.'` WHERE import_scope=? AND source_namespace=? AND source_id=? FOR UPDATE',$key)->fetch(\PDO::FETCH_ASSOC);$new=!$state;
        if($state){
            if(!hash_equals($state['claimed_mac'],$claims['mac'])||!hash_equals($state['claimed_serial'],$claims['serial']))return self::denied(['DEVICE_MISMATCH'],'DEVICE_MISMATCH');
            $line=$this->alias($state,$record,$e,$now);if(!$line)return self::denied(['RUNTIME_GRANT_INVALID']);
        }else{
            if(!$allowFirst)return self::denied([],'ACTIVATION_REQUIRED');
            $start=$e['policy']['state']==='bound'?($e['policy']['start']??$now):$now;$expiry=$e['policy']['expiry'];
            if($e['policy']['state']==='stock'){
                $term=$e['policy']['term'];$date=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('UTC'));
                $expiry=$date->modify('+'.$term['duration'].' '.$term['unit'])->getTimestamp();
            }
            if($expiry!==null&&($expiry<=$now||$expiry>2147483647))return self::denied(['SOURCE_TERM_OUT_OF_RANGE']);
            $fields=$e['parent']?array_intersect_key($e['parent'],array_flip(self::FIELDS)):$e['contract']['line_template'];
            $fields+=['bouquet'=>'[]','allowed_outputs'=>'[]','max_connections'=>1,'is_activecode'=>1];
            $fields+=['username'=>'hmv1_'.bin2hex(random_bytes(12)),'password'=>'hmv1_'.bin2hex(random_bytes(12)),'exp_date'=>$expiry,'admin_enabled'=>1,'enabled'=>1,'created_at'=>$now,'admin_notes'=>'Master runtime '.$ctx['source_namespace'].':'.$record['source_id']];
            $columns=array_keys($fields);$this->query('INSERT INTO `lines` (`'.implode('`,`',$columns).'`) VALUES('.implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));$id=(int)$this->pdo->lastInsertId();
            $line=$this->query('SELECT * FROM `lines` WHERE id=? FOR UPDATE',[$id])->fetch(\PDO::FETCH_ASSOC);
            $this->query('INSERT INTO `'.self::STATE.'` VALUES(?,?,?,?,?,?,?,?,?,?,?)',[...$key,$id,$start,$expiry,$claims['mac'],$claims['serial'],$record['source_sha'],$e['contract_sha'],self::aliasHash($line,$e['contract']['line_template'])]);
            $state=['start_date'=>$start,'expiry'=>$expiry];
        }
        return ['status'=>'SUCCESS','username'=>$line['username'],'password'=>$line['password'],'line_id'=>(int)$line['id'],'source_record_id'=>$record['source_id'],'state'=>$e['policy']['state'],'new_activation'=>$new,'start'=>(int)$state['start_date'],'expiry'=>$state['expiry']===null?null:(int)$state['expiry']];
    }
    /** Native admission gate for the reserved prefix. A null result must never use normal-login fallback. */
    public function admit(string $username,string $password,int $now): ?array {
        if(!self::isRuntimeUsername($username)||$now<0)return null;
        if($this->pdo->inTransaction())throw new \RuntimeException('MASTER_ACTIVATION_NESTED_TRANSACTION');
        $this->pdo->beginTransaction();
        try{
            // Locate without locks, then acquire the same context -> source -> state -> line order as activation.
            $states=$this->query('SELECT s.* FROM `'.self::STATE.'` s JOIN `lines` l ON l.id=s.alias_line_id WHERE l.username=? AND l.password=? LIMIT 2',[$username,$password])->fetchAll(\PDO::FETCH_ASSOC);$line=null;
            if(count($states)===1){
                $state=$states[0];$contexts=$this->query('SELECT * FROM `'.self::CONTEXT.'` WHERE import_scope=? AND source_namespace=? AND enabled=1 ORDER BY context_id LIMIT 1 LOCK IN SHARE MODE',[$state['import_scope'],$state['source_namespace']])->fetchAll(\PDO::FETCH_ASSOC);
                if($contexts){$ctx=$contexts[0];$record=$this->query('SELECT * FROM horus_migration_code_records WHERE import_scope=? AND source_namespace=? AND source_id=? FOR UPDATE',[$state['import_scope'],$state['source_namespace'],$state['source_id']])->fetch(\PDO::FETCH_ASSOC);
                    if($record){$e=$this->evidence($ctx,$record,$now);$state=$this->query('SELECT * FROM `'.self::STATE.'` WHERE import_scope=? AND source_namespace=? AND source_id=? FOR UPDATE',[$state['import_scope'],$state['source_namespace'],$state['source_id']])->fetch(\PDO::FETCH_ASSOC);
                        if($state&&!$e['reasons']&&MasterActivationPolicy::evaluateDevice($e['policy'],['mac'=>$state['claimed_mac'],'serial'=>$state['claimed_serial']])['eligible'])$line=$this->alias($state,$record,$e,$now)?:null;}
                }
            }
            if($line&&(!hash_equals($line['username'],$username)||!hash_equals($line['password'],$password)))$line=null;
            $this->pdo->rollBack();return $line;
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw new \RuntimeException('MASTER_ACTIVATION_ADMISSION_FAILED',0,$e);}
    }
}
