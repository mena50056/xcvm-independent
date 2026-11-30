<?php
require dirname(__DIR__).'/runtime/bootstrap.php';
require dirname(__DIR__).'/panel/src/bootstrap.php';
XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
$result=(new \XcVm\Cli\CronJobs\CacheCronJob())->execute([]);
$catalog=\XcVm\Domain\Stream\IptvOrgCatalog::app();
if($catalog->initialized()) {
    try { $catalog->queueRefresh(); }
    catch(\Throwable $error) { error_log('IPTV-org catalog maintenance unavailable; previous snapshot retained.'); }
}
exit($result);
