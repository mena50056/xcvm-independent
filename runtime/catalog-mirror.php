<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(); }
define('CATALOG_MIRROR_WORKER', true);
require __DIR__ . '/bootstrap.php';
require dirname(__DIR__) . '/panel/src/bootstrap.php';
XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
if (!empty(XC_VM::config_server()['is_lb'])) exit(1);
try {
    \XcVm\Domain\External\CatalogMirror::work(1);
    echo "MIRROR_WORKER_COMPLETE\n";
} catch (\Throwable) {
    fwrite(STDERR, "MIRROR_WORKER_FAILED\n"); exit(1);
}
