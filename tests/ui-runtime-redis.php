<?php
declare(strict_types=1);
namespace {
    if(extension_loaded('redis')){$p=proc_open([PHP_BINARY,'-n',__FILE__],[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes);exit(is_resource($p)?proc_close($p):1);}
    require __DIR__.'/../runtime/ui-shared/Wire.php';require __DIR__.'/../hosted-ui/full/Reference.php';
}
namespace Horus\Ui\Frontend {
    final class Runtime {
        public static array $calls=[];
        public static function call(string $op,array $args=[]): mixed {
            if($op==='redis.open'){$redis=(new \ReflectionClass('Redis'))->newInstanceWithoutConstructor();$redis->horusAttach(str_repeat('a',24));return $redis;}
            $wire=\Horus\Ui\Wire::value($args,static fn($object)=>$object->horusReference());
            $native=\Horus\Ui\Wire::native(json_decode(json_encode($wire,JSON_THROW_ON_ERROR),true),static fn($ref)=>(object)['backend_reference'=>$ref['id']]);
            self::$calls[]=['operation'=>$op,'params'=>$native];
            if($op==='redis.batch'){
                if(!$native['reference'] instanceof \stdClass||$native['reference']->backend_reference!==str_repeat('a',24))throw new \RuntimeException('Pipeline reference was escaped as user data');
                return ['قناة',1];
            }
            return true;
        }
    }
}
namespace {
    require __DIR__.'/../hosted-ui/full/Redis.php';
    $redis=new Redis();$result=$redis->pipeline()->get('fixture')->del('fixture')->exec();
    if($result!==['قناة',1]||count(Horus\Ui\Frontend\Runtime::$calls)!==1)throw new RuntimeException('Pipeline was not one ordered backend batch');
    $batch=Horus\Ui\Frontend\Runtime::$calls[0]['params'];if(array_column($batch['commands'],'method')!==['get','del'])throw new RuntimeException('Redis command order changed');
    $redis->multi()->set('discarded','value');$redis->discard();if(count(Horus\Ui\Frontend\Runtime::$calls)!==2||Horus\Ui\Frontend\Runtime::$calls[1]['params']['method']!=='unwatch')throw new RuntimeException('Discard sent queued writes');
    echo "PASS Original Redis facade batches retain backend references and discard does not send writes\n";
}
