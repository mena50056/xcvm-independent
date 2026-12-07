<?php
declare(strict_types=1);
namespace XcVm\Domain\External;

/** A later proxy policy change must not turn imported redirects into an origin bypass. */
final class CatalogMirrorPolicy
{
    public static function blocks(array $servers, int $streamId, ?\PDO $pdo = null): bool
    {
        $required = false;
        foreach ($servers as $server) {
            if (is_array($server) && (int) ($server['server_type'] ?? 0) === 0
                && !empty($server['enabled']) && !empty($server['enable_proxy'])) { $required = true; break; }
        }
        if (!$required) return false;
        if ($pdo === null) {
            $database = \XcVm\Infrastructure\Database\DatabaseFactory::get();
            $pdo = $database->dbh ?? null;
        }
        if (!$pdo instanceof \PDO) return true;
        try {
            $query = $pdo->prepare("SELECT 1 FROM catalog_mirror_items WHERE target_table='streams' AND target_id=? AND kind IN ('live','movie','episode') LIMIT 1");
            $query->execute([$streamId]);
            return (bool) $query->fetchColumn();
        } catch (\PDOException $error) {
            // Older installations have no mirror metadata. Other DB failures
            // cannot establish that a cached redirect is exempt from the policy.
            if ($error->getCode() === '42S02' || str_contains($error->getMessage(), 'no such table: catalog_mirror_items')) return false;
            return true;
        }
    }
}
