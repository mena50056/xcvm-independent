<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/vendor/autoload.php';require dirname(__DIR__).'/runtime/ui-main/Files.php';require dirname(__DIR__).'/runtime/ui-main/Services.php';
$services=new \Horus\Ui\Main\Services(new \Horus\Ui\Main\Files([]),'','');$class=\XcVm\Domain\Migration\MigrationService::class;
foreach(['worker','center','setDb'] as $method){try{$services->run('service.call',['class'=>$class,'method'=>$method,'args'=>[]]);throw new LogicException('Exported migration runner');}catch(InvalidArgumentException $e){if($e->getMessage()!=='BACKEND_METHOD_DENIED')throw $e;}}
putenv('HORUS_UI_GRANT='.str_repeat('a',24));try{$class::worker(str_repeat('b',64),str_repeat('c',32));throw new LogicException('Runtime worker invoked CLI');}catch(RuntimeException $e){if($e->getMessage()!=='MIGRATION_CLI_ONLY')throw $e;}finally{putenv('HORUS_UI_GRANT');}
try{$class::request(str_repeat('b',64),'features');throw new LogicException('Unauthenticated service call');}catch(RuntimeException $e){if($e->getMessage()!=='MIGRATION_GATEWAY_REQUIRED')throw $e;}
echo "PASS Runtime exports only the scoped migration request; CLI runner and native factories remain inaccessible\n";
