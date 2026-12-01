<?php
declare(strict_types=1);
namespace Horus\Ui\Main;

/** Only MAIN's data roots are addressable, never configuration keys or PHP source. */
final class Files {
    private array $handles=[];
    private array $uploads=[];
    private int $uploadBytes=0;
    public function __construct(private array $roots) {}
    public function path(string $uri,bool $pattern=false): string {
        $url=parse_url($uri);$root=$this->roots[$url['host']??'']??null;
        if(!$root||($url['scheme']??'')!=='horus-main'||isset($url['query'])||isset($url['fragment'])||isset($url['user'])||isset($url['port']))throw new \InvalidArgumentException('MAIN_DATA_PATH_REQUIRED');
        $relative=ltrim($url['path']??'','/');
        if(str_contains($relative,"\0")||str_contains($relative,'\\')||in_array('..',explode('/',$relative),true)||!$pattern&&strpbrk($relative,'*?[')!==false)throw new \InvalidArgumentException('MAIN_DATA_PATH_DENIED');
        $base=realpath($root);if($base===false)throw new \RuntimeException('MAIN_DATA_ROOT_MISSING');
        $target=$base.($relative!==''?'/'.$relative:'');$check=$target;
        if($pattern)$check=dirname($check);
        while(!file_exists($check)&&!is_link($check)&&$check!==dirname($check))$check=dirname($check);
        $real=realpath($check);
        if($real===false||$real!==$base&&!str_starts_with($real,$base.'/'))throw new \InvalidArgumentException('MAIN_DATA_PATH_DENIED');
        return $target;
    }
    public function uri(string $path): string {
        foreach($this->roots as $name=>$root){$base=realpath($root);if($base!==false&&($path===$base||str_starts_with($path,$base.'/')))return 'horus-main://'.$name.substr($path,strlen($base));}
        throw new \InvalidArgumentException('MAIN_DATA_PATH_DENIED');
    }
    public function adopt($handle): string {if(!is_resource($handle)||get_resource_type($handle)!=='stream')throw new \InvalidArgumentException('STREAM_REQUIRED');$id=bin2hex(random_bytes(12));$this->handles[$id]=$handle;return $id;}
    public function handle(string $id) {if(!isset($this->handles[$id]))throw new \InvalidArgumentException('INVALID_STREAM_HANDLE');return $this->handles[$id];}
    public function run(string $op,array $a): mixed {
        if($op==='files.upload.begin'){
            $size=$a['size']??null;
            if(!is_int($size)||$size<0||$this->uploadBytes+$size>134217728||count($this->uploads)>=20)throw new \InvalidArgumentException('UPLOAD_LIMIT');
            $directory=rtrim($this->roots['tmp'],'/').'/ui-uploads';
            if(!is_dir($directory)&&!mkdir($directory,0700,true))throw new \RuntimeException('UPLOAD_DIRECTORY');
            $base=realpath($this->roots['tmp']);if(is_link($directory)||realpath(dirname($directory))!==$base)throw new \RuntimeException('UPLOAD_DIRECTORY');
            $path=tempnam($directory,'request-');if($path===false)throw new \RuntimeException('UPLOAD_STAGE');chmod($path,0600);
            $uri=$this->uri($path);$this->uploads[$uri]=['path'=>$path,'size'=>$size,'sealed'=>false];$this->uploadBytes+=$size;
            return ['path'=>$uri,'id'=>$this->adopt(fopen($path,'r+b'))];
        }
        if($op==='files.upload.finish'){
            $uri=(string)($a['path']??'');$upload=$this->uploads[$uri]??null;
            if(!$upload||$upload['sealed']||!is_string($a['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$a['sha256']))throw new \InvalidArgumentException('UPLOAD_REFERENCE');
            clearstatcache(true,$upload['path']);
            if(filesize($upload['path'])!==$upload['size']||!hash_equals($a['sha256'],hash_file('sha256',$upload['path'])))throw new \RuntimeException('UPLOAD_INTEGRITY');
            $this->uploads[$uri]['sealed']=true;return true;
        }
        if(isset($a['id'])) {
            $id=(string)$a['id'];$h=$this->handle($id);
            return match($op){
                'files.read'=>fread($h,max(0,min(1048576,(int)($a['length']??262144)))),
                'files.write'=>$this->write($h,(string)($a['data']??'')),
                'files.seek'=>fseek($h,(int)($a['offset']??0),(int)($a['whence']??SEEK_SET)),
                'files.tell'=>ftell($h),'files.eof'=>feof($h),'files.stat'=>fstat($h),
                'files.flush'=>fflush($h),'files.truncate'=>ftruncate($h,(int)$a['size']),
                'files.lock'=>flock($h,(int)$a['operation']),
                'files.close'=>$this->close($id),default=>throw new \InvalidArgumentException('STREAM_OPERATION_DENIED')};
        }
        $path=$this->path((string)($a['path']??''),$op==='files.glob');
        return match($op){
            'files.stat'=>@stat($path),
            'files.lstat'=>@lstat($path),
            'files.open'=>$this->open($path,(string)($a['mode']??'rb')),
            'files.unlink'=>is_file($path)||is_link($path)?unlink($path):false,
            'files.rename'=>rename($path,$this->path((string)$a['to'])),
            'files.mkdir'=>is_dir($path)||mkdir($path,0700,!empty($a['recursive'])),
            'files.rmdir'=>rmdir($path),
            'files.list'=>scandir($path),
            'files.glob'=>array_map(fn($p)=>$this->uri($p),glob($path,(int)($a['flags']??0))?:[]),
            'files.realpath'=>($real=realpath($path))?$this->uri($real):false,
            'files.temp'=>$this->temporary($path,(string)($a['prefix']??'ui-')),
            default=>throw new \InvalidArgumentException('FILES_OPERATION_DENIED')};
    }
    private function write($handle,string $data): int|false {
        if(strlen($data)>1048576)throw new \InvalidArgumentException('WRITE_SIZE');
        $path=stream_get_meta_data($handle)['uri']??'';
        foreach($this->uploads as $upload)if($upload['path']===$path&&($upload['sealed']||ftell($handle)+strlen($data)>$upload['size']))throw new \InvalidArgumentException('UPLOAD_SIZE');
        return fwrite($handle,$data);
    }
    /** Browser temp paths are never accepted; only this worker's verified stages. */
    public function uploadedContext(array $files): array {
        $convert=function(array $file)use(&$convert): array {
            if(is_array($file['tmp_name']??null)){
                $result=$file;
                foreach($file['tmp_name'] as $index=>$tmp){$child=[];foreach(['name','type','tmp_name','error','size'] as $key)$child[$key]=$file[$key][$index]??null;$child=$convert($child);$result['tmp_name'][$index]=$child['tmp_name'];}
                return $result;
            }
            if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){$file['tmp_name']='';return $file;}
            $upload=$this->uploads[$file['tmp_name']??'']??null;
            if(!$upload||!$upload['sealed']||(int)($file['size']??-1)!==$upload['size'])throw new \InvalidArgumentException('UPLOAD_REFERENCE');
            $file=array_intersect_key($file,array_flip(['name','type','tmp_name','error','size']));$file['tmp_name']=$upload['path'];return $file;
        };
        foreach($files as $key=>$file){if(!is_array($file))throw new \InvalidArgumentException('UPLOAD_CONTEXT');$files[$key]=$convert($file);}
        return $files;
    }
    private function temporary(string $directory,string $prefix): string {if(!preg_match('/^[A-Za-z0-9_.-]{1,40}$/D',$prefix))throw new \InvalidArgumentException('TEMP_PREFIX');$path=tempnam($directory,$prefix);if($path===false||dirname($path)!==realpath($directory))throw new \RuntimeException('MAIN_TEMP_FAILED');chmod($path,0600);return $this->uri($path);}
    private function open(string $path,string $mode): string|false {if(!preg_match('/^[rawxc][bt+]{0,2}$/D',$mode))throw new \InvalidArgumentException('OPEN_MODE');$h=@fopen($path,$mode);return $h?$this->adopt($h):false;}
    private function close(string $id): bool {$handle=$this->handles[$id];unset($this->handles[$id]);return fclose($handle);}
    public function closeAll(): void {foreach(array_keys($this->handles) as $id)$this->close($id);foreach($this->uploads as $upload)if(is_file($upload['path']))@unlink($upload['path']);$this->uploads=[];}
}
