<?php
declare(strict_types=1);
namespace XcVm\Domain\Activation;

/** Trusted MAIN policy object. Never hydrate this object from client request fields. */
final class ActivationScope {
    public function __construct(private \PDO $pdo,public readonly array $route) {}
    public function groups(): ?array {return $this->route['scope']==='groups'?$this->route['group_ids']:null;}
    public function pools(): ?array {return $this->route['scope']==='groups'?$this->route['pool_ids']:null;}
    public function context(): string {return (string)($this->route['context_id']??'');}
    public function nativeCode(string $code): bool {
        if($this->groups()===null)return true;if(!$this->groups())return false;
        $q=$this->pdo->prepare('SELECT group_id FROM activation_codes WHERE activation_code=? LIMIT 1');$q->execute([strtoupper(trim($code))]);$group=$q->fetchColumn();return $group!==false&&in_array((int)$group,$this->groups(),true);
    }
    public function nativeId(int $id): bool {if($this->groups()===null)return true;$q=$this->pdo->prepare('SELECT group_id FROM activation_codes WHERE id=? LIMIT 1');$q->execute([$id]);return in_array((int)$q->fetchColumn(),$this->groups(),true);}
    public function importedSource(string $context,string $source): bool {
        if($context!==$this->context()||$this->route['backend']!=='imported_trend_v1')return false;
        $q=$this->pdo->prepare('SELECT r.source_body,r.source_sha,c.body,c.body_sha FROM horus_master_activation_contexts x JOIN horus_migration_code_records r ON r.import_scope=x.import_scope AND r.source_namespace=x.source_namespace JOIN horus_master_activation_contracts c ON c.import_scope=r.import_scope AND c.source_namespace=r.source_namespace AND c.source_id=r.source_id WHERE x.context_id=? AND x.enabled=1 AND r.source_id=? LIMIT 1');$q->execute([$context,$source]);$row=$q->fetch(\PDO::FETCH_ASSOC);if(!$row||!hash_equals($row['source_sha'],hash('sha256',$row['source_body'],true))||!hash_equals($row['body_sha'],hash('sha256',$row['body'],true)))return false;
        if($this->pools()===null)return true;$raw=json_decode($row['source_body'],true,64,JSON_THROW_ON_ERROR);$contract=json_decode($row['body'],true,64,JSON_THROW_ON_ERROR);$id=(int)($raw['pool_id']??0);return $id>0&&$id===(int)($contract['raw_pool']['id']??0)&&in_array($id,$this->pools(),true);
    }
}
