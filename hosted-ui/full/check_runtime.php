<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$required=['curl','mbstring','pdo','pdo_mysql','pdo_sqlite','openssl','sodium','session','ctype','dom','xml','SimpleXML','fileinfo','gd','zip','igbinary','posix'];$missing=[];
foreach($required as $extension)if(!extension_loaded($extension))$missing[]=$extension;
if(extension_loaded('redis'))$missing[]='disable native redis on the UI profile (MAIN owns Redis)';
if(!defined('PDO::MYSQL_ATTR_INIT_COMMAND'))$missing[]='PDO MySQL constants';
echo json_encode(['role'=>'gui-php','ready'=>$missing===[],'missing'=>$missing,'native_main_credentials_required'=>false],JSON_THROW_ON_ERROR).PHP_EOL;exit($missing===[]?0:1);
