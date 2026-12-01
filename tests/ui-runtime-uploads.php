<?php
declare(strict_types=1);
require __DIR__.'/../runtime/ui-main/Files.php';
use Horus\Ui\Main\Files;
$root=sys_get_temp_dir().'/horus-upload-'.bin2hex(random_bytes(6));mkdir($root,0700);$files=new Files(['tmp'=>$root]);
try {
    $bytes="\x00\xff#EXTM3U\n".str_repeat('channel',50000);
    $stage=$files->run('files.upload.begin',['size'=>strlen($bytes)]);
    $files->run('files.write',['id'=>$stage['id'],'data'=>$bytes]);$files->run('files.close',['id'=>$stage['id']]);
    try{$files->run('files.upload.finish',['path'=>$stage['path'],'sha256'=>str_repeat('0',64)]);throw new RuntimeException('Invalid checksum accepted');}catch(RuntimeException $e){if($e->getMessage()!=='UPLOAD_INTEGRITY')throw $e;}
    $files->run('files.upload.finish',['path'=>$stage['path'],'sha256'=>hash('sha256',$bytes)]);
    $context=$files->uploadedContext(['m3u_file'=>['tmp_name'=>$stage['path'],'name'=>'channels.m3u','type'=>'text/plain','size'=>strlen($bytes),'error'=>UPLOAD_ERR_OK]]);
    $path=$context['m3u_file']['tmp_name'];if(!str_starts_with($path,$root.'/ui-uploads/')||file_get_contents($path)!==$bytes)throw new RuntimeException('Upload not read on MAIN');
    try{$files->uploadedContext(['m3u_file'=>['tmp_name'=>'horus-main://tmp/arbitrary','error'=>UPLOAD_ERR_OK,'size'=>1]]);throw new RuntimeException('Forged upload accepted');}catch(InvalidArgumentException){}
    try{$files->run('files.upload.begin',['size'=>134217729]);throw new RuntimeException('Oversize upload accepted');}catch(InvalidArgumentException){}
    $empty=$files->uploadedContext(['file'=>['tmp_name'=>'/etc/passwd','error'=>UPLOAD_ERR_NO_FILE]]);if($empty['file']['tmp_name']!=='')throw new RuntimeException('Failed upload retained a path');
    $files->closeAll();if(file_exists($path))throw new RuntimeException('Upload leaked after request');
} finally {$files->closeAll();foreach(glob($root.'/ui-uploads/*')?:[] as $path)unlink($path);if(is_dir($root.'/ui-uploads'))rmdir($root.'/ui-uploads');rmdir($root);}
echo "PASS Verified bounded MAIN upload stages, forged references refused, cleanup on request end\n";
