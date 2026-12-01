<?php
declare(strict_types=1);
namespace Horus\Ui\Frontend;

final class Filesystem {
    public static function register(): void {foreach(['horus-main','horus-main-handle'] as $scheme)if(!in_array($scheme,stream_get_wrappers(),true))stream_wrapper_register($scheme,MainStream::class);}
    public static function adopt(string $id) {if(!preg_match('/^[a-f0-9]{24}$/D',$id))throw new \InvalidArgumentException('STREAM_REFERENCE');$h=fopen('horus-main-handle://'.$id,'r+');if(!$h)throw new \RuntimeException('MAIN_STREAM_UNAVAILABLE');return $h;}
    public static function glob(string $pattern,int $flags=0): array|false {return str_starts_with($pattern,'horus-main://')?Runtime::call('files.glob',['path'=>$pattern,'flags'=>$flags]):glob($pattern,$flags);}
    public static function temporary(string $directory,string $prefix): string|false {return str_starts_with($directory,'horus-main://')?Runtime::call('files.temp',['path'=>$directory,'prefix'=>$prefix]):tempnam($directory,$prefix);}
}

/** PHP's normal file/lock functions operate on MAIN stream handles. */
final class MainStream {
    public $context;
    private string $id='';
    private string $buffer='';
    private int $position=0;
    private array $entries=[];
    private int $entry=0;
    private function request(string $op,array $args=[]): mixed {return Runtime::call('files.'.$op,['id'=>$this->id]+$args);}
    public function stream_open(string $path,string $mode,int $options,?string &$openedPath): bool {
        if(str_starts_with($path,'horus-main-handle://'))$this->id=substr($path,strlen('horus-main-handle://'));
        else {$id=Runtime::call('files.open',['path'=>$path,'mode'=>$mode]);if($id===false)return false;$this->id=$id;}
        if(!preg_match('/^[a-f0-9]{24}$/D',$this->id))throw new \RuntimeException('STREAM_REFERENCE');
        $this->position=(int)$this->request('tell');$openedPath=$path;return true;
    }
    public function stream_read(int $count): string {if(strlen($this->buffer)<$count)$this->buffer.=$this->request('read',['length'=>max(262144,$count-strlen($this->buffer))]);$result=substr($this->buffer,0,$count);$this->buffer=substr($this->buffer,strlen($result));$this->position+=strlen($result);return $result;}
    public function stream_write(string $data): int {
        if($this->buffer!==''){$this->request('seek',['offset'=>-strlen($this->buffer),'whence'=>SEEK_CUR]);$this->buffer='';}
        $written=0;while($written<strlen($data)){$n=$this->request('write',['data'=>substr($data,$written,1048576)]);if(!$n)break;$written+=$n;}$this->position+=$written;return $written;
    }
    public function stream_tell(): int {return $this->position;}
    public function stream_eof(): bool {return $this->buffer===''&&$this->request('eof');}
    public function stream_seek(int $offset,int $whence=SEEK_SET): bool {if($whence===SEEK_CUR)$offset-=strlen($this->buffer);$this->buffer='';$ok=$this->request('seek',['offset'=>$offset,'whence'=>$whence])===0;$this->position=(int)$this->request('tell');return $ok;}
    public function stream_stat(): array|false {return $this->request('stat');}
    public function stream_flush(): bool {return $this->request('flush');}
    public function stream_lock(int $operation): bool {return $this->request('lock',['operation'=>$operation]);}
    public function stream_truncate(int $size): bool {return $this->request('truncate',['size'=>$size]);}
    public function stream_close(): void {if($this->id!==''){$this->request('close');$this->id='';}}
    public function stream_set_option(int $option,int $arg1,int $arg2): bool {return in_array($option,[STREAM_OPTION_BLOCKING,STREAM_OPTION_READ_BUFFER,STREAM_OPTION_WRITE_BUFFER],true);}
    public function url_stat(string $path,int $flags): array|false {return Runtime::call($flags&STREAM_URL_STAT_LINK?'files.lstat':'files.stat',['path'=>$path]);}
    public function unlink(string $path): bool {return Runtime::call('files.unlink',['path'=>$path]);}
    public function rename(string $from,string $to): bool {return Runtime::call('files.rename',['path'=>$from,'to'=>$to]);}
    public function mkdir(string $path,int $mode,int $options): bool {return Runtime::call('files.mkdir',['path'=>$path,'recursive'=>(bool)($options&STREAM_MKDIR_RECURSIVE)]);}
    public function rmdir(string $path,int $options): bool {return Runtime::call('files.rmdir',['path'=>$path]);}
    public function dir_opendir(string $path,int $options): bool {$this->entries=Runtime::call('files.list',['path'=>$path]);$this->entry=0;return true;}
    public function dir_readdir(): string|false {return $this->entries[$this->entry++]??false;}
    public function dir_rewinddir(): bool {$this->entry=0;return true;}
    public function dir_closedir(): bool {$this->entries=[];return true;}
}
