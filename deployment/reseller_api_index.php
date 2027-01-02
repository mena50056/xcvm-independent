<?php
declare(strict_types=1);

/** Explicit, bounded MAIN maintenance; never changes imported evidence or accounts. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

try {
    $options = ['batches'=>1, 'batch-size'=>250, 'pause-ms'=>100];
    foreach (array_slice($argv, 1) as $argument) {
        if (!preg_match('/^--(batches|batch-size|pause-ms)=([0-9]{1,4})$/D', $argument, $match)) {
            throw new RuntimeException('INVALID_INDEX_OPTIONS');
        }
        $options[$match[1]] = (int) $match[2];
    }
    if ($options['batches'] < 1 || $options['batches'] > 1000
        || $options['batch-size'] < 1 || $options['batch-size'] > 500
        || $options['pause-ms'] > 1000) {
        throw new RuntimeException('INVALID_INDEX_OPTIONS');
    }
    // The operator supplies the SAME trusted activation configuration as MAIN.
    // Never accept a context, source namespace or owner from command arguments.
    if (!getenv('HORUS_MASTER_ACTIVATION_CONFIG')) {
        throw new RuntimeException('TRUSTED_MAIN_CONFIGURATION_REQUIRED');
    }
    (static function (): void {
        require dirname(__DIR__).'/runtime/bootstrap.php';
        require dirname(__DIR__).'/panel/src/bootstrap.php';
        XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
    })();
    $service = new \XcVm\Domain\User\ImportedResellerApi($GLOBALS['db']);
    for ($batch = 1; $batch <= $options['batches']; $batch++) {
        $progress = $service->rebuildIndexBatch($options['batch-size']);
        echo json_encode(['batch'=>$batch, 'index_complete'=>$progress['index_complete']], JSON_THROW_ON_ERROR)."\n";
        if ($progress['index_complete']) {
            exit(0);
        }
        if ($batch < $options['batches'] && $options['pause-ms']) {
            usleep($options['pause-ms'] * 1000);
        }
    }
    // Successful bounded work can be resumed with the same command.
    exit(0);
} catch (Throwable) {
    fwrite(STDERR, "RESELLER_INDEX_RUN_FAILED\n");
    exit(1);
}
