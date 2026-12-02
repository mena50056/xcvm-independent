<?php
declare(strict_types=1);
namespace XcVm\Cli\Commands;

final class MigrationCenterCommand implements \XcVm\Cli\CommandInterface {
    public function getName(): string {return 'migration-center';}
    public function getDescription(): string {return 'Process one MAIN-local, data-only customer backup import job';}
    public function execute(array $rArgs): int {
        try{if(count($rArgs)!==2)throw new \RuntimeException('MIGRATION_ARGUMENTS');\XcVm\Domain\Migration\MigrationService::worker($rArgs[0],$rArgs[1]);return 0;}
        catch(\Throwable){fwrite(STDERR,"MIGRATION_WORKER_FAILED\n");return 1;}
    }
}
