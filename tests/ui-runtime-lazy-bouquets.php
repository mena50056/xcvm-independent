<?php
declare(strict_types=1);

// Exercise the real bootstrap methods and real container, with data-link-only
// dependencies replaced by counters. No database, transport, or filesystem data.
namespace XcVm\Domain\Bouquet {
    final class BouquetService {
        public static int $calls = 0;
        public static bool $failNext = false;
        public static array $payload = [19=>['id'=>19,'bouquet_name'=>'Full fixture','streams'=>[91,'002',37],'series'=>[8,4],'channels'=>[91],'movies'=>['002',37],'radios'=>[]]];
        public static function getAll(bool $force = false): array {
            self::$calls++;
            if (self::$failNext) { self::$failNext = false; throw new \RuntimeException('FIXTURE_LINK_FAILURE'); }
            return self::$payload;
        }
    }
}
namespace XcVm\Domain\Server { final class ServerRepository { public static function getAll(): array { return [1=>['id'=>1]]; } } }
namespace XcVm\Domain\Stream { final class CategoryService { public static function getFromDatabase(): array { return [3=>['id'=>3]]; } } }
namespace XcVm\Core\Config {
    final class ConfigReader { public static function getAll(): array { return ['server_id'=>1]; } }
    final class SettingsManager { public static function getAll(): array { return ['enable_cache'=>1]; } }
}
namespace XcVm\Core\Http { final class RequestManager { public static function getAll(): array { return []; } } }
namespace XcVm\Core\Cluster {
    final class ReplicaBoot {
        public static bool $active = false;
        public static function active(): bool { return self::$active; }
        public static function cached(string $key): array { return $key === 'bouquets' ? [77=>['id'=>77,'streams'=>[5],'series'=>[8]]] : [3=>['id'=>3]]; }
    }
    final class ReplicaEtagCache { public static function subscribe(): void {} }
}
namespace XcVm\Core\Events {
    final class EventDispatcher {
        public static function setInstance(self $dispatcher): void {}
        public static function subscribe(string $class): void {}
    }
}
namespace {
    require dirname(__DIR__).'/panel/src/vendor/autoload.php';
    use XcVm\Core\Bootstrap\BootState;
    use XcVm\Core\Bootstrap\Stage\ContainerPopulateStage;
    use XcVm\Core\Cluster\ReplicaBoot;
    use XcVm\Core\Container\ServiceContainer;
    use XcVm\Core\Enum\BootContext;
    use XcVm\Core\Init\LegacyInitializer;
    use XcVm\Domain\Bouquet\BouquetService;

