<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI_NATIVE_FIXTURE_REQUIRED');
umask(0077);$work=(string)getenv('HORUS_NATIVE_TREND_WORK');$app=(string)getenv('HORUS_NATIVE_TREND_APP');$socket=(string)getenv('HORUS_NATIVE_TREND_SOCKET');
if(!preg_match('~^/tmp/horus-native-trend-[a-f0-9]{12}$~D',$work)||$app!==$work.'/xcvm-independent-lab'||$socket!==$work.'/mysql.sock'||getenv('HORUS_NATIVE_TREND_DATABASE')!=='native_trend_qa')throw new RuntimeException('PRIVATE_NATIVE_RUNTIME_REQUIRED');
require $app.'/runtime/bootstrap.php';XC_VM::config_init(['db'=>['dsn'=>'mysql:unix_socket='.$socket.';dbname=native_trend_qa;charset=utf8mb4','user'=>'root','pass'=>''],'server'=>['server_id'=>1,'is_lb'=>false],'redis'=>['host'=>$work.'/redis.sock','port'=>0,'auth'=>'']]);
$pdo=XC_VM::db_connect();if((int)$pdo->query('SELECT @@skip_networking')->fetchColumn()!==1||$pdo->query('SELECT @@socket')->fetchColumn()!==$socket)throw new RuntimeException('PRIVATE_DATABASE_REQUIRED');
$pdo->exec("DELETE FROM users;DELETE FROM users_groups;DELETE FROM servers;DELETE FROM access_codes");
$pdo->exec("INSERT INTO users_groups(group_id,group_name,is_admin,is_reseller,allowed_pages,allow_change_bouquets,allow_change_username,allow_change_password,total_allowed_gen_trials,total_allowed_gen_in) VALUES(1,'Native QA Admin',1,0,'[]',1,1,1,20,'days'),(2,'Native QA Reseller',0,1,'[]',1,1,1,20,'days')");
$actors=[];$q=$pdo->prepare('INSERT INTO users(id,username,password,member_group_id,credits,status,owner_id,lang) VALUES(?,?,?,?,100,1,?,?)');
foreach([[1,'native_qa_admin',1,0],[2,'native_qa_reseller',2,0],[3,'native_qa_other',2,0],[4,'native_qa_child',2,2]] as [$id,$username,$group,$owner]){$password=bin2hex(random_bytes(16));$q->execute([$id,$username,password_hash($password,PASSWORD_BCRYPT),$group,$owner,'en']);$actors[$id]=['id'=>$id,'username'=>$username,'password'=>$password];}
$port=(int)getenv('HORUS_NATIVE_TREND_HTTP_PORT');$q=$pdo->prepare("INSERT INTO servers(id,server_name,server_ip,private_ip,domain_name,is_main,enabled,status,http_broadcast_port,https_broadcast_port) VALUES(1,'LOCAL NATIVE QA ONLY','127.0.0.1','127.0.0.1','127.0.0.1',1,1,1,?,?)");$q->execute([$port,$port]);
$pdo->exec("INSERT INTO access_codes(code,type,enabled,`groups`) VALUES('horus_xc',0,1,'[1]'),('reseller_qa',1,1,'[2]')");
$pdo->exec("UPDATE settings SET enable_cache=0,redis_handler=0,default_timezone='UTC'");
$q=$pdo->prepare('INSERT INTO bouquets(bouquet_name,bouquet_channels,bouquet_movies,bouquet_series) VALUES(?,?,?,?)');$q->execute(['Native QA Bouquet','[]','[]','[]']);$bouquet=(int)$pdo->lastInsertId();
$q=$pdo->prepare('INSERT INTO users_packages(package_name,`groups`,bouquets,output_formats,is_line,is_official,is_trial,official_credits,trial_credits,official_duration,official_duration_in,trial_duration,trial_duration_in,max_connections) VALUES(?,?,?,?,1,1,1,1.2500,0.2500,2,?,1,?,2)');$q->execute(['Native QA Package','[2]','['.$bouquet.']','[1,2,3]','days','hours']);$package=(int)$pdo->lastInsertId();
$fixture=['actors'=>$actors,'bouquet_id'=>$bouquet,'package_id'=>$package,'wire_key'=>'synthetic-native-trend-key-only','base'=>'http://127.0.0.1:'.$port];file_put_contents($work.'/fixture.private.json',json_encode($fixture,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));chmod($work.'/fixture.private.json',0600);
echo json_encode(['seeded'=>true,'actors'=>count($actors),'server_loopback_only'=>true,'credentials_printed'=>false])."\n";
