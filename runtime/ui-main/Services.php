<?php
declare(strict_types=1);
namespace Horus\Ui\Main;

final class Services {
    private array $objects=[];
    private array $objectIds=[];
    private array $allowed;
    public function __construct(private Files $files,private string $uiRoot,private string $mainRoot) {$this->allowed=array_fill_keys(require dirname(__DIR__).'/ui-shared/Services.php',true);}
    public function object(mixed $value): array {
        if($value instanceof \M3uParser\M3uEntry)return ['$horus'=>'m3u-entry','data'=>base64_encode((string)$value)];
        if($value instanceof \XcVm\Core\Enum\ModuleState)return ['$horus'=>'module-state','value'=>$value->value];
        if(is_resource($value))return ['$horus'=>'stream','id'=>$this->files->adopt($value)];
        if($value instanceof \XcVm\Core\Database\Database)return ['$horus'=>'database-handler'];
        if($value instanceof \PDO)return ['$horus'=>'pdo'];
        $class=get_class($value);if($class!=='Redis'&&!isset($this->allowed[$class]))throw new \UnexpectedValueException('UNEXPORTED_BACKEND_OBJECT:'.$class);
        $oid=spl_object_id($value);$id=$this->objectIds[$oid]??=bin2hex(random_bytes(12));$this->objects[$id]=$value;return ['$horus'=>'service','class'=>$class,'id'=>$id];
    }
    public function native(array $reference): mixed {
        if(($reference['$horus']??'')==='module-state')return \XcVm\Core\Enum\ModuleState::from((string)$reference['value']);
        if(($reference['$horus']??'')==='main-container')return \XcVm\Core\Container\ServiceContainer::getInstance();
        if(($reference['$horus']??'')==='service'){$id=$reference['id']??'';$value=$this->objects[$id]??null;if(!$value||get_class($value)!==($reference['class']??''))throw new \InvalidArgumentException('INVALID_BACKEND_OBJECT');return $value;}
        if(($reference['$horus']??'')==='stream')return $this->files->handle((string)($reference['id']??''));
        if(($reference['$horus']??'')==='database-handler'){global $db;return $db;}
        if(($reference['$horus']??'')==='pdo'){global $db;return $db->dbh;}
        throw new \InvalidArgumentException('INVALID_BACKEND_REFERENCE');
    }
    public function argument(mixed $value): mixed {
        if(is_array($value)){foreach($value as $key=>$item)$value[$key]=$this->argument($item);return $value;}
        if(!is_string($value))return $value;
        if(str_starts_with($value,'horus-main://'))return $this->files->path($value);
        if($this->uiRoot!==''&&($value===$this->uiRoot||str_starts_with($value,$this->uiRoot.'/')))return $this->mainRoot.substr($value,strlen($this->uiRoot));
        if($value==='__HORUS_MAIN_OPENSSL_EXTRA__')return OPENSSL_EXTRA;
        return $value;
    }
    private function method(string $class,string $method): \ReflectionMethod {
        if($class==='XcVm\\Domain\\Line\\NativeTrendGateway'&&!in_array($method,['status','save'],true))throw new \InvalidArgumentException('BACKEND_METHOD_DENIED');
        if($class==='XcVm\\Domain\\Line\\ActiveCodeGroupService'&&!in_array($method,['listGroups','getGroup','save','archive','delete','generate'],true))throw new \InvalidArgumentException('BACKEND_METHOD_DENIED');
        if($class==='XcVm\\Domain\\Line\\ActiveCodeService'&&!in_array($method,['generateBatchName','generateCodes','getByCode','getById','getResellersWithCodes','getRecentBatchNames','getResellersForAssignment','massAction','deleteCode','updateCode','getBatchSummary','exportBatchTxt','listCodes','getCodeDetails','resetDevice','exportBatchJson','lineAwaitsRedemption','reference','checkCode'],true))throw new \InvalidArgumentException('BACKEND_METHOD_DENIED');
        if($class==='XcVm\\Domain\\External\\CatalogMirror'&&!in_array($method,['overview','save','schedule','preview','start','sync','job','categoryReview','approveCategories','previewNames','categoryOptions','additionChoices','additionDraft','additionItems','additionSave','additionApply'],true))throw new \InvalidArgumentException('BACKEND_METHOD_DENIED');
        if($class==='XcVm\\Domain\\Migration\\MigrationService'&&$method!=='request')throw new \InvalidArgumentException('BACKEND_METHOD_DENIED');
        if(!isset($this->allowed[$class])||!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D',$method)||in_array($method,['setDb'],true))throw new \InvalidArgumentException('BACKEND_METHOD_DENIED');
        if($class==='XcVm\\Domain\\Backup\\RecoveryBundle'&&!in_array($method,['configured','setPassphrase'],true))throw new \InvalidArgumentException('MAIN_RECOVERY_SECRET_STAYS_ON_MAIN');
        if($class==='XcVm\\Core\\Updates\\IndependentUpdates'&&$method==='csrfToken')throw new \InvalidArgumentException('GUI_SESSION_STAYS_ON_GUI');
        $reflection=new \ReflectionMethod($class,$method);
        if(!$reflection->isPublic()||$reflection->isConstructor()||$reflection->isDestructor()||($reflection->getReturnType() instanceof \ReflectionNamedType&&$reflection->getReturnType()->getName()==='never'))throw new \InvalidArgumentException('BACKEND_METHOD_DENIED');
        return $reflection;
    }
    public function run(string $operation,array $params): mixed {
        $class=$params['class']??'';$method=$params['method']??'';$args=$params['args']??[];
        if(!is_string($class)||!is_array($args))throw new \InvalidArgumentException('INVALID_BACKEND_CALL');$args=$this->argument($args);
        if($operation==='service.create'){
            if(!isset($this->allowed[$class]))throw new \InvalidArgumentException('BACKEND_CLASS_DENIED');
            if($class==='XcVm\\Core\\Cache\\FileCache'){$directory=(string)($args[0]??'');$this->files->path($this->files->uri(rtrim($directory,'/')));}
            return (new \ReflectionClass($class))->newInstanceArgs($args);
        }
        $object=isset($params['id'])?($this->objects[$params['id']]??null):null;
        if(isset($params['id'])&&(!$object||get_class($object)!==$class))throw new \InvalidArgumentException('INVALID_BACKEND_OBJECT');
        if($operation==='service.property') {
            $name=$params['name']??'';if(!$object||!is_string($name)||!property_exists($object,$name))throw new \InvalidArgumentException('PUBLIC_BACKEND_PROPERTY_REQUIRED');
            $property=new \ReflectionProperty($object,$name);if(!$property->isPublic()||$property->isStatic())throw new \InvalidArgumentException('PUBLIC_BACKEND_PROPERTY_REQUIRED');
            if(($params['action']??'')==='isset')return isset($object->$name);
            if(($params['action']??'')==='set'){if($property->isReadOnly())throw new \InvalidArgumentException('READONLY_BACKEND_PROPERTY');$object->$name=$params['value']??null;return null;}
            return $object->$name;
        }
        if($class==='Redis') {
            if(!$object||!method_exists($object,$method)||in_array(strtolower($method),['connect','pconnect','auth','rawcommand','config','slaveof','replicaof','module','migrate','restore'],true))throw new \InvalidArgumentException('REDIS_METHOD_DENIED');
            return $object->$method(...$args);
        }
        $reflection=$this->method($class,$method);if(!$reflection->isStatic()&&!$object)throw new \InvalidArgumentException('BACKEND_INSTANCE_REQUIRED');
        if($class==='XcVm\\Core\\Cache\\FileCache'){
            if(in_array($method,['get','set','delete','has','getPath','getAge','setCache','getCache','delCache','deleteCache'],true)){
                $key=$args[0]??null;if(!is_string($key)&&!is_int($key))throw new \InvalidArgumentException('CACHE_KEY_REQUIRED');
                $base=$object?$object->getBasePath():\XcVm\Core\Cache\FileCache::defaultPath();$this->files->path($this->files->uri($base.(string)$key));
            }
            if(in_array($method,['writeAtomic','cleanStaleTemps'],true))$this->files->path($this->files->uri(rtrim((string)($args[0]??''),'/')));
        }
        $refArgs=[];foreach($args as &$value)$refArgs[]=&$value;unset($value);
        $result=$reflection->invokeArgs($object,$refArgs);$out=[];foreach($reflection->getParameters() as $index=>$param)if($param->isPassedByReference()&&array_key_exists($index,$args))$out[$index]=$args[$index];
        if($class==='XcVm\\Core\\Cache\\FileCache'&&in_array($method,['getPath','getBasePath','defaultPath'],true)&&is_string($result))$result=$this->files->uri($result);
        return ['result'=>$result,'out'=>$out];
    }
}
