<?php
declare(strict_types=1);
require __DIR__.'/native-trend-bootstrap.php';
ob_start();$failed=XcVm\Core\Database\MigrationRunner::run($GLOBALS['db']);$output=ob_get_clean();file_put_contents($nativeWork.'/migrations.private.log',$output);if($failed){file_put_contents($nativeWork.'/migration-errors.private.json',json_encode($failed,JSON_THROW_ON_ERROR));throw new RuntimeException('NATIVE_INSTALL_MIGRATIONS_FAILED');}
echo json_encode(['native_install_migrations_passed'=>true,'production_contacted'=>false])."\n";
