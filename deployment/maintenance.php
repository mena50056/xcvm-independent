<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    require dirname(__DIR__) . '/runtime/bootstrap.php';
    require dirname(__DIR__) . '/panel/src/bootstrap.php';
    $cache = \XcVm\Cli\CronJobs\CacheCronJob::class;
    // Older CacheCronJob versions treat any nonempty argument as startup/full.
    // A retained permanent timer must refuse that rollback, not rebuild the
    // catalogue every minute. Check the installed light-mode contract pre-boot.
    if (!class_exists($cache) || !method_exists($cache, 'loadCron')
        || !method_exists($cache, 'refreshCatalog') || !method_exists($cache, 'catalogWriteCounts')
        || !(new ReflectionMethod($cache, 'loadCron'))->isPrivate()
        || (new ReflectionMethod($cache, 'loadCron'))->getNumberOfParameters() < 2
        || !(new ReflectionMethod($cache, 'refreshCatalog'))->isPublic()
        || !(new ReflectionMethod($cache, 'catalogWriteCounts'))->isPublic()) {
        fwrite(STDERR, "CACHE_LIGHT_UNSUPPORTED\n");
        exit(1);
    }

    XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
    $result = (new $cache())->execute(['light']);
    if ($result !== 0) {
        exit($result);
    }
    $catalog = \XcVm\Domain\Stream\IptvOrgCatalog::app();
    if ($catalog->initialized()) {
        try { $catalog->queueRefresh(); }
        catch (\Throwable) { error_log('IPTV-org catalog maintenance unavailable; previous snapshot retained.'); }
    }
    exit(0);
} catch (Throwable) {
    fwrite(STDERR, "CACHE_LIGHT_RUN_FAILED\n");
    exit(1);
}
