<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/runtime/ManagementMode.php';
require dirname(__DIR__).'/runtime/ConnectProtocol.php';
$a=getopt('',['state:','mode:','ui-origin:']);
try {
    $state=rtrim((string)($a['state']??getenv('XCVM_LAB_STATE')),'/');$mode=$a['mode']??'';
    if(!$state||!is_dir($state)||!in_array($mode,['local','hosted'],true))throw new RuntimeException('Use --state /private/main-state --mode hosted --ui-origin https://panel.example (or --mode local to restore local UI)');
    $config=['mode'=>$mode];
    if($mode==='hosted'){
        $config['ui_origin']=HorusManagementMode::origin($a['ui-origin']??'');
        $grants=is_file($state.'/connect/grants.json')?HorusConnectProtocol::load($state.'/connect/grants.json'):[];$ready=false;
        foreach($grants as $grant)if(!empty($grant['enabled'])&&(!isset($grant['expires'])||$grant['expires']>time())&&in_array('session.status',$grant['operations']??[],true)&&in_array('streams.list',$grant['operations']??[],true))$ready=true;
        $runtimeGrants=is_file($state.'/ui-runtime/grants.json')?HorusConnectProtocol::load($state.'/ui-runtime/grants.json'):[];
        foreach($runtimeGrants as $grant)if(!empty($grant['enabled'])&&(!isset($grant['expires'])||!$grant['expires']||$grant['expires']>time())&&($grant['origin']??'')===$config['ui_origin']&&in_array('ui.application',$grant['capabilities']??[],true))$ready=true;
        if(!$ready)throw new RuntimeException('Pair and verify the independent UI before disabling local management');
    }
    HorusConnectProtocol::write($state.'/management.json',$config);
    echo $mode==='hosted'?"Hosted management enabled. MAIN playback, subscriber auth and cluster routes stay local and independent.\n":"Local management routing restored.\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}
