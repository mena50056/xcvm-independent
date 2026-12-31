<?php
declare(strict_types=1);

// A retained timer must fail closed after an application-only rollback: older
// engines treat the unknown "incremental" argument as a full cache rebuild.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    require dirname(__DIR__) . '/panel/src/bootstrap.php';
    $engine = \XcVm\Cli\CronJobs\CacheEngineCronJob::class;
    $catalog = \XcVm\Core\Cache\IncrementalCatalogCache::class;
    if (!class_exists($engine) || !class_exists($catalog)
        || !method_exists($engine, 'incremental')
        || !(new ReflectionMethod($engine, 'incremental'))->isPrivate()) {
        fwrite(STDERR, "CACHE_INCREMENTAL_UNSUPPORTED\n");
        exit(1);
    }

    // Loading the classes above opens no database connection. Boot only after
    // the installed engine proves that the incremental mode is supported.
    XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
    exit((new $engine())->execute(['incremental']));
} catch (Throwable) {
    // Never print database drivers, source URLs or credentials from exceptions.
    fwrite(STDERR, "CACHE_INCREMENTAL_RUN_FAILED\n");
    exit(1);
}
