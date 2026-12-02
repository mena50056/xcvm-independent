<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

final class JobStore {
    public function __construct(public readonly string $root) {self::directory($root);}
    public static function directory(string $path): void {if(is_link($path)||!is_dir($path)&&!mkdir($path,0700,true))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');chmod($path,0700);}
    public static function scope(string $scope): string {if(!preg_match('/^[a-f0-9]{64}$/D',$scope))throw new \RuntimeException('MIGRATION_SCOPE');return $scope;}
    public static function id(string $id): string {if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \RuntimeException('MIGRATION_JOB');return $id;}
    public function folder(string $scope,string $id): string {$scope=self::scope($scope);$id=self::id($id);$dir=$this->root.'/'.$scope.'/'.$id;if(!is_dir($dir)||is_link($this->root.'/'.$scope)||is_link($dir))throw new \RuntimeException('MIGRATION_JOB');return $dir;}
    public static function json(string $file): array {if(!is_file($file)||is_link($file)||filesize($file)>2097152||(fileperms($file)&0077)!==0)throw new \RuntimeException('MIGRATION_PRIVATE_PATH');$out=json_decode((string)file_get_contents($file),true,64,JSON_THROW_ON_ERROR);if(!is_array($out))throw new \RuntimeException('MIGRATION_METADATA');return $out;}
    public static function write(string $file,array $data): void {
        if(!is_dir(dirname($file))||is_link(dirname($file))||is_link($file))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');$raw=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if(strlen($raw)>2097152)throw new \RuntimeException('MIGRATION_METADATA_LIMIT');$tmp=dirname($file).'/.write-'.bin2hex(random_bytes(10));$f=fopen($tmp,'x');if(!$f)throw new \RuntimeException('MIGRATION_WRITE');chmod($tmp,0600);
        try{if(fwrite($f,$raw)!==strlen($raw))throw new \RuntimeException('MIGRATION_WRITE');fflush($f);fsync($f);fclose($f);$f=null;if(!rename($tmp,$file))throw new \RuntimeException('MIGRATION_WRITE');}finally{if(is_resource($f))fclose($f);if(is_file($tmp))unlink($tmp);}
    }
    public function read(string $scope,string $id): array {$job=self::json($this->folder($scope,$id).'/job.json');if(($job['scope']??null)!==$scope||($job['id']??null)!==$id)throw new \RuntimeException('MIGRATION_SCOPE');return $job;}
    public function save(array $job): void {$job['updated']=time();self::write($this->folder($job['scope'],$job['id']).'/job.json',$job);}
    public function locked(string $scope,string $id,\Closure $fn,bool $wait=false): mixed {$file=$this->folder($scope,$id).'/job.lock';if(is_link($file))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');$lock=fopen($file,'c');chmod($file,0600);if(!flock($lock,LOCK_EX|($wait?0:LOCK_NB))){fclose($lock);throw new \RuntimeException('MIGRATION_BUSY');}try{return $fn($this->read($scope,$id));}finally{flock($lock,LOCK_UN);fclose($lock);}}
    public function queueLock() {$file=$this->root.'/queue.lock';if(is_link($file))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');$lock=fopen($file,'c');chmod($file,0600);flock($lock,LOCK_EX);return $lock;}
    public function pending(): ?array {
        foreach(glob($this->root.'/*/*/job.json')?:[] as $file){$scope=basename(dirname($file,2));$id=basename(dirname($file));try{$job=$this->read($scope,$id);if(in_array($job['state'],['queued','analyzing','planning','applying'],true))return [$scope,$id];}catch(\Throwable){}}return null;
    }
    public function create(string $scope,string $name,int $size): array {
        self::scope($scope);if($size<1||$size>SourceArchive::MAX_UPLOAD||strlen($name)>200||strpbrk($name,"/\\\0")!==false||preg_match('/[\x00-\x1f\x7f]/',$name))throw new \RuntimeException('MIGRATION_UPLOAD_LIMIT');if(disk_free_space($this->root)<$size*3+536870912)throw new \RuntimeException('MIGRATION_DISK_SPACE');$scopeRoot=$this->root.'/'.$scope;self::directory($scopeRoot);
        $lock=fopen($scopeRoot.'/create.lock','c');chmod($scopeRoot.'/create.lock',0600);flock($lock,LOCK_EX);try{
            $folders=array_filter(glob($scopeRoot.'/*',GLOB_ONLYDIR)?:[],static fn($p)=>!is_link($p)&&preg_match('/^[a-f0-9]{32}$/D',basename($p)));if(count($folders)>=20)throw new \RuntimeException('MIGRATION_HISTORY_LIMIT');
            $id=bin2hex(random_bytes(16));$dir=$scopeRoot.'/'.$id;self::directory($dir);$h=fopen($dir.'/upload.bin','x');chmod($dir.'/upload.bin',0600);fclose($h);
            $job=['id'=>$id,'scope'=>$scope,'name'=>$name,'size'=>$size,'uploaded'=>0,'state'=>'uploading','phase'=>'uploading','created'=>time(),'updated'=>time(),'attempts'=>0];$this->save($job);return $job;
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public function append(array $job,int $offset,string $encoded,string $checksum): array {
        if($job['state']!=='uploading'||$offset<0||strlen($encoded)>699052||!preg_match('/^[a-f0-9]{64}$/D',$checksum))throw new \RuntimeException('MIGRATION_UPLOAD_STATE');$bytes=base64_decode($encoded,true);if($bytes===false||strlen($bytes)<1||strlen($bytes)>524288||!hash_equals($checksum,hash('sha256',$bytes))||$offset+strlen($bytes)>$job['size'])throw new \RuntimeException('MIGRATION_CHUNK');
        $file=$this->folder($job['scope'],$job['id']).'/upload.bin';if(is_link($file))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');clearstatcache(true,$file);$size=filesize($file);$f=fopen($file,'r+b');if(!$f)throw new \RuntimeException('MIGRATION_WRITE');
        try{if($offset<$size){if($offset+strlen($bytes)>$size)throw new \RuntimeException('MIGRATION_UPLOAD_OFFSET');fseek($f,$offset);$old=fread($f,strlen($bytes));if($old!==$bytes)throw new \RuntimeException('MIGRATION_UPLOAD_MISMATCH');}
            elseif($offset===$size){if(disk_free_space(dirname($file))<1073741824+strlen($bytes))throw new \RuntimeException('MIGRATION_DISK_SPACE');fseek($f,$offset);$n=0;while($n<strlen($bytes)){$written=fwrite($f,substr($bytes,$n));if(!$written)throw new \RuntimeException('MIGRATION_WRITE');$n+=$written;}fflush($f);fsync($f);$size+=strlen($bytes);}else throw new \RuntimeException('MIGRATION_UPLOAD_OFFSET');
        }finally{fclose($f);}$job['uploaded']=$size;$this->save($job);return ['offset'=>$offset+strlen($bytes),'uploaded'=>$size];
    }
    public function seal(array $job): array {
        if($job['state']==='uploaded')return $job;if($job['state']!=='uploading')throw new \RuntimeException('MIGRATION_UPLOAD_STATE');$file=$this->folder($job['scope'],$job['id']).'/upload.bin';clearstatcache(true,$file);if(is_link($file)||filesize($file)!==$job['size'])throw new \RuntimeException('MIGRATION_UPLOAD_INCOMPLETE');$job['sha256']=hash_file('sha256',$file);$job['uploaded']=$job['size'];$job['state']='uploaded';$job['phase']='uploaded';$this->save($job);return $job;
    }
    private function key(): string {$path=$this->root.'/passphrase.key';$lock=fopen($this->root.'/key.lock','c');chmod($this->root.'/key.lock',0600);flock($lock,LOCK_EX);try{if(!file_exists($path)){$key=random_bytes(32);$f=fopen($path,'x');chmod($path,0600);fwrite($f,$key);fflush($f);fsync($f);fclose($f);}if(is_link($path)||filesize($path)!==32||(fileperms($path)&0077)!==0)throw new \RuntimeException('MIGRATION_PRIVATE_PATH');return (string)file_get_contents($path);}finally{flock($lock,LOCK_UN);fclose($lock);}}
    public function secret(string $plain): string {$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);return base64_encode($nonce.sodium_crypto_secretbox($plain,$nonce,$this->key()));}
    public function open(string $sealed): string {$raw=base64_decode($sealed,true);if($raw===false||strlen($raw)<40)throw new \RuntimeException('MIGRATION_DECRYPT_FAILED');$v=sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),$this->key());if($v===false)throw new \RuntimeException('MIGRATION_DECRYPT_FAILED');return $v;}
    public function list(string $scope): array {
        self::scope($scope);$dir=$this->root.'/'.$scope;if(!is_dir($dir)||is_link($dir))return [];$out=[];foreach(glob($dir.'/*/job.json')?:[] as $file){$id=basename(dirname($file));if(!preg_match('/^[a-f0-9]{32}$/D',$id))continue;try{$out[]=$this->read($scope,$id);}catch(\Throwable){}}usort($out,static fn($a,$b)=>$b['created']<=>$a['created']);return array_slice($out,0,20);
    }
    public static function public(array $job,bool $details=true): array {
        $out=array_intersect_key($job,array_flip(['id','name','size','uploaded','sha256','state','phase','created','updated','progress','error','result','attempts','profile','format']));if($details){foreach(['analysis','plan'] as $key)if(isset($job[$key]))$out[$key]=$job[$key];}return $out;
    }
    public function remove(array $job): void {
        if(in_array($job['state'],['queued','analyzing','planning','applying'],true))throw new \RuntimeException('MIGRATION_BUSY');$dir=$this->folder($job['scope'],$job['id']);$real=realpath($dir);$parent=realpath($this->root.'/'.$job['scope']);if($real===false||$parent===false||dirname($real)!==$parent)throw new \RuntimeException('MIGRATION_PRIVATE_PATH');
        foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $file){$path=$file->getPathname();if($file->isLink()||!$file->isDir())unlink($path);else rmdir($path);}rmdir($dir);
    }
}