    $case = $argv[1] ?? null;
    if ($case === null) {
        $cases = ['hosted-core-first','hosted-alias-first','hosted-early-read','hosted-stage-alone','hosted-retry','hosted-new-request','native-eager','native-replica','native-stage-alone','hosted-replica-stage-alone'];
        $checks = 0;
        foreach ($cases as $scenario) {
            $process = proc_open([PHP_BINARY,__FILE__,$scenario],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('FIXTURE_PROCESS_FAILED');
            fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
            $status = proc_close($process);
            if ($status !== 0) throw new RuntimeException($scenario.': '.$stdout.' '.$stderr);
            $result = json_decode($stdout,true,16,JSON_THROW_ON_ERROR);
            if (empty($result['accepted'])) throw new RuntimeException('FIXTURE_RESULT_FAILED');
            $checks += $result['checks'];
        }
        echo json_encode(['accepted'=>true,'scenarios'=>count($cases),'checks'=>$checks,'database_or_transport_used'=>false],JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    if (!in_array($case,['hosted-core-first','hosted-alias-first','hosted-early-read','hosted-stage-alone','hosted-retry','hosted-new-request','native-eager','native-replica','native-stage-alone','hosted-replica-stage-alone'],true)) throw new RuntimeException('UNKNOWN_FIXTURE_CASE');
    $hosted = str_starts_with($case,'hosted-');
    if ($hosted) define('HORUS_FULL_UI',true);
    $replica = str_contains($case,'replica'); ReplicaBoot::$active = $replica;
    $checks = 0;
    $check = static function (bool $ok,string $reason) use (&$checks): void { if (!$ok) throw new RuntimeException($reason); $checks++; };
    $legacy = new ReflectionMethod(LegacyInitializer::class,'syncCoreContainer');
    $populate = static function (ServiceContainer $container) use ($replica): void {
        $state = new BootState(BootContext::Admin,[],$container); $state->coreReady = true; $state->replica = $replica;
        (new ContainerPopulateStage())->run($state);
    };
    ServiceContainer::resetInstance(); $container = ServiceContainer::getInstance();
    $expected = $replica ? ReplicaBoot::cached('bouquets') : BouquetService::$payload;
    $stageAlone = str_contains($case,'stage-alone');
    if (!$stageAlone) {
        $legacy->invoke(null);
        $check(BouquetService::$calls === ($hosted || $replica ? 0 : 1),'LEGACY_BOOT_FETCH_POLICY');
    }
    if ($case === 'hosted-early-read') {
        $check($container->get('core.bouquets') === $expected,'EARLY_FULL_PAYLOAD');
        $check(BouquetService::$calls === 1,'EARLY_SINGLE_FETCH');
    }
    $beforePopulate = BouquetService::$calls; $populate($container);
    $check(BouquetService::$calls === $beforePopulate + (!$hosted && !$replica ? 1 : 0),'POPULATE_FETCH_POLICY');
    $check($container->has('bouquets'),'BASE_BINDING_AVAILABLE');
    if ($hosted) $check($container->has('core.bouquets'),'SHARED_BINDING_AVAILABLE');

    if ($case === 'hosted-retry') {
        BouquetService::$failNext = true; $failed = false;
        try { $container->get('bouquets'); } catch (\Throwable) { $failed = true; }
        $check($failed && BouquetService::$calls === 1,'FAILED_LOOKUP_PROPAGATES');
        $check($container->get('bouquets') === $expected,'FAILED_LOOKUP_RETRIES_FULL_PAYLOAD');
        $check($container->get('core.bouquets') === $expected && BouquetService::$calls === 2,'SUCCESSFUL_RETRY_SHARED_ONCE');
    } else {
        $first = $case === 'hosted-core-first' || $case === 'hosted-early-read' ? 'core.bouquets' : 'bouquets';
        $check($container->get($first) === $expected,'FULL_PAYLOAD_UNCHANGED');
        $check($container->get('bouquets') === $expected,'BASE_PAYLOAD_UNCHANGED');
        if ($container->has('core.bouquets')) $check($container->get('core.bouquets') === $expected,'LEGACY_PAYLOAD_UNCHANGED');
        $expectedCalls = $replica ? 0 : ($hosted || $stageAlone ? 1 : 2);
        $check(BouquetService::$calls === $expectedCalls,'EXPECTED_FETCH_COUNT');
        $container->get('bouquets'); if ($container->has('core.bouquets')) $container->get('core.bouquets');
        $check(BouquetService::$calls === $expectedCalls,'REPEATED_GETS_DO_NOT_REFETCH');
    }
    if ($case === 'hosted-new-request') {
        ServiceContainer::resetInstance(); $next = ServiceContainer::getInstance(); BouquetService::$payload[19]['bouquet_name'] = 'Next request';
        $legacy->invoke(null); $populate($next);
        $check(BouquetService::$calls === 1,'NEXT_REQUEST_STILL_LAZY');
        $check($next->get('bouquets') === BouquetService::$payload,'NEXT_REQUEST_FRESH_PAYLOAD');
        $check($next->get('core.bouquets') === BouquetService::$payload && BouquetService::$calls === 2,'NO_CROSS_REQUEST_SNAPSHOT');
        $container = $next;
    }
    $check($container->get('settings') === ['enable_cache'=>1],'OTHER_SETTINGS_BINDING_PRESERVED');
    $check($container->get('servers') === [1=>['id'=>1]],'OTHER_SERVER_BINDING_PRESERVED');
    echo json_encode(['accepted'=>true,'case'=>$case,'checks'=>$checks],JSON_THROW_ON_ERROR)."\n";
}
