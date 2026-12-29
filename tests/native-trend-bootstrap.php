<?php
declare(strict_types=1);
/** Real native bootstrap, accepted only against a newly created local Unix-socket fixture. */
$nativeWork=(string)getenv('HORUS_NATIVE_TREND_WORK');$nativeApp=(string)getenv('HORUS_NATIVE_TREND_APP');$nativeSocket=(string)getenv('HORUS_NATIVE_TREND_SOCKET');
if(!preg_match('~^/tmp/horus-native-trend-[a-f0-9]{12}$~D',$nativeWork)||realpath($nativeWork)!==$nativeWork||$nativeApp!==$nativeWork.'/xcvm-independent-lab'||$nativeSocket!==$nativeWork.'/mysql.sock'||getenv('HORUS_NATIVE_TREND_DATABASE')!=='native_trend_qa'||!is_file($nativeWork.'/runtime.private.json')||is_link($nativeWork.'/runtime.private.json'))throw new RuntimeException('DISPOSABLE_NATIVE_RUNTIME_REQUIRED');
putenv('XCVM_LAB_STATE='.$nativeApp.'/state');$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']='Native-Trend-QA';
require_once $nativeApp.'/panel/src/bootstrap.php';XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
$nativePdo=XC_VM::db_connect();if((int)$nativePdo->query('SELECT @@skip_networking')->fetchColumn()!==1||$nativePdo->query('SELECT @@socket')->fetchColumn()!==$nativeSocket||$nativePdo->query('SELECT DATABASE()')->fetchColumn()!=='native_trend_qa')throw new RuntimeException('PRIVATE_NATIVE_DATABASE_REQUIRED');
if((int)$nativePdo->query("SELECT COUNT(*) FROM servers WHERE server_ip NOT IN ('127.0.0.1','::1')")->fetchColumn()!==0)throw new RuntimeException('NON_LOOPBACK_SERVER_REFUSED');
$nativeFixture=json_decode(file_get_contents($nativeWork.'/fixture.private.json'),true,64,JSON_THROW_ON_ERROR);
