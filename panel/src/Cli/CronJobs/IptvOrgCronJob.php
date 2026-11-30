<?php
declare(strict_types=1);
namespace XcVm\Cli\CronJobs;

use XcVm\Cli\CommandInterface;
use XcVm\Cli\CronTrait;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Domain\Stream\IptvOrgCatalog;

final class IptvOrgCronJob implements CommandInterface {
    use CronTrait;
    public function getName(): string { return 'cron:iptv_org'; }
    public function getDescription(): string { return 'Refresh the local IPTV-org source discovery catalog'; }
    public function execute(array $args): int {
        if (!$this->assertRunAsXcVm()) return 1;
        if (!NodeRole::isMain()) return 0;
        try { echo json_encode(IptvOrgCatalog::app()->refresh()).PHP_EOL; return 0; }
        catch (\Throwable $error) { fwrite(STDERR,"IPTV-org catalog refresh failed; the previous snapshot remains available.\n"); return 1; }
    }
}
