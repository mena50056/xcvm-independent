'use strict';
window.HorusMaintenance=(()=>{
 let ctx,ready=false,visible=false,binding=null,serial=0,data=null,fetchedAt=0,timer,refreshing=false,submitting=false,pending=null,selection=null,returnFocus=null,messageValue=()=>'';
 const keys=new Map(),$=id=>document.getElementById(id),t=(key,values={})=>ctx.t('maintenance_'+key,{...values,brand:document.body.dataset.panelBrandName||'Panel'});
 const brandedSummary=value=>String(value||'').replace(/\bHorus\b|حورس/giu,()=>document.body.dataset.panelBrandName||'Panel');
 const el=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=String(text);if(cls)n.className=cls;return n;};
 const activeStates=new Set(['queued','running','recovering']);
 const jobBusy=()=>data?.job&&(activeStates.has(data.job.state)||data.job.state==='needs_attention');
 const timestamp=v=>v?ctx.stamp(v,true):t('unknown');
 const version=v=>typeof v==='string'?v:typeof v?.version==='string'?v.version:t('unknown');
 const status=v=>{const known=['ready','online','offline','installed','unknown','active','unavailable'];return known.includes(v)?t('status_'+v):t('status_unknown');};
 const role=v=>v==='main'?'MAIN':['ui','gui'].includes(v)?t('interface'):['node','nodes','lb'].includes(v)?t('loadBalancer'):String(v||'');
 const state=v=>{const known=['queued','running','recovering','succeeded','failed','needs_attention'];return known.includes(v)?t('state_'+v):t('status_unknown');};
 const phase=v=>{const known=['queued','verifying','backing_up','updating_main','updating_nodes','updating_ui','health','rolling_back','restoring','completed'];return known.includes(v)?t('phase_'+v):t('state_running');};
 function message(text,bad=false){messageValue=typeof text==='function'?text:()=>text;const box=$('maintenance-message'),value=messageValue();box.textContent=value||'';box.dataset.error=String(bad);box.hidden=!value;}
 function row(box,label,value){box.append(el('dt',label),el('dd',value));}
 function sameRequest(operation,id){return !!pending&&pending.operation===operation&&pending.target===id;}
 function canMutate(operation,id){return ready&&data?.enabled!==false&&data?.paired!==false&&!data?.error&&fetchedAt>0&&Date.now()-fetchedAt<20000&&!submitting&&!jobBusy()&&(!pending||!pending.id&&sameRequest(operation,id));}
 function isInstalled(){return data?.release?.signed===true&&data.release.installed===true&&!data.error&&!jobBusy()&&fetchedAt>0;}
 function canUpdate(){const r=data?.release;return !!r&&r.signed===true&&r.installed!==true&&r.compatible===true&&typeof r.id==='string'&&canMutate('update',r.id);}
 function canRestore(checkpoint){return checkpoint?.verified===true&&checkpoint.restorable===true&&typeof checkpoint.id==='string'&&canMutate('restore',checkpoint.id);}
 function closeDialog(){const dialog=$('maintenance-confirm');$('maintenance-confirm-form').reset();$('maintenance-confirm-message').hidden=true;selection=null;if(dialog.open){if(typeof dialog.close==='function')dialog.close();else dialog.removeAttribute('open');}if(returnFocus?.isConnected)returnFocus.focus();returnFocus=null;}
 function reset(){serial++;clearTimeout(timer);data=null;fetchedAt=0;refreshing=false;submitting=false;pending=null;keys.clear();closeDialog();for(const node of $('maintenance-confirm-form').querySelectorAll('button,input'))node.disabled=false;message('');render();}
 function component(label,value){const box=el('article',undefined,'maintenance-component');box.append(el('span',label,'maintenance-component-label'),el('strong',version(value),'maintenance-component-version'));box.append(el('small',status(value?.status),'maintenance-component-status'));return box;}
 function renderCurrent(){
  const box=$('maintenance-current');box.replaceChildren();box.setAttribute('aria-busy',String(ready&&!data));
  if(!ready){box.append(el('p',t('unpaired')));return;}
  if(!data){box.append(el('p',t('loading')));return;}
  const current=data.current||{};box.append(component('MAIN',current.main),component(t('interface'),current.ui));
  const nodes=Array.isArray(current.nodes)?current.nodes:[],group=el('div',undefined,'maintenance-component maintenance-nodes');group.append(el('span',t('loadBalancers'),'maintenance-component-label'));
  if(!nodes.length)group.append(el('strong',t(data.error||!current.main||!Array.isArray(current.nodes)?'unknown':'noNodes'),'maintenance-no-nodes'));
  else {const list=el('ul');for(const node of nodes.slice(0,100)){const item=el('li'),name=el('span',node.name||t('nodeName',{id:node.id}));item.append(name,el('b',version(node),'maintenance-node-version'),el('small',status(node.status)));list.append(item);}group.append(list);}
  box.append(group);$('maintenance-observed').textContent=fetchedAt?t('checkedAt',{date:timestamp(Math.floor(fetchedAt/1000))}):'';
 }
 function renderRelease(){
  const release=data?.release,show=!!release,installed=isInstalled();$('maintenance-release-title').textContent=t(installed?'currentRelease':'available');$('maintenance-release-empty').hidden=show;$('maintenance-release-details').hidden=!show;$('maintenance-signature').hidden=!show;
  if(show){const verified=release.signed===true;$('maintenance-signature').textContent=t(verified?'signatureVerified':'signatureUnverified');$('maintenance-signature').dataset.state=verified?'verified':'unverified';$('maintenance-release-version').textContent=release.version||t('unknown');$('maintenance-release-summary').textContent=brandedSummary(release.summary);
   const details=$('maintenance-release-meta');details.replaceChildren();row(details,t('releaseId'),release.id||t('unknown'));if(release.created_at)row(details,t('published'),timestamp(release.created_at));if(release.source_commit)row(details,t('sourceCommit'),release.source_commit);
   const list=$('maintenance-release-components');list.replaceChildren();for(const item of (Array.isArray(release.components)?release.components:[]).slice(0,100)){const text=typeof item==='string'?role(item):role(item.role)+' · '+(item.version||release.version||t('unknown'));list.append(el('li',text));}
   const blocked=$('maintenance-release-blocked');blocked.hidden=verified&&!installed&&release.compatible===true;blocked.className=installed?'info':'warning';blocked.textContent=t(!verified?'signatureBlocked':installed?'alreadyInstalled':'compatibilityBlocked');
  }
  $('maintenance-update').disabled=!canUpdate();$('maintenance-update').textContent=t(installed?'installed':pending&&!pending.id&&sameRequest('update',release?.id)?'retryReview':'update');
 }
 function renderJob(){
  const job=data?.job,card=$('maintenance-progress-card');card.hidden=!job;if(!job)return;
  $('maintenance-progress-title').textContent=t(job.operation==='restore'?'restoreTask':'updateTask');$('maintenance-progress-state').textContent=state(job.state);$('maintenance-progress-state').dataset.state=job.state||'';
  let detail=job.state==='succeeded'?t(job.operation==='restore'?'restoreComplete':'updateComplete'):phase(job.phase);
  if(job.rollback)detail=t('rollbackComplete');if(job.error)detail+=' '+(ctx.error?ctx.error(job.error):t('taskFailed'));if(job.state==='needs_attention')detail=t('needsAttention');$('maintenance-progress-detail').textContent=detail;
  const total=Number(job.progress?.total),completed=Number(job.progress?.completed),progress=$('maintenance-progress');progress.hidden=!(Number.isFinite(total)&&total>0&&Number.isFinite(completed));if(!progress.hidden){progress.max=total;progress.value=Math.min(total,Math.max(0,completed));progress.setAttribute('aria-label',t('taskProgress'));}
  const backup=job.backup,backupBox=$('maintenance-progress-backup');backupBox.hidden=!backup;backupBox.textContent=t(backup?.verified===true?'backupVerified':'backupPending');$('maintenance-progress-updated').textContent=job.updated_at||job.updated?t('updatedAt',{date:timestamp(job.updated_at||job.updated)}):'';
 }
 function renderCheckpoints(){
  const box=$('maintenance-checkpoints');box.replaceChildren();const records=Array.isArray(data?.checkpoints)?data.checkpoints:[];
  if(!records.length){box.append(el('p',t('noCheckpoints'),'maintenance-empty'));return;}
  for(const checkpoint of records.slice(0,50)){const card=el('article',undefined,'maintenance-checkpoint'),content=el('div'),title=el('h3',checkpoint.version||t('checkpoint'));content.append(title,el('p',timestamp(checkpoint.created_at||checkpoint.created)),el('small',checkpoint.id||'','maintenance-reference'));
   const scope=Array.isArray(checkpoint.components)?checkpoint.components.map(v=>role(typeof v==='string'?v:v.role)).join(' · '):t('softwareScope');content.append(el('p',scope,'field-help'));
   const action=el('div',undefined,'maintenance-checkpoint-actions'),tag=el('span',t(checkpoint.verified===true?'checkpointVerified':'checkpointUnverified'),'tag');tag.dataset.state=checkpoint.verified===true?'verified':'unverified';const button=el('button',t('restore'));button.type='button';button.disabled=!canRestore(checkpoint);button.onclick=()=>confirm('restore',checkpoint,button);action.append(tag,button);card.append(content,action);box.append(card);
  }
 }
 function renderHistory(){const box=$('maintenance-history');box.replaceChildren();const history=Array.isArray(data?.history)?data.history:[];if(!history.length){box.append(el('p',t('noHistory'),'maintenance-empty'));return;}for(const job of history.slice(0,20)){const card=el('article',undefined,'card maintenance-history-item'),info=el('div');info.append(el('h3',t(job.operation==='restore'?'restoreTask':'updateTask')),el('p',(job.version?job.version+' · ':'')+timestamp(job.updated_at||job.updated||job.created_at||job.created)));if(job.rollback)info.append(el('small',t('rollbackComplete')));if(job.error)info.append(el('small',ctx.error?ctx.error(job.error):t('taskFailed'),'history-error'));card.append(info,el('span',state(job.state),'tag'));box.append(card);}}
 function renderSelection(){if(!selection)return;$('maintenance-confirm-title').textContent=t(selection.operation==='restore'?'confirmRestore':'confirmUpdate');$('maintenance-confirm-help').textContent=t(selection.operation==='restore'?'confirmRestoreHelp':'confirmUpdateHelp');const details=$('maintenance-confirm-details');details.replaceChildren();row(details,t(selection.operation==='restore'?'checkpoint':'releaseId'),selection.id);row(details,t('selectedVersion'),selection.version);row(details,t('scope'),selection.scope);$('maintenance-confirm-submit').textContent=t('confirmStart');}
 function render(){if(!ctx)return;$('maintenance-unpaired').hidden=ready;$('maintenance-refresh').disabled=!ready||refreshing||submitting;renderCurrent();renderRelease();renderJob();renderCheckpoints();renderHistory();renderSelection();}
 function planPoll(){clearTimeout(timer);if(!ready||!visible&&!jobBusy()&&!pending)return;timer=setTimeout(refresh,document.hidden||!visible?12000:jobBusy()||pending?2000:7000);}
 async function refresh(){
  clearTimeout(timer);if(!ready||refreshing)return;const generation=serial;refreshing=true;render();
  try{const next=await ctx.api('maintenance/status');if(generation!==serial)return;data=next;fetchedAt=Date.now();
   const ack=pending&&(next.last_request?.idempotency_key===pending.key||pending.id&&(next.job?.id===pending.id||next.job?.request_id===pending.id||next.last_request?.id===pending.id));
   if(ack){const error=next.last_request?.error,key=pending.operation+':'+pending.target;if(keys.get(key)===pending.key)keys.delete(key);pending=null;if(error)message(()=>ctx.error?ctx.error(error):t('requestFailed'),true);else {message('');if(selection)closeDialog();}}
   if(next.enabled===false)message(()=>t('unavailable'),true);else if(next.error)message(()=>ctx.error?ctx.error(next.error):t('requestFailed'),true);else if(next.job?.state==='needs_attention')message(()=>t('needsAttention'),true);else if(!pending)message('');
  }catch(error){if(generation!==serial)return;fetchedAt=0;message(()=>error.code?(ctx.error?ctx.error(error.code):error.message):t('requestFailed'),true);}
  finally{if(generation===serial){refreshing=false;render();planPoll();}}
 }
 function confirm(operation,item,trigger){
  if(operation==='update'?!canUpdate():!canRestore(item))return;
  returnFocus=trigger;selection={operation,id:item.id,version:item.version||t('unknown'),scope:(Array.isArray(item.components)?item.components.map(v=>role(typeof v==='string'?v:v.role)).join(' · '):'')||t('softwareScope'),binding,serial};$('maintenance-confirm-form').reset();$('maintenance-confirm-message').hidden=true;renderSelection();const dialog=$('maintenance-confirm');if(typeof dialog.showModal==='function')dialog.showModal();else dialog.setAttribute('open','');$('maintenance-account-password').focus();
 }
 function requestKey(selection){const key=selection.operation+':'+selection.id;if(!keys.has(key)){if(!globalThis.crypto?.getRandomValues)throw Error(t('requestFailed'));const bytes=crypto.getRandomValues(new Uint8Array(16));keys.set(key,Array.from(bytes,v=>v.toString(16).padStart(2,'0')).join(''));}return keys.get(key);}
 async function submit(event){
  event.preventDefault();if(submitting||!selection)return;const current=selection,generation=serial;
  if(current.serial!==serial||current.binding!==binding){closeDialog();return;}
  const source=current.operation==='update'?data?.release:(data?.checkpoints||[]).find(v=>v.id===current.id);
  const scope=source?((Array.isArray(source.components)?source.components.map(v=>role(typeof v==='string'?v:v.role)).join(' · '):'')||t('softwareScope')):'';
  if(!source||source.id!==current.id||(source.version||t('unknown'))!==current.version||scope!==current.scope||(current.operation==='update'?!canUpdate():!canRestore(source))){closeDialog();message(()=>t('selectionChanged'),true);return;}
  if(!$('maintenance-confirm-form').reportValidity())return;
  let key;try{key=requestKey(current);}catch{message(()=>t('requestFailed'),true);return;}
  const body={operation:current.operation,idempotency_key:key,account_password:$('maintenance-account-password').value,[current.operation==='update'?'release_id':'checkpoint_id']:current.id};$('maintenance-account-password').value='';submitting=true;pending={key,operation:current.operation,target:current.id,id:null};for(const node of $('maintenance-confirm-form').querySelectorAll('button,input'))node.disabled=true;render();
  try{const result=await ctx.api('maintenance/request',body);if(generation!==serial)return;pending.id=result.request_id||result.job_id||null;message(()=>t('requestQueued'));closeDialog();}
  catch(error){if(generation!==serial)return;if(error.code){pending=null;message(()=>ctx.error?ctx.error(error.code):error.message||t('requestFailed'),true);}else message(()=>t('requestUnknown'),true);$('maintenance-confirm-message').textContent=error.code?error.message:t('requestUnknown');$('maintenance-confirm-message').hidden=false;}
  finally{body.account_password='';if(generation===serial){submitting=false;for(const node of $('maintenance-confirm-form').querySelectorAll('button,input'))node.disabled=false;render();refresh();}}
 }
 function mount(options){ctx=options;$('maintenance-refresh').onclick=refresh;$('maintenance-update').onclick=()=>confirm('update',data?.release,$('maintenance-update'));$('maintenance-confirm-form').addEventListener('submit',submit);for(const id of ['maintenance-confirm-close','maintenance-confirm-cancel'])$(id).onclick=()=>{if(!submitting)closeDialog();};$('maintenance-confirm').addEventListener('cancel',event=>{if(submitting)event.preventDefault();else closeDialog();});document.addEventListener('visibilitychange',()=>{if(!document.hidden&&visible&&ready)refresh();else planPoll();});render();}
 function session(value,nextBinding){const changed=binding!==nextBinding;if(changed||!value&&ready)reset();binding=nextBinding;ready=!!value;render();if(ready&&visible&&!data)refresh();}
 function view(value){visible=!!value;if(!visible&&!submitting)closeDialog();if(visible&&ready)return refresh();planPoll();}
 function language(){if(selection&&!submitting)closeDialog();message(messageValue,$('maintenance-message').dataset.error==='true');render();}
 return {mount,session,view,language,refresh};
})();
