<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Domain/External/Mirror/NameRules.php';
require dirname(__DIR__).'/panel/src/Domain/External/Mirror/Selection.php';
require dirname(__DIR__).'/panel/src/Domain/External/Mirror/Client.php';
require dirname(__DIR__).'/panel/src/Domain/External/Mirror/Normalizer.php';
require dirname(__DIR__).'/panel/src/Domain/External/Mirror/Store.php';
require dirname(__DIR__).'/panel/src/Domain/External/Mirror/Engine.php';
use XcVm\Domain\External\Mirror\{Client,Normalizer,Store,Engine};
function verify(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
function fails(callable $run,string $code): void {try{$run();}catch(Throwable $e){verify($e->getMessage()===$code,'Reject '.$code);return;}throw new RuntimeException('Expected '.$code);}
$root=sys_get_temp_dir().'/catalog-mirror-'.bin2hex(random_bytes(6));mkdir($root,0700);
try{
 foreach(['127.0.0.1','10.1.2.3','192.168.1.1','169.254.169.254','100.64.0.1','198.18.0.1','192.0.2.1','203.0.113.1','224.0.0.1','::1','fd00::1','fe80::1','::ffff:127.0.0.1','2002:7f00::1','2001:db8::1'] as $ip)verify(!Client::publicIp($ip),'Block non-public source '.$ip);
 verify(Client::publicIp('8.8.8.8')&&Client::publicIp('2606:4700:4700::1111'),'Public IPv4/IPv6 sources remain supported');
 fails(static fn()=>Client::url('https://user@source.example'),'MIRROR_SOURCE_URL');fails(static fn()=>Client::url('file:///etc/passwd'),'MIRROR_SOURCE_URL');fails(static fn()=>Client::url('https://source.example?password=secret'),'MIRROR_SOURCE_URL');
 verify(Client::url('HTTPS://source.example:8443/api/')==='https://source.example:8443/api','Normalize a source base without embedded credentials');
 $api=[''=>['user_info'=>['auth'=>1,'status'=>'Active','allowed_output_formats'=>['m3u8'],'max_connections'=>3]],'get_live_categories'=>[['category_id'=>7,'category_name'=>'Second'],['category_id'=>2,'category_name'=>'First']],'get_vod_categories'=>[['category_id'=>8,'category_name'=>'Cinema']],'get_series_categories'=>[['category_id'=>6,'category_name'=>'Shows']],'get_live_streams'=>[['stream_id'=>99,'name'=>'Zulu','category_id'=>7,'stream_icon'=>'https://SOURCE-ART/evil.png'],['stream_id'=>3,'name'=>'Alpha','category_id'=>2,'stream_icon'=>'https://SOURCE-ART/a.png']],'get_vod_streams'=>[['stream_id'=>12,'name'=>'Film','category_id'=>8,'stream_icon'=>'https://SOURCE-ART/movie.png','backdrop_path'=>['https://SOURCE-ART/background']]],'get_series'=>[['series_id'=>55,'name'=>'Show','category_id'=>6,'cover'=>'https://SOURCE-ART/series.png']],'get_series_info'=>['episodes'=>[2=>[['id'=>90,'title'=>'S2E2','episode_num'=>2,'info'=>['movie_image'=>'https://SOURCE-ART/episode.png']],['id'=>80,'title'=>'S2E1','episode_num'=>1]],1=>[['id'=>70,'title'=>'S1E1','episode_num'=>1]]]]];
 $store=new Store($root.'/state');$saved=$store->save(['name'=>'Provider copy','url'=>'https://source.example','username'=>'PRIVATE_USER','password'=>'PRIVATE_PASSWORD']);$id=$saved['id'];
 $raw=$store->source($id);$secret=$store->secret($raw);verify($secret['username']==='PRIVATE_USER'&&$secret['password']==='PRIVATE_PASSWORD','Credentials encrypted and recoverable only in MAIN state');
 verify(!str_contains(json_encode($saved),'PRIVATE_')&&!str_contains($raw['sealed'],'PRIVATE_'),'Public configuration and stored ciphertext exclude source secrets');
 $same=$store->save(['name'=>'Provider copy','url'=>'https://source.example','username'=>'PRIVATE_USER','password'=>'PRIVATE_PASSWORD']);verify($same['id']===$id,'Repeated source creation is idempotent');
 $job=$store->queue($id,'preview');verify($store->queue($id,'preview')['id']===$job['id'],'Double-clicks share one active job');
 $factory=static fn($creds)=>new Client($creds,static fn($action,$extra)=>$api[$action]);$engine=new Engine($store,new PDO('sqlite::memory:'),$factory);$done=$engine->work(5);
 verify($done['state']==='succeeded'&&$done['counts']['live']===2&&$done['counts']['episode']===3,'One automatic discovery collects categories, films, series and every episode');
 $channels=$store->records($job['id'],'live');verify(array_column($channels,'id')===['99','3'],'Live ordering follows source response rather than title or ID');verify(array_column($channels,'extension')===['m3u8','m3u8'],'Live URLs honor the source account allowed output format');
 $episodes=$store->records($job['id'],'episode');verify(array_column($episodes,'id')===['90','80','70']&&array_column($episodes,'season')===[2,2,1],'Episode and season order follows source response without sorting');
 $snapshot=(string)$store->db->query('SELECT group_concat(data) FROM records')->fetchColumn();verify(!str_contains($snapshot,'SOURCE-ART')&&!str_contains($snapshot,'stream_icon')&&!str_contains($snapshot,'backdrop_path'),'Upstream artwork never enters persisted plans');
 $token=$done['plan']['token'];fails(static fn()=>$store->queue($id,'import','wrong'),'MIRROR_PLAN_STALE');$import=$store->queue($id,'import',$token);verify($store->rawJob($import['id'])['snapshot']===$job['id'],'Import references the immutable reviewed snapshot');
 $store->fail($store->rawJob($import['id']),'MIRROR_TARGET_WRITE');$edited=$store->save(['id'=>$id,'name'=>'Renamed','url'=>'https://source.example','username'=>'','password'=>'','refresh_minutes'=>0]);verify($edited['has_password']&&$store->secret($store->source($id))['username']==='PRIVATE_USER','Editing with blank credentials preserves both stored secrets');fails(static fn()=>$store->queue($id,'import',$token),'MIRROR_PLAN_STALE');
 for($i=0;$i<25;$i++){$store->queue($id,'preview');$result=$engine->work(5);verify($result['state']==='succeeded','Repeated discovery '.$i.' remains resumable');}
 verify((int)$store->db->query('SELECT COUNT(DISTINCT job_id) FROM records')->fetchColumn()<=2,'Only two completed catalog snapshots are retained');verify((int)$store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()<=20,'Historical job metadata is bounded');
 verify($result['source_meta']['output_format']==='m3u8'&&$result['source_meta']['max_connections']===3&&!str_contains(json_encode($result['source_meta']),'PRIVATE_'),'Only safe source capabilities survive the job phases');
 $childCode='require '.var_export(dirname(__DIR__).'/panel/src/Domain/External/Mirror/NameRules.php',true).';require '.var_export(dirname(__DIR__).'/panel/src/Domain/External/Mirror/Selection.php',true).';require '.var_export(dirname(__DIR__).'/panel/src/Domain/External/Mirror/Client.php',true).';require '.var_export(dirname(__DIR__).'/panel/src/Domain/External/Mirror/Normalizer.php',true).';require '.var_export(dirname(__DIR__).'/panel/src/Domain/External/Mirror/Store.php',true).';$input=json_decode(stream_get_contents(STDIN),true);$s=new \\XcVm\\Domain\\External\\Mirror\\Store($input["directory"]);echo $s->save($input["source"])["id"];';$children=[];
 for($i=0;$i<2;$i++){$process=proc_open([PHP_BINARY,'-r',$childCode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Concurrent fixture failed');fwrite($pipes[0],json_encode(['directory'=>$root.'/state','source'=>['name'=>'Concurrent','url'=>'https://source.example','username'=>'RACE_USER','password'=>'RACE_PASSWORD']]));fclose($pipes[0]);$children[]=[$process,$pipes];}
 $ids=[];foreach($children as [$process,$pipes]){$ids[]=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);verify(proc_close($process)===0&&$error==='','Concurrent configuration saves succeed');}verify($ids[0]===$ids[1],'Concurrent identical saves cannot create duplicate source configurations');
 $recovery=$store->exportRecovery();verify(!str_contains($recovery,'PRIVATE_PASSWORD')&&!str_contains($recovery,'records')&&!str_contains($recovery,'active_job'),'Recovery snapshot contains encrypted source configuration without jobs or catalog plans');
 $copy=$root.'/restored';mkdir($copy,0700);copy($root.'/state/source.key',$copy.'/source.key');file_put_contents($copy.'/sources.recovery.json',$recovery);$restored=new Store($copy);verify($restored->source($id)['uuid']===$raw['uuid']&&$restored->secret($restored->source($id))['password']==='PRIVATE_PASSWORD','Recovery preserves source ID, UUID and credentials for SQL ownership mappings');verify($restored->source($id)['last_synced']===null&&$restored->next()===null,'Recovery never replays a queued import or starts a first import automatically');
 mkdir($root.'/missing-key',0700);file_put_contents($root.'/missing-key/sources.recovery.json',$recovery);fails(static fn()=>new Store($root.'/missing-key'),'MIRROR_RECOVERY_PAIR');
 $blocked=$store->save(['name'=>'Pending review','url'=>'https://source.example','username'=>'REVIEW_USER','password'=>'REVIEW_PASSWORD','refresh_minutes'=>15]);$held=$store->queue($blocked['id'],'sync');$heldRaw=$store->rawJob($held['id']);$reviewToken=bin2hex(random_bytes(24));
 $store->change($held['id'],['state'=>'awaiting_approval','phase'=>'review_categories']);
 $q=$store->db->prepare('INSERT INTO category_review_jobs(job_id,snapshot,revision,token,resume_phase,resume_cursor,resume_done,resume_total) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$held['id'],$heldRaw['snapshot'],$heldRaw['revision'],$reviewToken,'content','{}',0,1]);
 $q=$store->db->prepare('INSERT INTO category_reviews(job_id,kind,external_id,source_name,name,status,position,source_hash) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$held['id'],'live','0','Uncategorized','Uncategorized','pending',1,str_repeat('a',64)]);
 $q=$store->db->prepare('UPDATE sources SET last_synced=? WHERE id=?');$q->execute([time()-86400,$blocked['id']]);
 verify($store->queue($blocked['id'],'sync')['id']===$held['id'],'Waiting approval is active and repeated sync never bypasses the hold');
 fails(static fn()=>$store->save(['id'=>$blocked['id'],'name'=>'Changed','url'=>'https://source.example']),'MIRROR_JOB_BUSY');
 verify($store->next()===null,'Scheduler skips an overdue source waiting for category approval');
 $reloaded=new Store($root.'/state');$review=$reloaded->categoryReview($held['id']);verify($review['token']===$reviewToken&&$review['pending']===1&&$review['items'][0]['id']==='0','Pending review and immutable token survive worker restarts');
 verify($reloaded->publicJob($reloaded->rawJob($held['id']))['category_review']['pending']===1,'Job status exposes the pending category count to the GUI');
 $privateRecovery=$store->exportRecovery();verify(!str_contains($privateRecovery,$reviewToken)&&!str_contains($privateRecovery,'category_reviews'),'Recovery configuration excludes pending approval tokens and never replays an old review');unset($reloaded);
 $optionsStore=new Store($root.'/options-state');
 $rules=[['find'=>'Provider ','replace'=>'Client ','scope'=>'all']];$types=['live','series'];$filter=['live'=>['7','0'],'movie'=>[],'series'=>null];
 $optionsInput=['name'=>'Options fixture','url'=>'https://source.example','username'=>'OPTIONS_USER','password'=>'OPTIONS_SECRET','refresh_minutes'=>0,'name_rules'=>$rules,'content_types'=>['series','live'],'category_filter'=>$filter];
 $optionsSource=$optionsStore->save($optionsInput);$optionsId=$optionsSource['id'];
 verify($optionsSource['name_rules']===$rules&&$optionsSource['content_types']===$types&&$optionsSource['category_filter']===$filter,'Source rules and both selection levels are normalized without changing their meaning');
 $optionsBefore=$optionsStore->source($optionsId);
 foreach([['name_rules'=>[['find'=>'','replace'=>'X','scope'=>'all']],'error'=>'MIRROR_NAME_RULES'],['content_types'=>[],'error'=>'MIRROR_CONTENT_TYPES'],['category_filter'=>['live'=>['bad']],'error'=>'MIRROR_CATEGORY_FILTER']] as $bad){$code=$bad['error'];unset($bad['error']);fails(static fn()=>$optionsStore->save(array_merge($optionsInput,['id'=>$optionsId],$bad)),$code);verify($optionsStore->source($optionsId)===$optionsBefore,'Rejected source options leave the prior configuration and revision intact');}
 fails(static fn()=>$optionsStore->save(array_merge($optionsInput,['id'=>$optionsId,'content_types'=>['live'],'category_filter'=>['live'=>[],'movie'=>null,'series'=>null]])),'MIRROR_CATEGORY_FILTER');
 verify($optionsStore->source($optionsId)===$optionsBefore,'An empty selected kind cannot be rescued by all-category filters on unselected kinds');
 $optionJob=$optionsStore->queue($optionsId,'preview');$frozenOptions=$optionsStore->rawJob($optionJob['id']);
 foreach(['name_rules'=>$rules,'content_types'=>$types,'category_filter'=>$filter] as $key=>$expected)verify(json_decode($frozenOptions[$key],true)===$expected,'A queued job freezes '.$key.' before discovery');
 fails(static fn()=>$optionsStore->save(array_merge($optionsInput,['id'=>$optionsId,'name_rules'=>[]])),'MIRROR_JOB_BUSY');
 $optionsStore->fail($frozenOptions,'MIRROR_QA_STOPPED');
 $optionsStore->save(array_merge($optionsInput,['id'=>$optionsId,'name_rules'=>[],'content_types'=>['movie'],'category_filter'=>['live'=>[],'movie'=>['8'],'series'=>[]]]));
 foreach(['name_rules','content_types','category_filter'] as $key)verify($optionsStore->rawJob($optionJob['id'])[$key]===$frozenOptions[$key],'Later source edits cannot rewrite the earlier job '.$key);
 $retained=$optionsStore->save(['id'=>$optionsId,'name'=>'Options fixture','url'=>'https://source.example','refresh_minutes'=>0]);
 verify($retained['name_rules']===[]&&$retained['content_types']===['movie']&&$retained['category_filter']['movie']===['8'],'Legacy edit requests preserve omitted source options');
 $optionsRecovery=$optionsStore->exportRecovery();$optionsCopy=$root.'/options-restored';mkdir($optionsCopy,0700);copy($root.'/options-state/source.key',$optionsCopy.'/source.key');file_put_contents($optionsCopy.'/sources.recovery.json',$optionsRecovery);$optionsRestored=new Store($optionsCopy);$restoredOptions=$optionsRestored->overview()[0];
 verify($restoredOptions['name_rules']===[]&&$restoredOptions['content_types']===['movie']&&$restoredOptions['category_filter']['movie']===['8'],'Encrypted source-only recovery preserves replacement rules and category/type selection');
 verify($optionsRestored->next()===null,'Recovered source options do not replay any import');
 $media=new Client($secret);verify($media->media('live','99','m3u8')==='https://source.example/live/PRIVATE_USER/PRIVATE_PASSWORD/99.m3u8','Redirect sources use the authorized account watch URL');
}finally{
 unset($store,$restored,$engine,$optionsStore,$optionsRestored);
 $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($files as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($root);
}
