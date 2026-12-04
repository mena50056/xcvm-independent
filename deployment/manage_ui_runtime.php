<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/runtime/ConnectProtocol.php';
$a=getopt('',['state:','command:','origin:','peer:','ui-root:','base-path:','main-code-id:','out:','key-id:']);
try{
    $state=rtrim((string)($a['state']??getenv('XCVM_LAB_STATE')),'/');$real=realpath($state);
    if(!$real||!is_dir($real)||is_link($state)||!is_file($real.'/master.key'))throw new RuntimeException('EXISTING_MAIN_STATE_REQUIRED');
    $owner=stat($real);if(posix_geteuid()!==0&&posix_geteuid()!==$owner['uid'])throw new RuntimeException('MAIN_OWNER_REQUIRED');
    $directory=$real.'/ui-runtime';if(!is_dir($directory))mkdir($directory,0700);if(is_link($directory))throw new RuntimeException('PRIVATE_RUNTIME_DIRECTORY');
    chmod($directory,0700);if(posix_geteuid()===0){chown($directory,$owner['uid']);chgrp($directory,$owner['gid']);}
    $file=$directory.'/grants.json';$lock=fopen($directory.'/.lock','c');chmod($directory.'/.lock',0600);if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('GRANT_LOCK');
    if(posix_geteuid()===0){chown($directory.'/.lock',$owner['uid']);chgrp($directory.'/.lock',$owner['gid']);}
    try{
        $grants=is_file($file)?HorusConnectProtocol::load($file):[];$command=$a['command']??'list';
        if($command==='list'){
            $rows=[];foreach($grants as $id=>$grant)$rows[]=['key_id'=>$id,'enabled'=>(bool)($grant['enabled']??false),'origin'=>$grant['origin']??'','peers'=>$grant['peers']??[],'main_code_id'=>$grant['main_code_id']??null];echo json_encode($rows,JSON_THROW_ON_ERROR).PHP_EOL;exit;
        }
        if($command==='relocate'){
            if(posix_geteuid()!==0)throw new RuntimeException('ROOT_RELOCATION_REQUIRED');
            $id=$a['key-id']??'';$base=(string)($a['base-path']??'');$target=(string)($a['ui-root']??'');
            if(!isset($grants[$id])||!preg_match('~^/([A-Z][A-Z0-9_]{0,23})$~D',$base,$m)||$target!=='/opt/horus-ui/tenants/'.$m[1].'/app'||($grants[$id]['origin']??null)!==($a['origin']??null)||!in_array($a['peer']??null,$grants[$id]['peers']??[],true))throw new RuntimeException('INVALID_RUNTIME_RELOCATION');
            // Operator enrollment changes only the source-path translation. The
            // existing secret, access code, identity and client data remain intact.
            $grants[$id]['ui_root']=$target;
        }elseif($command==='revoke'){
            $id=$a['key-id']??'';if(!isset($grants[$id]))throw new RuntimeException('GRANT_NOT_FOUND');$grants[$id]['enabled']=false;
        }elseif($command==='grant'){
            $origin=(string)($a['origin']??'');$url=parse_url($origin);$peer=(string)($a['peer']??'');$uiRoot=(string)($a['ui-root']??'');$base=(string)($a['base-path']??'');$code=filter_var($a['main-code-id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!preg_match('~^/[A-Z][A-Z0-9_]{0,23}$~D',$base))throw new RuntimeException('INVALID_PANEL_PATH');
            if(($url['scheme']??'')!=='https'||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['path'])||isset($url['query'])||isset($url['fragment'])||preg_match('/[\x00-\x20]/',$origin)||!filter_var($peer,FILTER_VALIDATE_IP)||!preg_match('~^/[A-Za-z0-9_./-]+$~D',$uiRoot)||in_array('..',explode('/',$uiRoot),true)||!$code)throw new RuntimeException('INVALID_RUNTIME_BINDING');
            $out=(string)($a['out']??'');if(!str_starts_with($out,'/')||file_exists($out)||is_link($out)||!is_dir(dirname($out))||(fileperms(dirname($out))&0077)!==0)throw new RuntimeException('NEW_PRIVATE_EXPORT_REQUIRED');
            putenv('XCVM_LAB_STATE='.$real);require dirname(__DIR__).'/runtime/bootstrap.php';require dirname(__DIR__).'/panel/src/bootstrap.php';XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
            $GLOBALS['db']->query('SELECT id FROM access_codes WHERE id=? AND enabled=1 AND type=?',$code,0);if(!$GLOBALS['db']->num_rows())throw new RuntimeException('ENABLED_MAIN_ADMIN_CODE_REQUIRED');
            $id=bin2hex(random_bytes(12));$secret=bin2hex(random_bytes(32));$grants[$id]=['enabled'=>true,'secret'=>$secret,'origin'=>$origin,'peers'=>[$peer],'capabilities'=>['ui.application'],'main_code_id'=>$code,'ui_root'=>rtrim($uiRoot,'/')];
            // Only this peer export is written. No MySQL/Redis or MAIN master keys.
            HorusConnectProtocol::write($out,['protocol'=>'horus-ui-core-v1','key_id'=>$id,'secret'=>$secret,'origin'=>$origin,'base_path'=>$base,'main_code_id'=>$code]);
        }else throw new RuntimeException('UNKNOWN_RUNTIME_COMMAND');
        HorusConnectProtocol::write($file,$grants);if(posix_geteuid()===0){chown($file,$owner['uid']);chgrp($file,$owner['gid']);}
        echo "Private MAIN runtime grant updated. IPTV services were not restarted.\n";
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
