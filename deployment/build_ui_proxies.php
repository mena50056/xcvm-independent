<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/panel/src/vendor/autoload.php';
$options=getopt('',['out:']);$directory=$options['out']??'';if(!str_starts_with($directory,'/')||$directory==='/'||file_exists($directory))throw new RuntimeException('Use a new absolute proxy output directory');mkdir($directory,0755,true);
$classes=require dirname(__DIR__).'/runtime/ui-shared/Services.php';$map=[];
function proxyType(?ReflectionType $type): string {
    if($type===null)return '';
    if($type instanceof ReflectionUnionType)return implode('|',array_map(proxyType(...),$type->getTypes()));
    if($type instanceof ReflectionIntersectionType)return implode('&',array_map(proxyType(...),$type->getTypes()));
    $name=$type->getName();$value=$type->isBuiltin()||in_array($name,['self','static','parent'],true)?$name:'\\'.$name;
    return $type->allowsNull()&&!in_array($name,['mixed','null'],true)?'?'.$value:$value;
}
function proxyParameter(ReflectionParameter $p): string {
    $type=proxyType($p->getType());$code=($type!==''?$type.' ':'').($p->isPassedByReference()?'&':'').($p->isVariadic()?'...':'').'$'.$p->getName();
    if($p->isDefaultValueAvailable()&&!$p->isVariadic()){
        if($p->isDefaultValueConstant()){$constant=$p->getDefaultValueConstantName();$value=str_starts_with($constant,'\\')||preg_match('/^(self|static|parent)::/',$constant)?$constant:'\\'.$constant;}
        else $value=var_export($p->getDefaultValue(),true);
        $code.=' = '.$value;
    }
    return $code;
}
foreach($classes as $class){
    if($class==='XcVm\\Core\\Auth\\AuthRepository')continue; // Its route identity stays local; only maintenance methods delegate.
    $r=new ReflectionClass($class);if($r->getParentClass())throw new RuntimeException('Proxy parent requires an explicit adapter: '.$class);
    $namespace=$r->getNamespaceName();$short=$r->getShortName();$interfaces=array_map(static fn($name)=>'\\'.$name,$r->getInterfaceNames());$interfaces[]='\\Horus\\Ui\\Frontend\\RemoteObject';
    $code="<?php\ndeclare(strict_types=1);\n// Generated from the original public signatures; implementation remains on MAIN.\nnamespace ".$namespace.";\nclass ".$short.' implements '.implode(',',$interfaces)." {\nuse \\Horus\\Ui\\Frontend\\Reference;\n";
    foreach($r->getReflectionConstants() as $constant)if($constant->isPublic())$code.='public const '.$constant->getName().' = '.var_export($constant->getValue(),true).";\n";
    foreach($r->getMethods(ReflectionMethod::IS_PUBLIC) as $method){
        if($method->isDestructor()||str_starts_with($method->getName(),'__')&&!$method->isConstructor())continue;
        if($method->returnsReference())throw new RuntimeException('Reference return needs an adapter: '.$class.'::'.$method->getName());
        $params=implode(', ',array_map(proxyParameter(...),$method->getParameters()));$return=proxyType($method->getReturnType());
        if($return==='never')throw new RuntimeException('Terminating backend method cannot be proxied: '.$class.'::'.$method->getName());
        $code.='public '.($method->isStatic()?'static ':'').'function '.$method->getName().'('.$params.')'.($return!==''?': '.$return:'')." {\n";
        if($method->getName()==='setDb'){$code.="return;\n}\n";continue;}
        if($class==='XcVm\\Core\\Updates\\IndependentUpdates'&&$method->getName()==='csrfToken'){$code.='if(session_status()===PHP_SESSION_NONE)\\XcVm\\Core\\Bootstrap\\Stage\\SessionStage::startSession();$_SESSION["independent_update_csrf"]??=bin2hex(random_bytes(32));$token=$_SESSION["independent_update_csrf"];session_write_close();return $token;' . "\n}\n";continue;}
        if($class==='XcVm\\Core\\Cache\\FileCache'&&$method->getName()==='remember'){$code.='$value=$this->get($key,$maxAge);if($value===false){$value=$read();if($value!==false)$this->set($key,$value);}return $value;' . "\n}\n";continue;}
        if($method->isConstructor()){$code.='$value=\\Horus\\Ui\\Frontend\\Runtime::construct(self::class,func_get_args());$this->horusAttach($value->horusReference()["id"]);'."\n}\n";continue;}
        $code.='$reply=\\Horus\\Ui\\Frontend\\Runtime::invoke(self::class,'.var_export($method->getName(),true).',func_get_args()'.($method->isStatic()?'':',$this->horusReference()["id"]').");\n";
        foreach($method->getParameters() as $index=>$param)if($param->isPassedByReference())$code.='if(array_key_exists('.$index.',$reply["out"]))$'.$param->getName().'=$reply["out"]['.$index."];\n";
        $code.=($return==='void'?'return;':'return $reply["result"];')."\n}\n";
    }
    $code.="}\n";$file=str_replace('\\','_',$class).'.php';file_put_contents($directory.'/'.$file,$code);$map[$class]=$file;
}
file_put_contents($directory.'/map.php',"<?php\nreturn ".var_export($map,true).";\n");echo 'Generated '.count($map)." original service proxies without altering GUI templates.\n";
