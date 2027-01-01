<?php
declare(strict_types=1);
define('MAIN_HOME',dirname(__DIR__).'/panel/src/');
$language=$argv[1]??'en';$translations=require MAIN_HOME.'Public/Views/shared/activation_servers_i18n.php';$activationText=$translations[$language]??$translations['en'];$activationCsrf=str_repeat('a',64);
$activationData=['nodes'=>[],'options'=>['servers'=>[['id'=>1,'name'=>'Fixture MAIN','ip'=>'8.8.8.8','kind'=>'main'],['id'=>2,'name'=>'Fixture LB','ip'=>'9.9.9.9','kind'=>'node']],'native_groups'=>[['id'=>10,'name'=>'Fixture one'],['id'=>12,'name'=>'Fixture two']],'imported_contexts'=>[['id'=>str_repeat('c',32),'label'=>'Fixture imported']],'imported_pools'=>[['context_id'=>str_repeat('c',32),'id'=>20,'name'=>'Pool 20'],['context_id'=>str_repeat('c',32),'id'=>21,'name'=>'Pool 21']]]];
echo '<!doctype html><html lang="'.htmlspecialchars($language).'" dir="'.($language==='ar'?'rtl':'ltr').'"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body>';
require MAIN_HOME.'Public/Views/admin/activation_servers.php';echo '</body></html>';
