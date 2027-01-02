<?php
declare(strict_types=1);
namespace XcVm\Domain\User;

use XcVm\Core\Database\DatabaseHandler;
use XcVm\Domain\Bouquet\ResellerBouquetPolicy;
use XcVm\Domain\Migration\{MasterActivationRuntime,MasterActivationPolicy,MasterCodeRecords,MasterCodeActivation};

/** Optional MAIN-only bridge. Original imported evidence and grants are never edited. */
final class ImportedResellerApi {
    private \PDO $pdo;
    private array $allowed=[];
    public function __construct(private readonly object $db,array $allowedPackages=[]) {
        if(!$db instanceof DatabaseHandler||!($db->dbh??null) instanceof \PDO||$db->dbh->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')self::fail('BACKEND_UNAVAILABLE');
        $this->pdo=$db->dbh;$this->pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
        foreach($allowedPackages as $package)if(is_array($package)&&isset($package['id'])&&ctype_digit((string)$package['id']))$this->allowed[(int)$package['id']]=$package;
        UserCredits::setDb($db);
    }
    private static function fail(string $code): never {throw new \RuntimeException($code);}
    private static function json(mixed $value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);}
    private function query(string $sql,array $args=[]): \PDOStatement {$q=$this->pdo->prepare($sql);$q->execute($args);return $q;}
    /** Integer arithmetic is authoritative; UserCredits' result is verified before commit. */
    private static function units(mixed $amount): int {
        if(is_float($amount)){if(!is_finite($amount))self::fail('INVALID_PACKAGE_PRICE');$amount=number_format($amount,4,'.','');}
        if(is_int($amount))$amount=(string)$amount;
        if(!is_string($amount)||!preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,4}))?$/D',$amount,$m))self::fail('INVALID_PACKAGE_PRICE');
        return (int)$m[1]*10000+(int)str_pad($m[2]??'',4,'0');
    }
    private static function money(int $units): string {return intdiv($units,10000).'.'.str_pad((string)($units%10000),4,'0',STR_PAD_LEFT);}
    private function context(bool $lock=false): array {
        $config=MasterActivationRuntime::configuration();if(!$config)self::fail('BACKEND_UNAVAILABLE');
        $ctx=$this->query('SELECT * FROM horus_master_activation_contexts WHERE context_id=?'.($lock?' LOCK IN SHARE MODE':''),[$config['context_id']])->fetch(\PDO::FETCH_ASSOC);
        if(!$ctx||(int)$ctx['enabled']!==1||$ctx['profile']!=='master_v1'||!in_array($ctx['source_namespace'],['code_grand','code_active'],true))self::fail('BACKEND_UNAVAILABLE');
        return $ctx;
    }
    private function actor(array $actor,bool $lock=false): array {
        $id=$actor['id']??null;if((!is_int($id)&&!is_string($id))||!ctype_digit((string)$id)||(int)$id<1)self::fail('AUTHORIZATION_DENIED');
        $row=$this->query('SELECT * FROM users WHERE id=?'.($lock?' FOR UPDATE':''),[(int)$id])->fetch(\PDO::FETCH_ASSOC);
        if(!$row||(int)$row['status']!==1)self::fail('AUTHORIZATION_DENIED');
        $group=$this->query('SELECT * FROM users_groups WHERE group_id=?'.($lock?' LOCK IN SHARE MODE':''),[$row['member_group_id']])->fetch(\PDO::FETCH_ASSOC);
        if(!$group||(int)$group['is_reseller']!==1||(int)$group['is_admin']!==0)self::fail('AUTHORIZATION_DENIED');$row['_group']=$group;return $row;
    }
    private function owners(array $actor): array {
        $ids=[(int)$actor['id']];if(empty($actor['_group']['create_sub_resellers']))return $ids;
        $front=$ids;for($depth=0;$front&&$depth<32;$depth++){
            $rows=$this->query('SELECT id FROM users WHERE owner_id IN('.implode(',',array_fill(0,count($front),'?')).') AND status=1 ORDER BY id LIMIT 5001',$front)->fetchAll(\PDO::FETCH_COLUMN);
            $front=[];foreach($rows as $id)if(!in_array((int)$id,$ids,true)){$front[]=(int)$id;$ids[]=(int)$id;}if(count($ids)>5000)self::fail('OWNERSHIP_TREE_TOO_LARGE');
        }if($front)self::fail('OWNERSHIP_TREE_TOO_LARGE');return $ids;
    }
    public function capabilities(): array {
        $this->context();return ['backend'=>'imported_trend_v1','context_bound'=>true,'codes'=>true,'issue_codes'=>true,'renew'=>false,'reset_device'=>false,'delete'=>false,'edit'=>false,'sub_resellers'=>false,'transfer_credits'=>false,'legacy_imports_read_only'=>true,'quantity_limit'=>100];
    }
    private function package(array $actor,int $id,bool $lock=false): array {
        if(!isset($this->allowed[$id]))self::fail('PACKAGE_NOT_ALLOWED');
        $p=$this->query('SELECT * FROM users_packages WHERE id=?'.($lock?' LOCK IN SHARE MODE':''),[$id])->fetch(\PDO::FETCH_ASSOC);
        $groups=$p?json_decode((string)$p['groups'],true):null;
        if(!$p||!is_array($groups)||!in_array((int)$actor['member_group_id'],array_map('intval',$groups),true)||empty($p['is_line'])||!empty($p['is_mag'])||!empty($p['is_e2'])||!empty($p['is_addon'])||empty($p['is_trial'])&&empty($p['is_official']))self::fail('PACKAGE_NOT_ALLOWED');
        $overrides=json_decode((string)($actor['override_packages']??''),true);$price=$overrides[$id]['official_credits']??null;
        if($price!==null&&(string)$price!=='')$p['official_credits']=$price;
        foreach(['official_credits','trial_credits'] as $field)if(self::units($p[$field])!==self::units($this->allowed[$id][$field]??null))self::fail('PACKAGE_CHANGED');
        return $p;
    }
    public function packages(array $actor): array {
        $this->context();$actor=$this->actor($actor);$out=[];
        foreach(array_keys($this->allowed) as $id){try{$p=$this->package($actor,$id);}catch(\RuntimeException $e){if(in_array($e->getMessage(),['PACKAGE_NOT_ALLOWED','PACKAGE_CHANGED'],true))continue;throw $e;}
            $out[]=['id'=>(int)$p['id'],'name'=>(string)$p['package_name'],'is_trial'=>(bool)$p['is_trial'],'is_official'=>(bool)$p['is_official'],'trial_cost'=>self::money(self::units($p['trial_credits'])),'official_cost'=>self::money(self::units($p['official_credits'])),'trial_duration'=>(int)$p['trial_duration'],'trial_unit'=>$p['trial_duration_in'],'official_duration'=>(int)$p['official_duration'],'official_unit'=>$p['official_duration_in'],'max_connections'=>(int)$p['max_connections']];
        }return $out;
    }
    /** No legacy numeric owner inference: only hash-pinned native owner evidence. */
    private function owner(array $record,array $contract,?array $nativeOwners=null): ?int {
        if(!hash_equals($record['source_sha'],hash('sha256',$record['source_body'],true))||!hash_equals($contract['body_sha'],hash('sha256',$contract['body'],true)))return null;
        try{$raw=json_decode($record['source_body'],true,64,JSON_THROW_ON_ERROR);$body=json_decode($contract['body'],true,64,JSON_THROW_ON_ERROR);}catch(\Throwable){return null;}
        $id=$body['line_template']['member_id']??null;
        if(!is_array($raw)||!is_array($body)||(!is_int($id)&&!is_string($id))||!preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id)||(int)$id>2147483647||($body['source_sha']??null)!==bin2hex($record['source_sha'])||(string)($raw['id']??'')!==$record['source_id']||($raw['code']??null)!==$record['activation_code'])return null;$id=(int)$id;
        $native=$contract['native_subscriber_id']??($body['native_subscriber_id']??null);
        if($record['native_subscriber_id']!==null){
            if((string)$record['native_subscriber_id']!==(string)$native)return null;
            $baseline=$body['native_business_baseline']['member_id']??null;$line=$nativeOwners!==null?($nativeOwners[(int)$record['native_subscriber_id']]??false):$this->query('SELECT member_id FROM `lines` WHERE id=?',[$record['native_subscriber_id']])->fetchColumn();
            if($line===false||(string)$line!==(string)$id||(string)$baseline!==(string)$id)return null;
        }elseif(($body['native_subscriber_id']??null)!==null)return null;
        return $id;
    }
    /** Metadata only, bounded work; explicit CLI callers may drain batches before opening the portal. */
    public function rebuildIndexBatch(int $limit=250): array {
        if($limit<1||$limit>500||$this->pdo->inTransaction()||$this->db->isInTransaction())self::fail('INVALID_INDEX_BATCH');$ctx=$this->context();$key=[$ctx['import_scope'],$ctx['source_namespace']];
        if(!$this->db->beginTransaction())self::fail('BACKEND_UNAVAILABLE');
        try{
            $this->query('INSERT IGNORE INTO imported_reseller_index_jobs(import_scope,source_namespace,context_id,updated_at) VALUES(?,?,?,?)',[...$key,$ctx['context_id'],time()]);
            $job=$this->query('SELECT * FROM imported_reseller_index_jobs WHERE import_scope=? AND source_namespace=? FOR UPDATE',$key)->fetch(\PDO::FETCH_ASSOC);
            if($job['context_id']!==$ctx['context_id'])self::fail('BACKEND_UNAVAILABLE');
            if((int)$job['complete']===1){$this->db->commit();return ['index_complete'=>true];}
            $rows=$this->query('SELECT r.*,c.body,c.body_sha FROM horus_migration_code_records r LEFT JOIN horus_master_activation_contracts c ON c.import_scope=r.import_scope AND c.source_namespace=r.source_namespace AND c.source_id=r.source_id WHERE r.import_scope=? AND r.source_namespace=? AND r.source_id>? ORDER BY r.source_id LIMIT '.$limit,[...$key,$job['after_source_id']])->fetchAll(\PDO::FETCH_ASSOC);
            $nativeIds=array_values(array_unique(array_filter(array_map('intval',array_column($rows,'native_subscriber_id')))));$nativeOwners=[];if($nativeIds)foreach($this->query('SELECT id,member_id FROM `lines` WHERE id IN('.implode(',',array_fill(0,count($nativeIds),'?')).')',$nativeIds)->fetchAll(\PDO::FETCH_ASSOC) as $native)$nativeOwners[(int)$native['id']]=$native['member_id'];
            $after=$job['after_source_id'];foreach($rows as $row){$after=$row['source_id'];$owner=$row['body']!==null?$this->owner($row,$row,$nativeOwners):null;
                if($owner!==null)$this->query('INSERT INTO imported_reseller_index(import_scope,source_namespace,source_id,owner_id,source_sha,contract_sha,verified_at) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE owner_id=VALUES(owner_id),source_sha=VALUES(source_sha),contract_sha=VALUES(contract_sha),verified_at=VALUES(verified_at)',[...$key,$after,$owner,$row['source_sha'],$row['body_sha'],time()]);
                else $this->query('DELETE FROM imported_reseller_index WHERE import_scope=? AND source_namespace=? AND source_id=?',[...$key,$after]);
            }
            $complete=count($rows)<$limit;$this->query('UPDATE imported_reseller_index_jobs SET after_source_id=?,complete=?,updated_at=? WHERE import_scope=? AND source_namespace=?',[$after,(int)$complete,time(),...$key]);$this->db->commit();return ['index_complete'=>$complete];
        }catch(\Throwable $e){$this->db->rollback();throw $e;}
    }
    private function ownedRecord(array $ctx,string $id,array $owners): ?array {
        $r=$this->query('SELECT r.*,c.body,c.body_sha FROM horus_migration_code_records r JOIN horus_master_activation_contracts c ON c.import_scope=r.import_scope AND c.source_namespace=r.source_namespace AND c.source_id=r.source_id WHERE r.import_scope=? AND r.source_namespace=? AND r.source_id=?',[$ctx['import_scope'],$ctx['source_namespace'],$id])->fetch(\PDO::FETCH_ASSOC);
        if(!$r||!in_array($this->owner($r,$r),$owners,true))return null;return $r;
    }
    private function dto(array $ctx,array $record): array {
        $body=json_decode($record['body'],true,64,JSON_THROW_ON_ERROR);$raw=json_decode($record['source_body'],true,64,JSON_THROW_ON_ERROR);$template=$body['line_template'];$now=time();
        $state=$this->query('SELECT * FROM horus_master_activation_states WHERE import_scope=? AND source_namespace=? AND source_id=?',[$ctx['import_scope'],$ctx['source_namespace'],$record['source_id']])->fetch(\PDO::FETCH_ASSOC);$line=null;
        $lineId=$state['alias_line_id']??$record['native_subscriber_id'];if($lineId!==null)$line=$this->query('SELECT * FROM `lines` WHERE id=?',[$lineId])->fetch(\PDO::FETCH_ASSOC);
        $expires=$state?($state['expiry']===null?null:(int)$state['expiry']):($line&&$line['exp_date']!==null?(int)$line['exp_date']:null);
        $assessment=(new MasterCodeActivation($this->pdo))->assessContextSource($ctx['context_id'],$record['source_id'],$now);$status='review';
        if($expires!==null&&$expires<=$now)$status='expired';elseif($assessment['eligible']){
            if($line){$admitted=(new MasterCodeActivation($this->pdo))->admitContext($ctx['context_id'],$record['source_id'],(string)$line['username'],(string)$line['password'],$now);if($admitted)$status='active';}
            elseif(($assessment['state']??null)==='stock'&&!$state)$status='stock';
        }
        return ['id'=>(string)$record['source_id'],'code'=>(string)$record['activation_code'],'status'=>$status,'expires'=>$expires,'max_connections'=>isset($template['max_connections'])?(int)$template['max_connections']:null,'package_id'=>isset($template['package_id'])?(int)$template['package_id']:null,'read_only'=>true];
    }
    public function listCodes(array $actor,array $filters=[]): array {
        if(array_diff(array_keys($filters),['page','per_page','status','search']))self::fail('INVALID_FILTER');$page=$filters['page']??1;$per=$filters['per_page']??25;$status=$filters['status']??'all';$search=$filters['search']??'';
        if(!is_int($page)||$page<1||$page>100000||!is_int($per)||$per<1||$per>100||!in_array($status,['all','stock','active','expired','review'],true)||!is_string($search)||strlen($search)>80||preg_match('/[^A-Za-z0-9_-]/',$search))self::fail('INVALID_FILTER');
        $ctx=$this->context();$actor=$this->actor($actor);$owners=$this->owners($actor);$progress=$this->rebuildIndexBatch();
        $args=[$ctx['import_scope'],$ctx['source_namespace'],...$owners];$where='i.import_scope=? AND i.source_namespace=? AND i.owner_id IN('.implode(',',array_fill(0,count($owners),'?')).')';
        if($search!==''){$where.=' AND (r.source_id=? OR r.activation_code=CAST(? AS BINARY))';$args[]=$search;$args[]=$search;}
        $statusSql="CASE WHEN COALESCE(s.expiry,l.exp_date)>0 AND COALESCE(s.expiry,l.exp_date)<=UNIX_TIMESTAMP() THEN 'expired' WHEN s.alias_line_id IS NOT NULL OR r.native_subscriber_id IS NOT NULL THEN 'active' ELSE 'stock' END";
        if(in_array($status,['stock','active','expired'],true)){$where.=' AND ('.$statusSql.')=?';$args[]=$status;}
        $rows=$this->query('SELECT i.source_id,i.source_sha pin_source,i.contract_sha pin_contract,r.*,c.body,c.body_sha FROM imported_reseller_index i JOIN horus_migration_code_records r ON r.import_scope=i.import_scope AND r.source_namespace=i.source_namespace AND r.source_id=i.source_id JOIN horus_master_activation_contracts c ON c.import_scope=i.import_scope AND c.source_namespace=i.source_namespace AND c.source_id=i.source_id LEFT JOIN horus_master_activation_states s ON s.import_scope=i.import_scope AND s.source_namespace=i.source_namespace AND s.source_id=i.source_id LEFT JOIN `lines` l ON l.id=COALESCE(s.alias_line_id,r.native_subscriber_id) WHERE '.$where.' ORDER BY i.source_id LIMIT '.($per+1).' OFFSET '.(($page-1)*$per),$args)->fetchAll(\PDO::FETCH_ASSOC);
        $more=count($rows)>$per;$items=[];foreach(array_slice($rows,0,$per) as $r){if(!hash_equals($r['pin_source'],$r['source_sha'])||!hash_equals($r['pin_contract'],$r['body_sha'])||!in_array($this->owner($r,$r),$owners,true))continue;$dto=$this->dto($ctx,$r);if($status==='all'||$dto['status']===$status)$items[]=$dto;}
        return ['items'=>$items,'page'=>$page,'per_page'=>$per,'has_more'=>$more,'index_complete'=>$progress['index_complete']];
    }
    public function issueCodes(array $actor,int $packageId,int $quantity,string $idempotencyKey,bool $trial=false): array {
        if($packageId<1||$quantity<1||$quantity>100||!preg_match('/^[A-Za-z0-9_-]{16,96}$/D',$idempotencyKey)||$this->pdo->inTransaction()||$this->db->isInTransaction())self::fail('INVALID_ISSUE_REQUEST');
        $ctx=$this->context();$payload=hash('sha256',self::json([$ctx['context_id'],$packageId,$quantity,$trial]),true);
        if(!$this->db->beginTransaction())self::fail('BACKEND_UNAVAILABLE');
        try{
            $actor=$this->actor($actor,true);$fresh=$this->context(true);if($ctx!==$fresh)self::fail('BACKEND_UNAVAILABLE');
            $old=$this->query('SELECT * FROM imported_reseller_receipts WHERE actor_id=? AND idempotency_key=? FOR UPDATE',[$actor['id'],$idempotencyKey])->fetch(\PDO::FETCH_ASSOC);
            if($old){if(!hash_equals($old['payload_sha'],$payload)||$old['context_id']!==$ctx['context_id'])self::fail('IDEMPOTENCY_CONFLICT');if(!hash_equals($old['body_sha'],hash('sha256',$old['body'],true)))self::fail('SOURCE_INTEGRITY_REVIEW');$saved=json_decode($old['body'],true,64,JSON_THROW_ON_ERROR);$result=$saved['response'];foreach($result['codes'] as $code)if(!$this->ownedRecord($ctx,$code['id'],[(int)$actor['id']]))self::fail('SOURCE_INTEGRITY_REVIEW');$this->db->commit();$result['replayed']=true;return $result;}
            $p=$this->package($actor,$packageId,true);$prefix=$trial?'trial':'official';if(empty($p['is_'.$prefix]))self::fail('PACKAGE_NOT_ALLOWED');
            $duration=(int)$p[$prefix.'_duration'];$unit=$p[$prefix.'_duration_in'];$price=self::units($p[$prefix.'_credits']);$balance=self::units($actor['credits']);$total=$price*$quantity;
            if($duration<1||!in_array($unit,['hours','days','months','years'],true)||(int)$p['max_connections']<1||!is_int($total)||$total>$balance)self::fail($total>$balance?'INSUFFICIENT_CREDITS':'INVALID_PACKAGE_TERM');
            $end=strtotime('+'.$duration.' '.$unit,time());if($end===false||$end<=time()||$end>2147483647)self::fail('INVALID_PACKAGE_TERM');
            if($trial){$minimum=(int)$actor['_group']['minimum_trial_credits'];if($balance<$minimum*10000)self::fail('INSUFFICIENT_CREDITS');$allowed=(int)$actor['_group']['total_allowed_gen_trials'];$window=$actor['_group']['total_allowed_gen_in'];$since=match($window){'hour','hours'=>time()-3600,'day','days'=>time()-86400,'week','weeks'=>time()-604800,'month','months'=>time()-2678400,default=>null};if($allowed<1||$since===null)self::fail('TRIAL_LIMIT_REACHED');$native=(int)$this->query('SELECT COUNT(*) FROM `lines` l WHERE member_id=? AND is_trial=1 AND created_at>=? AND NOT EXISTS(SELECT 1 FROM horus_master_activation_states s JOIN imported_reseller_index i ON i.import_scope=s.import_scope AND i.source_namespace=s.source_namespace AND i.source_id=s.source_id WHERE s.alias_line_id=l.id AND i.issued_code IS NOT NULL)',[$actor['id'],$since])->fetchColumn();$receipts=$this->query('SELECT body,body_sha FROM imported_reseller_receipts WHERE actor_id=? AND created_at>=?',[$actor['id'],$since])->fetchAll(\PDO::FETCH_ASSOC);$issued=0;foreach($receipts as $receipt){if(!hash_equals($receipt['body_sha'],hash('sha256',$receipt['body'],true)))self::fail('SOURCE_INTEGRITY_REVIEW');$value=json_decode($receipt['body'],true,64,JSON_THROW_ON_ERROR);if(!empty($value['trial']))$issued+=(int)$value['response']['quantity'];}if($native+$issued+$quantity>$allowed)self::fail('TRIAL_LIMIT_REACHED');}
            $bouquets=ResellerBouquetPolicy::filter(ResellerBouquetPolicy::ids($p['bouquets']),ResellerBouquetPolicy::allowed($actor));$outputs=ResellerBouquetPolicy::ids($p['output_formats']);if(!$bouquets||!$outputs||array_diff($outputs,[1,2,3]))self::fail('PACKAGE_NOT_ALLOWED');
            $poolId=random_int(1000000000,2147483647);if($this->query("SELECT source_id FROM horus_master_activation_contracts WHERE import_scope=? AND source_namespace=? AND JSON_UNQUOTE(JSON_EXTRACT(body,'$.raw_pool.id'))=? LIMIT 1",[$ctx['import_scope'],$ctx['source_namespace'],(string)$poolId])->fetchColumn())self::fail('ISSUE_COLLISION');
            $pool=['id'=>(string)$poolId,'name'=>'API package '.$packageId,'duration'=>$duration,'duration_unit'=>$unit,'max_connections'=>(int)$p['max_connections'],'type'=>0,'unicode'=>''];
            $template=['member_id'=>(int)$actor['id'],'bouquet'=>self::json($bouquets),'allowed_outputs'=>self::json($outputs),'max_connections'=>(int)$p['max_connections'],'package_id'=>$packageId,'is_trial'=>(int)$trial,'is_restreamer'=>(int)$p['is_restreamer'],'is_mag'=>0,'is_e2'=>0,'is_activecode'=>1,'is_isplock'=>(int)$p['is_isplock'],'force_server_id'=>(int)$p['force_server_id'],'forced_country'=>$p['forced_country']?:'ALL'];$records=[];$owned=[];$service=new MasterCodeActivation($this->pdo);
            for($i=0;$i<$quantity;$i++){
                $id=(string)random_int(800000000000000000,899999999999999999);$code=(string)random_int(1000000000000000,9999999999999999);
                if(isset($owned[$id])||in_array($code,array_column($owned,'code'),true)||$this->query('SELECT source_id FROM horus_migration_code_records WHERE import_scope=? AND activation_code=CAST(? AS BINARY) LIMIT 1 FOR UPDATE',[$ctx['import_scope'],$code])->fetchColumn()||$this->query('SELECT source_id FROM horus_migration_code_records WHERE import_scope=? AND source_namespace=? AND source_id=? FOR UPDATE',[$ctx['import_scope'],$ctx['source_namespace'],$id])->fetchColumn())self::fail('ISSUE_COLLISION');
                $raw=['id'=>$id,'code'=>$code,'active'=>0,'enabled'=>1,'admin_enabled'=>1,'is_trial'=>(int)$trial,'user_id'=>null,'start_date'=>null,'expire_date'=>null,'mac'=>null,'serial'=>null,'pool_id'=>(string)$poolId];$policy=MasterActivationPolicy::inspect($ctx['source_namespace'],$raw,null,$pool,time(),'master_v1');if(!$policy['eligible']||$policy['state']!=='stock')self::fail('INVALID_PACKAGE_TERM');$body=self::json($raw);$records[]=['source_namespace'=>$ctx['source_namespace'],'source_ordinal'=>$id,'source_body'=>$body];$owned[$id]=['code'=>$code,'source_sha'=>hash('sha256',$body),'raw'=>$raw];
            }
            $added=(new MasterCodeRecords($this->pdo,$ctx['import_scope']))->ingest($records,[],[]);if($added['inserted']!==$quantity||$added['existing']!==0)self::fail('ISSUE_COLLISION');$codes=[];
            foreach($owned as $id=>$item){$id=(string)$id;$service->putContract($ctx['context_id'],$id,['source_sha'=>$item['source_sha'],'raw_source_user'=>null,'raw_pool'=>$pool,'native_subscriber_id'=>null,'line_template'=>$template,'blocked_reasons'=>[]]);$sha=$this->query('SELECT body_sha FROM horus_master_activation_contracts WHERE import_scope=? AND source_namespace=? AND source_id=?',[$ctx['import_scope'],$ctx['source_namespace'],$id])->fetchColumn();$this->query('INSERT INTO imported_reseller_index(import_scope,source_namespace,source_id,owner_id,source_sha,contract_sha,issued_code,verified_at) VALUES(?,?,?,?,?,?,?,?)',[$ctx['import_scope'],$ctx['source_namespace'],$id,$actor['id'],hex2bin($item['source_sha']),$sha,$item['code'],time()]);$codes[]=['id'=>$id,'code'=>$item['code'],'status'=>'stock','expires'=>null,'max_connections'=>(int)$p['max_connections'],'package_id'=>$packageId,'read_only'=>true];}
            if(!UserCredits::debit((int)$actor['id'],(float)self::money($total)))self::fail('INSUFFICIENT_CREDITS');$remaining=$this->query('SELECT credits FROM users WHERE id=?',[$actor['id']])->fetchColumn();if(self::units($remaining)!==$balance-$total)self::fail('CREDIT_PRECISION_MISMATCH');
            $this->query('INSERT INTO users_credits_logs(target_id,admin_id,amount,date,reason) VALUES(?,?,?,?,?)',[$actor['id'],$actor['id'],$total===0?'0.0000':'-'.self::money($total),time(),'Imported reseller API issue; receipt '.hash('sha256',$idempotencyKey)]);
            $result=['codes'=>$codes,'quantity'=>$quantity,'total_cost'=>self::money($total),'balance'=>self::money($balance-$total),'idempotency_key'=>$idempotencyKey,'replayed'=>false];$body=self::json(['trial'=>$trial,'response'=>$result]);$this->query('INSERT INTO imported_reseller_receipts(actor_id,idempotency_key,context_id,payload_sha,body,body_sha,created_at) VALUES(?,?,?,?,?,?,?)',[$actor['id'],$idempotencyKey,$ctx['context_id'],$payload,$body,hash('sha256',$body,true),time()]);
            if(!$this->db->commit())self::fail('ISSUE_FAILED');return $result;
        }catch(\Throwable $e){if($this->db->isInTransaction())$this->db->rollback();throw $e;}
    }
}
