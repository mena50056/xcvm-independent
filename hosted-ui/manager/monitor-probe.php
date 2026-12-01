<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/Configuration.php';require __DIR__.'/MonitorProbe.php';require __DIR__.'/MonitorStore.php';require dirname(__DIR__).'/server/RegistryStore.php';
$args=getopt('',['config:','panel:','peer:']);$ca=null;
try{
    $config=\Horus\Manager\Configuration::load((string)($args['config']??''));$id=(string)($args['panel']??'');if(!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$id)||!filter_var($args['peer']??'',FILTER_VALIDATE_IP))throw new RuntimeException('INVALID_MONITOR_TARGET');
    $registry=new HorusUiRegistry($config['registry']);$panel=null;foreach($registry->monitorListing() as $candidate)if($candidate['id']===$id)$panel=$candidate;if(!$panel)throw new RuntimeException('PANEL_NOT_FOUND');
    $gui=\Horus\Manager\MonitorProbe::gui($panel,$config);echo json_encode(['gui'=>$gui])."\n";flush();
    if(!$panel['main_url'])$out=['main'=>['status'=>'not_paired']];
    elseif($panel['runtime_kind']!=='full')$out=['main'=>['status'=>'unsupported','reason'=>'unsupported']];
    else{
        $binding=$registry->controlBinding($id);if(!$binding)throw new RuntimeException('INVALID_RUNTIME_BINDING');$policy=(new \Horus\Manager\MonitorStore($config['state']))->policy();
        if(!empty($binding['ca_pem'])){$ca=$config['state'].'/.monitor-ca-'.bin2hex(random_bytes(12));$f=fopen($ca,'x');chmod($ca,0600);fwrite($f,$binding['ca_pem']);fclose($f);}
        $out=\Horus\Manager\MonitorProbe::main($binding,$args['peer'],$ca??'',$policy['timeout_seconds']);
    }
    echo json_encode($out+['gui'=>$gui,'complete'=>true])."\n";flush();
}catch(Throwable $error){error_log('Horus monitor probe: '.get_class($error).' in '.basename($error->getFile()).':'.$error->getLine());echo '{"main":{"status":"error","reason":"configuration"},"complete":true}'."\n";flush();exit(1);}
finally{if($ca&&is_file($ca))unlink($ca);}
