<?php
declare(strict_types=1);
require dirname(__DIR__).'/runtime/ConnectProtocol.php';
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
function rejects(int $status,callable $fn,string $message): void {try{$fn();}catch(HorusConnectError $e){check($e->status===$status,$message);return;}throw new RuntimeException('Expected rejection: '.$message);}
$state=sys_get_temp_dir().'/horus-connect-'.bin2hex(random_bytes(6));HorusConnectProtocol::directory($state);
try {
    $id=str_repeat('a',24);$secret=bin2hex(random_bytes(32));$grant=['secret'=>$secret,'actor_id'=>1,'enabled'=>true,'operations'=>['streams.list','streams.save']];
    $request=['operation'=>'streams.list','params'=>[],'request_id'=>'12345678-1234-1234-1234-123456789abc'];$body=HorusConnectProtocol::json($request);$time=(string)time();$nonce=bin2hex(random_bytes(16));$ip='192.0.2.10';
    $headers=['HTTP_X_HORUS_KEY'=>$id,'HTTP_X_HORUS_TIME'=>$time,'HTTP_X_HORUS_NONCE'=>$nonce,'HTTP_X_HORUS_CLIENT'=>$ip,'HTTP_X_HORUS_SIGNATURE'=>HorusConnectProtocol::signature($secret,$id,$time,$nonce,$ip,$body)];
    $ok=HorusConnectProtocol::authenticate($headers,$body,[$id=>$grant],$state);check($ok['client_ip']===$ip,'Signed viewer IP reaches the MAIN without trusting browser headers');
    rejects(409,fn()=>HorusConnectProtocol::authenticate($headers,$body,[$id=>$grant],$state),'Replaying a signed request is rejected');
    rejects(401,fn()=>HorusConnectProtocol::authenticate(array_replace($headers,['HTTP_X_HORUS_CLIENT'=>'192.0.2.11']),$body,[$id=>$grant],$state),'Changing the viewer IP invalidates the signature');
    rejects(401,fn()=>HorusConnectProtocol::authenticate($headers,$body.' ',[$id=>$grant],$state),'Changing the request body invalidates the signature');
    rejects(401,fn()=>HorusConnectProtocol::authenticate($headers,$body,[$id=>$grant],$state,time()+301),'Stale requests are rejected');
    rejects(401,fn()=>HorusConnectProtocol::authenticate($headers,$body,[$id=>array_replace($grant,['enabled'=>false])],$state),'Revoked grants cannot authenticate');
    rejects(403,fn()=>HorusConnectProtocol::authorize($grant,'streams.delete'),'Operations are limited per integration');
    rejects(400,fn()=>HorusConnectProtocol::request('{"operation":"shell","params":[],"request_id":"12345678-1234-1234-1234-123456789abc"}'),'Arbitrary operations are unavailable');
    rejects(413,fn()=>HorusConnectProtocol::request(str_repeat('a',HorusConnectProtocol::MAX_BODY+1)),'Oversized requests are rejected');
    $request['operation']='streams.save';$calls=0;$handler=function()use(&$calls){++$calls;return ['id'=>19];};
    check(HorusConnectProtocol::execute($state,$id,$request,$handler)===['id'=>19],'Mutations return their domain result');
    check(HorusConnectProtocol::execute($state,$id,$request,$handler)===['id'=>19]&&$calls===1,'Retrying the same mutation does not execute it again');
    $different=$request;$different['params']=['id'=>7];rejects(409,fn()=>HorusConnectProtocol::execute($state,$id,$different,$handler),'Reusing an ID for different data is rejected');
    $request['request_id']='aaaaaaaa-1234-1234-1234-123456789abc';
    try{HorusConnectProtocol::execute($state,$id,$request,fn()=>throw new RuntimeException('interrupted'));}catch(RuntimeException){}
    rejects(409,fn()=>HorusConnectProtocol::execute($state,$id,$request,$handler),'An interrupted mutation cannot be silently executed again');
    $file=$state.'/private.json';HorusConnectProtocol::write($file,['secret'=>$secret]);check((fileperms($file)&0777)===0600,'Private config files are mode 0600');
    chmod($file,0644);clearstatcache(true,$file);rejects(503,fn()=>HorusConnectProtocol::load($file),'Publicly readable credentials fail closed');
} finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($state,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $path){$path->isDir()?rmdir($path->getPathname()):unlink($path->getPathname());}rmdir($state);
}
