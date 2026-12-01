<?php
declare(strict_types=1);
require __DIR__.'/../panel/src/vendor/autoload.php';
define('PHP_BIN','/main/php');define('MAIN_HOME','/main/src/');
use XcVm\Core\Process\ProcessRunner;use XcVm\Domain\Management\Jobs;
$calls=[];ProcessRunner::useRunner(static function($argv,$quiet)use(&$calls){$calls[]=$argv;return 0;});
Jobs::dispatch('backups.create');Jobs::dispatch('providers.refresh',['id'=>17]);Jobs::dispatch('cache.engine',['force'=>true]);
if($calls!==[['/main/php','/main/src/console.php','cron:backups','1'],['/main/php','/main/src/console.php','cron:providers','17'],['/main/php','/main/src/console.php','cron:cache_engine','force']])throw new RuntimeException('MAIN job argv changed');
foreach([['shell',[]],['providers.refresh',['id'=>'1;reboot']]] as [$job,$args]){try{Jobs::dispatch($job,$args);throw new RuntimeException('Unsafe job accepted');}catch(InvalidArgumentException){}}
echo "PASS Fixed MAIN backup/cache/provider jobs; no arbitrary command or shell interpolation\n";
