<?php
declare(strict_types=1);
// The full GUI runtime deliberately has no direct Redis extension/socket.
if(class_exists('Redis',false))throw new RuntimeException('Full UI PHP must not load phpredis; Redis remains on MAIN');
if(!class_exists('RedisException',false)){class RedisException extends RuntimeException {}}

class Redis implements \Horus\Ui\Frontend\RemoteObject {
    use \Horus\Ui\Frontend\Reference;
    public const MULTI=1,PIPELINE=2,OPT_SERIALIZER=1,OPT_READ_TIMEOUT=3,OPT_TCP_KEEPALIVE=6,SERIALIZER_NONE=0,SERIALIZER_PHP=1,SERIALIZER_IGBINARY=2;
    private ?array $batch=null;
    private int $batchMode=self::PIPELINE;
    public function __construct(){ $value=\Horus\Ui\Frontend\Runtime::call('redis.open');$this->horusAttach($value->horusReference()['id']); }
    public function connect(mixed ...$args): bool {return true;}
    public function pconnect(mixed ...$args): bool {return true;}
    public function auth(mixed ...$args): bool {return true;}
    public function multi(int $mode=self::MULTI): self {if($this->batch!==null)throw new RuntimeException('Nested Redis batch');if(!in_array($mode,[self::MULTI,self::PIPELINE],true))throw new InvalidArgumentException('Invalid Redis batch mode');$this->batch=[];$this->batchMode=$mode;return $this;}
    public function pipeline(): self {return $this->multi(self::PIPELINE);}
    public function exec(): array|false {if($this->batch===null)throw new RuntimeException('Redis batch not started');$commands=$this->batch;$this->batch=null;return \Horus\Ui\Frontend\Runtime::call('redis.batch',['reference'=>$this,'mode'=>$this->batchMode,'commands'=>$commands]);}
    public function discard(): bool {$this->batch=null;$this->__call('unwatch',[]);return true;}
    public function __call(string $method,array $args): mixed {if($this->batch!==null){$this->batch[]=['method'=>$method,'args'=>$args];return $this;}return \Horus\Ui\Frontend\Runtime::call('service.call',['class'=>'Redis','id'=>$this->horusReference()['id'],'method'=>$method,'args'=>$args]);}
}
