<?php
declare(strict_types=1);
namespace Horus\Ui\Frontend;
require_once __DIR__.'/Transport.php';require_once __DIR__.'/RemoteDatabase.php';require_once __DIR__.'/Reference.php';
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';

final class Runtime {
    private static ?Transport $transport=null;
    private static string $root='';
    private static string $mainOrigin='';
    private static array $classes=[];
    private static array $pdo=[];
    private static array $uploads=[];
    private static array $uploadPaths=[];
    public static function initialize(string $root,string $state): void {
        self::$root=rtrim($root,'/');$config=\HorusConnectProtocol::load($state.'/runtime.json');
        self::$mainOrigin=rtrim($config['main_url'],'/');
        self::$classes=require $root.'/generated-proxies/map.php';
        self::$transport=new Transport($config,$_SERVER['REMOTE_ADDR']??'',hash('sha256',session_id()),static fn()=>self::context());
        spl_autoload_register(static function(string $class): void {if(isset(self::$classes[$class]))require self::$root.'/generated-proxies/'.self::$classes[$class];},true,true);
    }
    public static function context(): array {
        $server=[];foreach(['REQUEST_URI','REQUEST_METHOD','HTTP_HOST','HTTP_X_REQUESTED_WITH','HTTP_USER_AGENT','HTTP_ACCEPT_LANGUAGE','XC_CODE','XC_SCOPE'] as $key)if(isset($_SERVER[$key]))$server[$key]=$_SERVER[$key];
        return ['code_id'=>defined('HORUS_MAIN_CODE_ID')?HORUS_MAIN_CODE_ID:null,'server'=>$server,'get'=>$_GET,'post'=>$_POST,'session'=>$_SESSION??[],'cookie'=>array_diff_key($_COOKIE,[session_name()=>true]),'files'=>self::$uploads,'request'=>class_exists('XcVm\\Core\\Http\\RequestManager',false)?\XcVm\Core\Http\RequestManager::getAll():array_replace_recursive($_GET,$_POST)];
    }
    public static function stageUploads(): void {
        $stage=function(array $file)use(&$stage): array {
            if(is_array($file['tmp_name']??null)){
                $result=$file;
                foreach($file['tmp_name'] as $index=>$tmp){$child=[];foreach(['name','type','tmp_name','error','size'] as $key)$child[$key]=$file[$key][$index]??null;$child=$stage($child);$result['tmp_name'][$index]=$child['tmp_name'];}
                return $result;
            }
            if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){$file['tmp_name']='';return $file;}
            $path=$file['tmp_name']??'';if(!is_string($path)||!is_uploaded_file($path))throw new \InvalidArgumentException('INVALID_BROWSER_UPLOAD');
            $reference=self::call('files.upload.begin',['size'=>(int)$file['size']]);$handle=fopen($path,'rb');if(!$handle)throw new \RuntimeException('UPLOAD_READ');
            try {while(!feof($handle)){$bytes=fread($handle,1048576);if($bytes===false)throw new \RuntimeException('UPLOAD_READ');if($bytes!==''&&self::call('files.write',['id'=>$reference['id'],'data'=>$bytes])!==strlen($bytes))throw new \RuntimeException('UPLOAD_WRITE');}}
            finally{fclose($handle);self::call('files.close',['id'=>$reference['id']]);}
            self::call('files.upload.finish',['path'=>$reference['path'],'sha256'=>hash_file('sha256',$path)]);self::$uploadPaths[$path]=$reference['path'];$file['tmp_name']=$reference['path'];return $file;
        };
        foreach($_FILES as $key=>$file)self::$uploads[$key]=$stage($file);
    }
    public static function mainUpload(string $name): string {if(!is_string(self::$uploads[$name]['tmp_name']??null)||self::$uploads[$name]['tmp_name']==='')throw new \RuntimeException('MAIN_UPLOAD_UNAVAILABLE');return self::$uploads[$name]['tmp_name'];}
    public static function encode(mixed $value): array {
        if($value instanceof \XcVm\Core\Enum\ModuleState)return ['$horus'=>'module-state','value'=>$value->value];
        if($value instanceof \XcVm\Core\Container\ServiceContainer)return ['$horus'=>'main-container'];
        if($value instanceof RemoteObject)return $value->horusReference();
        if($value instanceof RemoteDatabase)return ['$horus'=>'pdo'];
        if($value instanceof \XcVm\Core\Database\Database)return ['$horus'=>'database-handler'];
        if(is_resource($value)){$meta=stream_get_meta_data($value);$uri=$meta['uri']??'';if(preg_match('~^horus-main-handle://([a-f0-9]{24})$~D',$uri,$m))return ['$horus'=>'stream','id'=>$m[1]];}
        throw new \UnexpectedValueException('LOCAL_OBJECT_CANNOT_CROSS_MAIN_BOUNDARY');
    }
    public static function decode(array $reference): mixed {
        if(($reference['$horus']??'')==='m3u-entry'){
            $data=base64_decode((string)($reference['data']??''),true);if($data===false)throw new \UnexpectedValueException('INVALID_M3U_ENTRY');
            $parser=new \M3uParser\M3uParser();$parser->addDefaultTags();foreach($parser->parse("#EXTM3U\n".$data."\n") as $entry)if($entry->getPath()!=='')return $entry;
            throw new \UnexpectedValueException('INVALID_M3U_ENTRY');
        }
        if(($reference['$horus']??'')==='module-state')return \XcVm\Core\Enum\ModuleState::from((string)$reference['value']);
        if(($reference['$horus']??'')==='service') {
            $class=$reference['class']??'';if(!isset(self::$classes[$class])&&$class!=='Redis')throw new \UnexpectedValueException('BACKEND_CLASS_NOT_EXPORTED');
            $object=(new \ReflectionClass($class))->newInstanceWithoutConstructor();if(!$object instanceof RemoteObject)throw new \UnexpectedValueException('INVALID_BACKEND_CLASS');$object->horusAttach((string)$reference['id']);return $object;
        }
        if(($reference['$horus']??'')==='pdo')return self::database();
        if(($reference['$horus']??'')==='database-handler')return $GLOBALS['db'];
        if(($reference['$horus']??'')==='stream')return Filesystem::adopt((string)$reference['id']);
        throw new \UnexpectedValueException('INVALID_BACKEND_REFERENCE');
    }
    public static function call(string $operation,array $params=[]): mixed {
        if(!self::$transport)throw new \RuntimeException('UI_RUNTIME_NOT_CONFIGURED');
        return self::$transport->call($operation,$params,self::encode(...),self::decode(...));
    }
    public static function invoke(string $class,string $method,array $args,?string $id=null): array {
        if($class==='XcVm\\Domain\\Stream\\StreamService'&&$method==='parseM3U'&&($args[1]??true)&&is_string($args[0]??null))$args[0]=self::$uploadPaths[$args[0]]??$args[0];
        return self::call('service.call',array_filter(['class'=>$class,'method'=>$method,'args'=>$args,'id'=>$id],static fn($v)=>$v!==null));
    }
    public static function construct(string $class,array $args): RemoteObject {return self::call('service.create',['class'=>$class,'args'=>$args]);}
    public static function database(bool $migration=false): RemoteDatabase {return self::$pdo[(int)$migration]??=new RemoteDatabase(static fn($op,$args)=>self::call($op,$args),$migration);}
    public static function core(string $method,array $args=[]): mixed {return self::call('core.call',['method'=>$method,'args'=>$args]);}
    public static function codeUrl(array $code): string {
        $suffix='/'.rawurlencode((string)$code['code']).'/';
        return in_array((int)$code['type'],[0,1],true)?HORUS_UI_PANEL_BASE.$suffix:self::$mainOrigin.$suffix;
    }
    public static function versions(array $rows): array {
        $hash=hash_init('sha256');$found=0;
        foreach(\XcVm\Core\Diagnostics\SystemVersions::INTERFACE_FILES as $file){$path=self::$root.'/panel/src/'.$file;if(is_file($path)){hash_update($hash,$file."\0".hash_file('sha256',$path));$found++;}}
        $fingerprint=$found?substr(hash_final($hash),0,12):'';
        foreach($rows as &$row){if($row['id']==='interface'){$row['value']=$fingerprint;$row['state']=$found?'detected':'unknown';}if($row['id']==='php')$row['label']='PHP · MAIN';}unset($row);
        $rows[]=['id'=>'gui-php','label'=>'PHP · GUI','value'=>PHP_VERSION,'help'=>'versions_runtime_help','icon'=>'code','state'=>'detected'];return $rows;
    }
}
