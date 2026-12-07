<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Domain/External/CatalogMirrorPolicy.php';
use XcVm\Domain\External\CatalogMirrorPolicy;
function policyCheck(bool $value,string $message): void {if(!$value)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$proxy=[['server_type'=>0,'enabled'=>1,'enable_proxy'=>1]];
policyCheck(!CatalogMirrorPolicy::blocks([],5,$pdo),'Normal redirects perform no mapping query when proxy routing is off');
policyCheck(!CatalogMirrorPolicy::blocks($proxy,5,$pdo),'Older installations retain direct-source behavior without mirror metadata');
$pdo->exec('CREATE TABLE catalog_mirror_items(target_table TEXT,target_id INTEGER,kind TEXT)');
$pdo->exec("INSERT INTO catalog_mirror_items VALUES ('streams',5,'live'),('streams',6,'movie'),('streams',7,'episode')");
foreach([5,6,7] as $id)policyCheck(CatalogMirrorPolicy::blocks($proxy,$id,$pdo),'Enabling forced proxy routing blocks an already imported direct redirect: '.$id);
policyCheck(!CatalogMirrorPolicy::blocks($proxy,8,$pdo),'Unrelated manual sources retain their existing policy');
policyCheck(!CatalogMirrorPolicy::blocks([['server_type'=>1,'enabled'=>1,'enable_proxy'=>1]],5,$pdo),'An edge server alone does not claim backend enforcement');
policyCheck(!CatalogMirrorPolicy::blocks([['server_type'=>0,'enabled'=>0,'enable_proxy'=>1]],5,$pdo),'Disabled backends do not enforce an inactive route');
$pdo->exec('DROP TABLE catalog_mirror_items');$pdo->exec('CREATE TABLE catalog_mirror_items(unexpected TEXT)');
policyCheck(CatalogMirrorPolicy::blocks($proxy,5,$pdo),'Unknown mapping failures cannot bypass an active proxy requirement');
