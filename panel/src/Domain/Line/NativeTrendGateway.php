<?php
declare(strict_types=1);
namespace XcVm\Domain\Line;

/** MAIN-owned, write-only application key. Kept out of settings and node replicas. */
final class NativeTrendGateway {
    public function __construct(private readonly \PDO $pdo) {}

    /** A selected imported backend is exclusive, even if its configuration is invalid. */
    public static function externalSelected(): bool {
        $path = getenv('HORUS_MASTER_ACTIVATION_CONFIG');
        return is_string($path) && $path !== '';
    }

    private function row(): ?array {
        try {
            $query = $this->pdo->query('SELECT enabled,wire_key,updated_at,updated_by FROM activation_code_gateway WHERE id=1');
            $row = $query->fetch(\PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (\PDOException) {
            return null;
        }
    }

    /** The page receives presence only; never the key, its length or a masked prefix. */
    public function status(): array {
        $row = $this->row();
        $external = self::externalSelected();
        $enabled = !$external && $row !== null && (int)$row['enabled'] === 1 && $row['wire_key'] !== '';
        return ['available'=>$row !== null, 'enabled'=>$enabled, 'key_configured'=>$row !== null && $row['wire_key'] !== '',
            'backend'=>$external ? 'imported' : ($enabled ? 'native' : 'disabled'), 'external_selected'=>$external,
            'path'=>'/api/active', 'updated_at'=>(int)($row['updated_at'] ?? 0)];
    }

    /** Only trusted endpoint code may read this result. */
    public function configuration(): ?array {
        if (self::externalSelected()) return null;
        $row = $this->row();
        if (!$row || (int)$row['enabled'] !== 1 || !is_string($row['wire_key']) || $row['wire_key'] === '') return null;
        return ['wire_key'=>$row['wire_key'], 'path'=>'/api/active'];
    }

    public function save(array $data, int $actorId): array {
        if ($actorId < 1) throw new \InvalidArgumentException('ADMIN_REQUIRED');
        $value = $data['enabled'] ?? null;
        if (!in_array($value, [true,false,1,0,'1','0'], true)) throw new \InvalidArgumentException('INVALID_ENABLED');
        $enabled = in_array($value, [true,1,'1'], true);
        if ($enabled && self::externalSelected()) throw new \InvalidArgumentException('IMPORTED_BACKEND_SELECTED');
        $key = $data['wire_key'] ?? '';
        if (!is_string($key) || strlen($key) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $key)) throw new \InvalidArgumentException('INVALID_APPLICATION_KEY');
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->query('SELECT wire_key FROM activation_code_gateway WHERE id=1 FOR UPDATE');
            $old = $query->fetch(\PDO::FETCH_ASSOC);
            if (!$old) throw new \RuntimeException('GATEWAY_MIGRATION_REQUIRED');
            if ($key === '') $key = (string)$old['wire_key'];
            if ($enabled && $key === '') throw new \InvalidArgumentException('APPLICATION_KEY_REQUIRED');
            $query = $this->pdo->prepare('UPDATE activation_code_gateway SET enabled=?,wire_key=?,updated_at=?,updated_by=? WHERE id=1');
            $query->execute([$enabled ? 1 : 0, $key, time(), $actorId]);
            $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
        return $this->status();
    }
}
