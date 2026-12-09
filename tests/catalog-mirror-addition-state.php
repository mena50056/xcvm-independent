<?php
declare(strict_types=1);
require dirname(__DIR__) . '/panel/src/vendor/autoload.php';
use XcVm\Domain\External\Mirror\{Store,AdditionStore,Normalizer};
$root=sys_get_temp_dir().'/catalog-addition-state-'.bin2hex(random_bytes(6));mkdir($root,0700);
$checks=0;
function additionStateCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function additionStateReject(callable $run,string $code,string $label):void{try{$run();}catch(Throwable $error){additionStateCheck($error->getMessage()===$code,$label);return;}throw new RuntimeException('Expected '.$label);}
function additionStateSnapshot(Store $store):string{$tables=['addition_drafts','addition_draft_items','addition_sources','addition_source_items','addition_jobs','addition_job_items'];$rows=[];foreach($tables as $table)$rows[$table]=$store->db->query('SELECT * FROM '.$table.' ORDER BY 1,2')->fetchAll(PDO::FETCH_ASSOC);return Store::json($rows);}
try{
 $store=new Store($root.'/state');$addition=new AdditionStore($store);
 $source=$store->save(['name'=>'Addition fixture','url'=>'https://fixture.example','username'=>'FIXTURE_SOURCE_USER','password'=>'FIXTURE_SOURCE_PASSWORD','refresh_minutes'=>0]);$sourceId=$source['id'];
 $preview=$store->queue($sourceId,'preview');$raw=$store->rawJob($preview['id']);
 foreach([['live','99','Source Live'],['movie','99','Source Movie'],['series','55','Source Series']] as [$kind,$id,$name])$store->record($raw['snapshot'],Normalizer::item($kind,[$kind==='series'?'series_id':'stream_id'=>$id,'name'=>$name,'category_id'=>'9'],1));
 $series=$store->recordById($raw['snapshot'],'series','55');$store->record($raw['snapshot'],Normalizer::episode(['id'=>'7','title'=>'Source Episode','episode_num'=>1],$series,1,1));
 $token=$store->planReady($raw,['live'=>1,'movie'=>1,'series'=>1,'episode'=>1,'categories'=>0]);
 $recordsBefore=$store->db->query('SELECT * FROM records ORDER BY kind,external_id')->fetchAll(PDO::FETCH_ASSOC);
 $draft=$addition->draft($sourceId,$preview['id'],$token);$draftId=$draft['draft'];
 additionStateCheck($draft['version']===1&&$draft['state']==='open'&&$draft['applied_job']===null&&$addition->draft($sourceId,$preview['id'],$token)['draft']===$draftId,'Opening the same immutable completed preview reuses its draft without queueing an import');
 additionStateReject(fn()=>$addition->draft($sourceId,$preview['id'],'wrong-token'),'MIRROR_ADDITION_STALE','A forged preview token cannot create an editable draft');
 $defaults=['live'=>['mode'=>'protected','servers'=>[['id'=>1,'parent_id'=>0,'on_demand'=>false]],'user_agent'=>'ADD_PRIVATE_DEFAULT_UA','cookie'=>'ADD_PRIVATE_COOKIE'],'movie'=>[],'series'=>[],'episode'=>[]];
 $saved=$addition->save(['draft'=>$draftId,'version'=>1,'defaults'=>$defaults,'items'=>[['kind'=>'live','id'=>'99','settings'=>['notes'=>'local live','user_agent'=>'ADD_PRIVATE_ITEM_UA']],['kind'=>'movie','id'=>'99','settings'=>['name'=>'فيلم العميل','rating'=>7.25]]],'apply_existing'=>true]);
 additionStateCheck($saved['version']===2&&!str_contains(Store::json($saved),'ADD_PRIVATE_')&&in_array('user_agent',$saved['default_secret_fields']['live'],true),'Draft saves increment the version and expose secret presence without secret values');
 additionStateCheck($addition->published($sourceId)['revision']===0&&(int)$store->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1&&$store->next()===null,'Editing defaults or items cannot publish settings, queue a worker or start the first synchronization');
 $page=$addition->items(['draft'=>$draftId,'kind'=>'all','offset'=>0,'limit'=>50]);
 additionStateCheck(array_column($page['items'],'kind')===['live','movie','series','episode']&&$page['total']===4,'Item pages retain distinct live/movie IDs and original per-kind positions');
 $live=$page['items'][0];$effective=(array)$live['effective'];$origins=(array)$live['origins'];
 additionStateCheck($origins['mode']==='default'&&$origins['user_agent']==='item'&&$effective['notes']==='local live'&&$effective['user_agent']===''&&!str_contains(Store::json($page),'ADD_PRIVATE_'),'Effective item values combine defaults with overrides and redact inherited and item secrets');
 additionStateCheck($addition->items(['draft'=>$draftId,'kind'=>'movie','search'=>'Source Movie','category'=>'9'])['total']===1&&$addition->items(['draft'=>$draftId,'customized'=>true])['total']===2,'Search, category and customized filters remain bounded to the immutable preview');
 $before=additionStateSnapshot($store);
 foreach([
  [fn()=>$addition->save(['draft'=>$draftId,'version'=>1,'defaults'=>[]]),'MIRROR_ADDITION_STALE'],
  [fn()=>$addition->save(['draft'=>$draftId,'version'=>2,'items'=>[['kind'=>'movie','id'=>'999','settings'=>['name'=>'Forged']]]]),'MIRROR_ADDITION_ITEM'],
  [fn()=>$addition->save(['draft'=>$draftId,'version'=>2,'items'=>[['kind'=>'live','id'=>'99','settings'=>[]],['kind'=>'live','id'=>'99','settings'=>[]]]]),'MIRROR_ADDITION_ITEM'],
  [fn()=>$addition->save(['draft'=>$draftId,'version'=>2,'defaults'=>['live'=>['stream_source'=>'https://forged.invalid']]]),'MIRROR_ADDITION_FIELD']
 ] as [$run,$code]){additionStateReject($run,$code,'Stale or forged draft mutations are rejected with '.$code);additionStateCheck(additionStateSnapshot($store)===$before,'Rejected draft changes preserve every encrypted source, draft and frozen job row');}
 $saved=$addition->save(['draft'=>$draftId,'version'=>2,'defaults'=>array_replace($defaults,['live'=>array_replace($defaults['live'],['user_agent'=>'','cookie'=>''])]),'items'=>[['kind'=>'live','id'=>'99','settings'=>['user_agent'=>'','notes'=>'changed']]]]);
 additionStateCheck(in_array('user_agent',$saved['default_secret_fields']['live'],true)&&in_array('cookie',$saved['default_secret_fields']['live'],true),'Blank visible secret controls retain their stored values rather than silently clearing them');
 $saved=$addition->save(['draft'=>$draftId,'version'=>$saved['version'],'defaults'=>json_decode(Store::json($saved['defaults']),true),'clear_default_secrets'=>['live'=>['cookie']],'items'=>[['kind'=>'live','id'=>'99','settings'=>null]]]);
 additionStateCheck(!in_array('cookie',$saved['default_secret_fields']['live'],true)&&in_array('user_agent',$saved['default_secret_fields']['live'],true),'Only an explicit clear action erases a retained default secret');
 $live=$addition->items(['draft'=>$draftId,'kind'=>'live'])['items'][0];
 additionStateCheck((array)$live['settings']===[]&&((array)$live['origins'])['user_agent']==='default'&&$addition->items(['draft'=>$draftId,'customized'=>true])['total']===1,'Removing an item override restores inheritance without erasing another kind with the same source ID');
 additionStateCheck($store->db->query('SELECT * FROM records ORDER BY kind,external_id')->fetchAll(PDO::FETCH_ASSOC)===$recordsBefore,'Draft defaults and item editing never rewrite provider titles, IDs, order or source snapshots');
 additionStateCheck(!str_contains(additionStateSnapshot($store),'ADD_PRIVATE_'),'Private addition tables encrypt sensitive defaults and item settings at rest');

 $context=$addition->prepareApply($draftId,$saved['version']);
 $import=$store->queue($sourceId,'import',$token,['draft'=>$draftId,'version'=>$saved['version']]);$frozen=$store->rawJob($import['id']);
 $options=$addition->options($frozen,'live','99');
 additionStateCheck($options['profile']['user_agent']==='ADD_PRIVATE_DEFAULT_UA'&&$options['profile']['cookie']===''&&$options['apply_existing']===true,'Atomic publish and queue freeze unredacted effective settings and the explicit one-shot apply flag');
 additionStateCheck($addition->published($sourceId)['revision']===1&&$addition->prepareApply($draftId,$saved['version'])['draft']['applied_job']===$import['id'],'Publishing records the import identity on the applied draft');
 $same=$store->queue($sourceId,'import',$token,['draft'=>$draftId,'version'=>$saved['version']]);
 additionStateCheck($same['id']===$import['id']&&(int)$store->db->query('SELECT COUNT(*) FROM jobs WHERE operation="import"')->fetchColumn()===1,'Repeated apply of one draft cannot queue duplicate imports');
 $store->fail($frozen,'MIRROR_TEST_STOP');
 $sync=$store->queue($sourceId,'sync');$automatic=$addition->options($store->rawJob($sync['id']),'live','99');
 additionStateCheck($automatic['profile']['user_agent']==='ADD_PRIVATE_DEFAULT_UA'&&$automatic['apply_existing']===false,'Later normal syncs use published settings and never replay the one-shot overwrite');
 $store->fail($store->rawJob($sync['id']),'MIRROR_TEST_STOP');
 $newPreview=$store->queue($sourceId,'preview');$newRaw=$store->rawJob($newPreview['id']);foreach($recordsBefore as $record)$store->record($newRaw['snapshot'],json_decode($record['data'],true));$newToken=$store->planReady($newRaw,['live'=>1,'movie'=>1,'series'=>1,'episode'=>1,'categories'=>0]);
 $newDraft=$addition->draft($sourceId,$newPreview['id'],$newToken);$secondDefaults=$defaults;$secondDefaults['live']['user_agent']='ADD_PRIVATE_SECOND_UA';$second=$addition->save(['draft'=>$newDraft['draft'],'version'=>1,'defaults'=>$secondDefaults]);
 $background=$store->queue($sourceId,'sync');$backgroundOptions=$addition->options($store->rawJob($background['id']),'live','99');
 additionStateCheck($backgroundOptions['profile']['user_agent']==='ADD_PRIVATE_DEFAULT_UA','A manual or scheduled sync cannot consume unpublished edits in another open draft');$store->fail($store->rawJob($background['id']),'MIRROR_TEST_STOP');
 $secondImport=$store->queue($sourceId,'import',$newToken,['draft'=>$newDraft['draft'],'version'=>$second['version']]);
 additionStateCheck($addition->options($frozen,'live','99')['profile']['user_agent']==='ADD_PRIVATE_DEFAULT_UA'&&$addition->options($store->rawJob($secondImport['id']),'live','99')['profile']['user_agent']==='ADD_PRIVATE_SECOND_UA',
    'Publishing later defaults cannot mutate the encrypted settings already frozen on an earlier import');
 $modeSource=$store->save(['name'=>'Mode inheritance fixture','url'=>'https://fixture.example','username'=>'MODE_FIXTURE','password'=>'FIXTURE','refresh_minutes'=>0]);$modePreview=$store->queue($modeSource['id'],'preview');$modeRaw=$store->rawJob($modePreview['id']);$store->record($modeRaw['snapshot'],Normalizer::item('live',['stream_id'=>'1','name'=>'Mode source','category_id'=>'9'],1));$modeToken=$store->planReady($modeRaw,['live'=>1,'movie'=>0,'series'=>0,'episode'=>0,'categories'=>0]);
 $modeDraft=$addition->draft($modeSource['id'],$modePreview['id'],$modeToken);$addition->save(['draft'=>$modeDraft['draft'],'version'=>1,'defaults'=>['live'=>$defaults['live']],'items'=>[['kind'=>'live','id'=>'1','settings'=>['mode'=>'direct']]]]);$modeItem=$addition->items(['draft'=>$modeDraft['draft'],'kind'=>'live'])['items'][0];
 additionStateCheck((array)$modeItem['effective']===['mode'=>'direct']&&((array)$modeItem['origins'])['mode']==='item','An item can explicitly choose Direct without inheriting incompatible protected servers or stored fetch secrets');
 $modeSaved=$addition->save(['draft'=>$modeDraft['draft'],'version'=>2,'items'=>[['kind'=>'live','id'=>'1','settings'=>['user_agent'=>'']]]]);$modeItem=$addition->items(['draft'=>$modeDraft['draft'],'kind'=>'live'])['items'][0];
 additionStateCheck(!array_key_exists('user_agent',(array)$modeItem['settings'])&&((array)$modeItem['origins'])['user_agent']==='default'&&in_array('user_agent',$modeItem['effective_secret_fields'],true),'A new blank secret with no saved item value inherits a configured default instead of silently clearing it');
 $addition->save(['draft'=>$modeDraft['draft'],'version'=>$modeSaved['version'],'items'=>[['kind'=>'live','id'=>'1','settings'=>['user_agent'=>''],'clear_secrets'=>['user_agent']]]]);$modeItem=$addition->items(['draft'=>$modeDraft['draft'],'kind'=>'live'])['items'][0];
 additionStateCheck(array_key_exists('user_agent',(array)$modeItem['settings'])&&((array)$modeItem['origins'])['user_agent']==='item'&&!in_array('user_agent',$modeItem['effective_secret_fields'],true),'Explicit item secret clearing overrides an inherited configured default only when requested');
 $recovery=$store->exportRecovery();$export=json_decode($recovery,true);
 additionStateCheck($export['schema']===3&&!str_contains($recovery,'ADD_PRIVATE_')&&!str_contains($recovery,$draftId)&&!str_contains($recovery,$import['id']),'Source-only recovery encrypts published addition settings and excludes drafts and worker jobs');
 mkdir($root.'/restored',0700);copy($root.'/state/source.key',$root.'/restored/source.key');file_put_contents($root.'/restored/sources.recovery.json',$recovery);
 $restored=new Store($root.'/restored');$restoredAddition=new AdditionStore($restored);
 additionStateCheck($restored->next()===null&&(int)$restored->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0&&$restoredAddition->published($sourceId)['revision']===2,'Restoring published defaults does not replay imports or restore temporary drafts');
 $newJob=$restored->queue($sourceId,'sync');$restoredOptions=$restoredAddition->options($restored->rawJob($newJob['id']),'live','99');
 additionStateCheck($restoredOptions['profile']['user_agent']==='ADD_PRIVATE_SECOND_UA'&&$restoredOptions['apply_existing']===false,'Recovered source identities decrypt their published addition secrets and freeze safe new jobs');
 echo json_encode(['accepted'=>true,'addition_state_checks'=>$checks,'mysql_used'=>false,'network_used'=>false,'production_touched'=>false]).PHP_EOL;
}finally{unset($store,$addition,$restored,$restoredAddition);$iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($iterator as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($root);}
