<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

final class SourceArchive {
    public const MAX_UPLOAD=2147483648;
    public const MAX_EXPANDED=8589934592;
    private static function copy($in,string $target,int $limit,?string $crc=null): void {
        if(file_exists($target)||is_link($target))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');$out=fopen($target,'x');if(!$out)throw new \RuntimeException('MIGRATION_WRITE');chmod($target,0600);$count=0;$hash=hash_init('crc32b');
        try{while(!feof($in)){$bytes=fread($in,1048576);if($bytes===false||$bytes===''&&!feof($in))throw new \RuntimeException('MIGRATION_READ');$count+=strlen($bytes);if($count>$limit)throw new \RuntimeException('MIGRATION_EXPANDED_LIMIT');if(disk_free_space(dirname($target))<1073741824+strlen($bytes))throw new \RuntimeException('MIGRATION_DISK_SPACE');hash_update($hash,$bytes);if(fwrite($out,$bytes)!==strlen($bytes))throw new \RuntimeException('MIGRATION_WRITE');}fflush($out);fsync($out);if($crc!==null&&!hash_equals(strtolower($crc),hash_final($hash)))throw new \RuntimeException('MIGRATION_ARCHIVE_CRC');}
        catch(\Throwable $e){fclose($out);$out=null;unlink($target);throw $e;}finally{if(is_resource($out))fclose($out);}
    }
    public static function prepare(string $source,string $target,string $passphrase=''): array {
        if(!is_file($source)||is_link($source)||!is_dir(dirname($target))||is_link(dirname($target))||file_exists($target)||is_link($target)||filesize($source)>self::MAX_UPLOAD)throw new \RuntimeException('MIGRATION_PRIVATE_PATH');
        $size=filesize($source);$magic=file_get_contents($source,false,null,0,16);$limit=min(self::MAX_EXPANDED,max(1048576,$size*500),(int)((disk_free_space(dirname($target))-1073741824)/3));if($limit<1)throw new \RuntimeException('MIGRATION_DISK_SPACE');
        if(str_starts_with($magic,"HORUSBKP1\n")){
            if($passphrase==='')throw new \RuntimeException('MIGRATION_PASSPHRASE_REQUIRED');
            try{\XcVm\Domain\Backup\BackupArchive::decrypt($source,$target,$passphrase,$limit);}catch(\Throwable $e){throw new \RuntimeException($e->getMessage()==='BACKUP_LIMIT_EXCEEDED'?'MIGRATION_EXPANDED_LIMIT':'MIGRATION_DECRYPT_FAILED');}
            if(filesize($target)>self::MAX_EXPANDED){unlink($target);throw new \RuntimeException('MIGRATION_EXPANDED_LIMIT');}return ['format'=>'horus-encrypted','bytes'=>filesize($target)];
        }
        if(substr($magic,0,2)==="\x1f\x8b"){
            $in=gzopen($source,'rb');if(!$in)throw new \RuntimeException('MIGRATION_ARCHIVE_FORMAT');$out=fopen($target,'x');if(!$out){gzclose($in);throw new \RuntimeException('MIGRATION_WRITE');}chmod($target,0600);$count=0;
            set_error_handler(static function(){throw new \RuntimeException('MIGRATION_ARCHIVE_CRC');});
            try{while(!gzeof($in)){$bytes=gzread($in,1048576);if($bytes===false||$bytes===''&&!gzeof($in))throw new \RuntimeException('MIGRATION_READ');$count+=strlen($bytes);if($count>$limit)throw new \RuntimeException('MIGRATION_EXPANDED_LIMIT');if(disk_free_space(dirname($target))<1073741824+strlen($bytes))throw new \RuntimeException('MIGRATION_DISK_SPACE');if(fwrite($out,$bytes)!==strlen($bytes))throw new \RuntimeException('MIGRATION_WRITE');}fflush($out);fsync($out);}
            catch(\Throwable $e){fclose($out);$out=null;unlink($target);throw $e;}finally{restore_error_handler();gzclose($in);if(is_resource($out))fclose($out);}return ['format'=>'sql.gz','bytes'=>$count];
        }
        if(substr($magic,0,2)==='PK'){
            if(!class_exists(\ZipArchive::class))throw new \RuntimeException('MIGRATION_ZIP_UNAVAILABLE');$zip=new \ZipArchive();if($zip->open($source)!==true)throw new \RuntimeException('MIGRATION_ARCHIVE_FORMAT');
            try{$sql=[];if($zip->numFiles>128)throw new \RuntimeException('MIGRATION_ARCHIVE_LIMIT');
                for($i=0;$i<$zip->numFiles;$i++){$stat=$zip->statIndex($i);$name=$stat['name']??'';if(str_contains($name,'\\')||str_starts_with($name,'/')||preg_match('~^[A-Za-z]:~',$name)||in_array('..',explode('/',$name),true)||str_contains($name,"\0"))throw new \RuntimeException('MIGRATION_ARCHIVE_PATH');$opsys=$attr=0;$zip->getExternalAttributesIndex($i,$opsys,$attr);if((($attr>>16)&0170000)===0120000)throw new \RuntimeException('MIGRATION_ARCHIVE_PATH');
                    if(str_ends_with(strtolower($name),'.sql'))$sql[]=$stat;
                    elseif(!str_ends_with($name,'/')&&!preg_match('/\.(?:txt|md|json)$/i',$name))throw new \RuntimeException('MIGRATION_ARCHIVE_FORMAT');
                }
                if(count($sql)!==1)throw new \RuntimeException('MIGRATION_ARCHIVE_ONE_SQL');$file=$sql[0];if($file['size']>$limit||$file['size']>max(1048576,500*$file['comp_size']))throw new \RuntimeException('MIGRATION_EXPANDED_LIMIT');$in=$zip->getStream($file['name']);if(!$in)throw new \RuntimeException('MIGRATION_READ');try{self::copy($in,$target,$limit,sprintf('%08x',$file['crc']));}finally{fclose($in);}
                return ['format'=>'zip-sql','bytes'=>$file['size']];
            }finally{$zip->close();}
        }
        $in=fopen($source,'rb');if(!$in)throw new \RuntimeException('MIGRATION_READ');try{self::copy($in,$target,$limit);}finally{fclose($in);}return ['format'=>'sql','bytes'=>filesize($target)];
    }
}
