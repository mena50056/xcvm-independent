(()=>{'use strict';const root=document.getElementById('horus-proxy');if(!root)return;
 const data=JSON.parse(document.getElementById('hp-data').textContent),form=document.getElementById('hp-form'),t=(en,ar)=>data.ar?ar:en,hosts=document.getElementById('hp-hosts'),message=document.getElementById('hp-message');let dirty=false;
 const show=(text,kind='error')=>{message.textContent=text;message.dataset.kind=kind;message.hidden=false;};
 const labels={unconfigured:t('Not configured','غير مضبوط'),not_connected:t('Waiting for installation','في انتظار التثبيت'),offline:t('Agent offline','الوكيل غير متصل'),failed:t('Apply failed — previous settings retained','تعذر التطبيق — الإعدادات السابقة مستمرة'),pending:t('Saved · waiting for application','محفوظ · في انتظار التطبيق'),applied:t('Applied & confirmed','مطبّق ومؤكد')};
 const errors={PROFILE_CONFLICT:t('This configuration changed in another session. Reload before saving.','تم تعديل الإعدادات في جلسة أخرى؛ أعد تحميل الصفحة قبل الحفظ.'),DUPLICATE_IP:t('This IP belongs to another server.','هذا الـIP مسجل لسيرفر آخر.'),OVERLAPPING_PORTS:t('HTTP and HTTPS ports must not overlap.','بورتات HTTP وHTTPS لا يمكن أن تتكرر.'),INVALID_CSRF:t('Session expired. Reload this page.','انتهت الجلسة؛ أعد تحميل الصفحة.'),MAIN_TLS_NOT_CONFIGURED:t('Configure the MAIN HTTPS address and public certificate before downloading.','اضبط عنوان HTTPS وشهادة المين العامة قبل التحميل.')};
 function hostRow(row={host:'',parent_id:0,certificate:'auto'}){const div=document.createElement('div');div.className='hp-host-row';
  const label=(text,element)=>{const l=document.createElement('label');l.textContent=text;l.append(element);div.append(l);return element;};
  const name=document.createElement('input');name.className='form-control';name.dir='ltr';name.value=row.host;name.required=true;name.maxLength=253;name.dataset.host='';label(t('Domain / hostname','الدومين / الهوست'),name);
  const target=document.createElement('select');target.className='form-select';target.dataset.parent='';for(const p of [{id:0,name:t('Default upstream','السيرفر الافتراضي')},...data.parents]){const o=new Option(p.name,p.id);target.add(o);}target.value=row.parent_id;label(t('Route to','التوجيه إلى'),target);
  const cert=document.createElement('input');cert.className='form-control';cert.dir='ltr';cert.value=row.certificate;cert.required=true;cert.pattern='[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}';cert.dataset.cert='';label(t('Certificate alias','اسم الشهادة'),cert);
  const remove=document.createElement('button');remove.type='button';remove.className='btn btn-outline-danger';remove.textContent='×';remove.setAttribute('aria-label',t('Remove host','حذف الهوست'));remove.onclick=()=>{div.remove();dirty=true;syncInstallButton();};div.append(remove);hosts.append(div);
 }
 for(const [key,value] of Object.entries({monitor_enabled:true,monitor_interval:60,monitor_timeout:3,monitor_failures:2,monitor_recoveries:2,certificate_warning_hours:48,monitor_ca:'',...data.profile})){const el=form.elements.namedItem(key);if(!el)continue;if(el.type==='checkbox')el.checked=value;else if(el.multiple){for(const o of el.options)o.selected=value.includes(Number(o.value));}else el.value=Array.isArray(value)?value.join(', '):value;}
 for(const row of data.profile.hosts)hostRow(row);
 document.querySelectorAll('[data-ca]').forEach(el=>el.value=data.profile.upstream_cas[el.dataset.ca]||'');document.querySelectorAll('[data-tls-name]').forEach(el=>el.value=data.profile.upstream_tls_names[el.dataset.tlsName]||'');
 const showUpstreams=()=>{const selected=Array.from(form.elements.parent_ids.selectedOptions,o=>o.value);document.querySelectorAll('[data-upstream]').forEach(el=>el.hidden=!selected.includes(el.dataset.upstream));};showUpstreams();form.elements.parent_ids.addEventListener('change',showUpstreams);
 form.addEventListener('input',()=>{dirty=true;syncInstallButton();});form.addEventListener('change',()=>{dirty=true;syncInstallButton();});document.getElementById('hp-add-host').onclick=()=>{hostRow();dirty=true;syncInstallButton();};
 async function status(){if(!data.id)return;try{const r=await fetch('./api?action=proxy_profile&sub=status&id='+data.id,{headers:{'X-Requested-With':'XMLHttpRequest'},cache:'no-store'});const answer=await r.json();if(!answer.result)throw Error(answer.error||'STATUS_FAILED');const s=answer.status;document.getElementById('hp-state').textContent=labels[s.state]||s.state;document.getElementById('hp-state').dataset.state=s.state;document.getElementById('hp-sync').textContent=s.last_sync?t('Last sync: ','آخر اتصال: ')+new Date(s.last_sync*1000).toLocaleTimeString():t('No agent has connected yet.','لم يتصل وكيل البروكسي بعد.');document.getElementById('hp-revision').textContent=s.desired_revision||'';if(s.last_error)show(s.last_error);}catch(e){show(t('Could not refresh status. ','تعذر تحديث الحالة. ')+e.message);}}
 document.getElementById('hp-refresh').onclick=status;
 form.addEventListener('submit',async event=>{event.preventDefault();if(!form.reportValidity())return;const button=document.getElementById('hp-save');button.disabled=true;message.hidden=true;
  try{const profile={...data.profile};for(const el of form.elements){if(!el.name)continue;profile[el.name]=el.type==='checkbox'?el.checked:el.multiple?Array.from(el.selectedOptions,x=>Number(x.value)):el.type==='number'?Number(el.value):el.value;}
   profile.default_parent_id=Number(profile.default_parent_id);profile.hosts=Array.from(hosts.children,row=>({host:row.querySelector('[data-host]').value,parent_id:Number(row.querySelector('[data-parent]').value),certificate:row.querySelector('[data-cert]').value}));profile.upstream_cas={};profile.upstream_tls_names={};document.querySelectorAll('[data-ca]').forEach(el=>{if(profile.parent_ids.includes(Number(el.dataset.ca)))profile.upstream_cas[el.dataset.ca]=el.value;});document.querySelectorAll('[data-tls-name]').forEach(el=>{if(profile.parent_ids.includes(Number(el.dataset.tlsName)))profile.upstream_tls_names[el.dataset.tlsName]=el.value;});
   const response=await fetch('./api?action=proxy_profile&sub=save&id='+data.id,{method:'POST',headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},body:JSON.stringify({csrf:data.csrf,revision:data.revision,profile})});const answer=await response.json();if(!answer.result)throw Error(answer.error||'SAVE_FAILED');data.id=answer.id;data.revision=answer.revision;data.profile=profile;dirty=false;history.replaceState(null,'','./proxy?id='+data.id);rememberInstall();syncInstallButton();const pack=document.getElementById('hp-package');if(pack)pack.disabled=false;show(t('Saved. The agent will apply and confirm the revision.','تم الحفظ؛ الوكيل سيطبق الإعدادات ويؤكد تشغيلها.'),'success');await status();
  }catch(e){show(errors[e.message]||t('Could not save: ','تعذر الحفظ: ')+e.message);}finally{button.disabled=false;}});
 const pack=document.getElementById('hp-package');if(pack)pack.onclick=async()=>{if(dirty){show(t('Save your changes before downloading the installer.','احفظ التعديلات قبل تحميل حزمة التثبيت.'));return;}pack.disabled=true;try{const body=new URLSearchParams({csrf:data.csrf});const response=await fetch('./api?action=proxy_profile&sub=enrollment&id='+data.id,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body});const answer=await response.json();if(!answer.result)throw Error(answer.error||'PACKAGE_FAILED');const bytes=Uint8Array.from(atob(answer.package),c=>c.charCodeAt(0));const url=URL.createObjectURL(new Blob([bytes],{type:'application/zip'})),a=document.createElement('a');a.href=url;a.download='horus-proxy-'+data.id+'.zip';a.click();setTimeout(()=>URL.revokeObjectURL(url),30000);}catch(e){show(errors[e.message]||e.message);}finally{pack.disabled=false;}};
 // SSH credentials belong only to this separate form, never to hp-form,
 // profile serialization, browser storage, history or status rendering.
 const installOpen=document.getElementById('hp-install-open'),installDialog=document.getElementById('hp-install-dialog'),installForm=document.getElementById('hp-install-form');
 let installJob=null,installWorking=false,installPolling=false,installUncertain=false,installTimer,installGeneration=0,installReturnFocus=null;
 const installActive=new Set(['queued','running']),installTerminal=new Set(['succeeded','failed','attention','cancelled','expired']);
 const installNoteCodes=new Set(['savedProfile','freshProxy','passwordSecret','sshFingerprint','partialFailure','publicTLS','localTLS']);
 const iw=key=>data.install_words?.[key]||key,ie=id=>document.getElementById('hp-install-'+id);
 function syncInstallButton(){if(!installOpen)return;installOpen.disabled=!data.id||dirty&&!installJob||installWorking;installOpen.title=!data.id||dirty&&!installJob?iw('saveFirst'):'';installOpen.textContent=iw(installWorking?'working':installJob&&(installActive.has(installJob.state)||installJob.state==='unknown'||installUncertain)?'progress':'open');}
 function installMessage(text,bad=true){const box=ie('message');box.textContent=text||'';box.hidden=!text;box.dataset.kind=bad?'error':'success';}
 function installError(error){const code=error?.message||'';if(code==='INVALID_CSRF'||code==='FORBIDDEN'||code==='ADMIN_REQUIRED')return iw('badSession');if(code==='INSTALL_PROFILE_CHANGED'||code==='PROFILE_CONFLICT'||code==='INSTALL_PROFILE_REQUIRED')return iw('profileChanged');if(code==='INSTALL_TARGET_BUSY'||code==='BUSY')return iw('targetBusy');if(code==='INSTALL_ALREADY_CONNECTED'||code==='INSTALL_EXISTING_SERVER')return iw('freshFailed');if(code==='INSTALL_SSH_FINGERPRINT')return iw('hostKeyFailed');if(code==='INSTALL_ENABLE_FOR_PUBLIC_TLS')return iw('enableForTls');if(code==='INSTALL_PUBLIC_TLS_PORT80')return iw('port80ForTls');return iw('requestFailed');}
 function rememberInstall(){if(!installOpen||!data.id)return;const params=new URLSearchParams(location.search);params.set('id',String(data.id));params.delete('new');if(installJob&&/^[a-f0-9]{32}$/.test(installJob.id))params.set('install_job',installJob.id);else params.delete('install_job');history.replaceState(null,'','./proxy?'+params.toString());}
 function installRow(box,label,value){const dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=label;dd.textContent=String(value??'—');box.append(dt,dd);}
 function installState(job){return iw(installUncertain?'unknown':['review','queued','running','succeeded','failed','attention','cancelled','expired','unknown'].includes(job?.state)?job.state:'unknown');}
 function renderInstall(){
  if(!installOpen)return;syncInstallButton();
  const review=installJob?.state==='review'&&!installUncertain,progress=!!installJob&&!review;
  ie('details').hidden=!!installJob;ie('review').hidden=!review;ie('progress').hidden=!progress;
  installDialog.setAttribute('aria-busy',String(installWorking||installPolling));ie('prepare').disabled=installWorking;ie('prepare').textContent=iw(installWorking&&!installJob?'working':'prepare');ie('confirm').disabled=installWorking||installUncertain||!ie('reviewed').checked;ie('confirm').textContent=iw(installWorking&&installJob?.state==='review'?'working':'confirm');ie('cancel').disabled=installWorking;ie('close').disabled=installWorking;ie('status').disabled=installWorking||installPolling;
  if(review){
   const plan=installJob.plan||{},box=ie('plan');box.replaceChildren();
   installRow(box,iw('ip'),plan.ip);installRow(box,iw('user'),installJob.ssh_user||'root');installRow(box,iw('port'),plan.ssh_port);installRow(box,iw('hostKey'),plan.fingerprint);
   installRow(box,iw('ports'),'HTTP '+(plan.http_ports||data.profile.http_ports||[]).join(', ')+' · HTTPS '+(plan.https_ports||data.profile.https_ports||[]).join(', '));
   const routes=(plan.hosts||data.profile.hosts||[]).map(row=>row.host+(row.parent_id?' → #'+row.parent_id:'')+(row.certificate?' ['+row.certificate+']':''));installRow(box,iw('hosts'),routes.length?routes.join(' · '):'IP');
   installRow(box,iw('upstreams'),(plan.parent_ids||data.profile.parent_ids||[]).map(id=>data.parents.find(parent=>Number(parent.id)===Number(id))?.name||'#'+id).join(' · '));if(plan.capacity!==undefined)installRow(box,iw('capacity'),plan.capacity);installRow(box,iw('tls'),iw(plan.tls_mode==='public_ip'?'tlsPublic':'tlsLater'));installRow(box,iw('revision'),plan.profile_revision||data.revision);
   const noteTexts=Array.isArray(installJob.note_codes)&&installJob.note_codes.length
    ? installJob.note_codes.filter(code=>installNoteCodes.has(code)&&typeof data.install_words?.[code]==='string').map(code=>iw(code))
    : Array.isArray(installJob.notes)?installJob.notes:[];
   const notes=ie('notes');notes.replaceChildren();for(const text of noteTexts.slice(0,12)){const li=document.createElement('li');li.textContent=String(text);notes.append(li);}
  }
  if(progress){
   const state=ie('state');state.textContent=installState(installJob);state.dataset.state=installUncertain?'unknown':installJob.state;
   const meta=ie('progress-meta');meta.replaceChildren();installRow(meta,iw('job'),installJob.id);installRow(meta,iw('phase'),data.install_words?.phases?.[installJob.phase]||installState(installJob));
   const resultKeys={ssh_authentication:'sshFailed',fresh_server_required:'freshFailed',existing_server:'freshFailed',proxy_profile_changed:'profileChanged',profile_changed:'profileChanged',public_tls_failed:'tlsFailed',proxy_sync_failed:'tlsFailed',proxy_installed_check_tls_firewall:'tlsFailed',proxy_installed_disabled:'installedDisabled'};
   ie('result').textContent=installUncertain||installJob.state==='unknown'?iw('requestFailed'):iw(resultKeys[installJob.result]||(installActive.has(installJob.state)?installJob.state:'done'));ie('new').hidden=!installTerminal.has(installJob.state)||installUncertain;ie('new').disabled=installWorking||dirty;
  }
 }
 async function installationRequest(action,payload){
  const url='./api?action=proxy_profile&sub='+action+'&id='+data.id;
  const body=payload?new URLSearchParams({csrf:data.csrf,...payload}):null;
  try{
   const response=await fetch(body?url:url+'&job_id='+encodeURIComponent(installJob?.id||''),{method:body?'POST':'GET',headers:{'X-Requested-With':'XMLHttpRequest'},body,cache:'no-store'});
   const answer=await response.json();if(answer.result!==true)throw Error(answer.error||'PROXY_OPERATION_FAILED');
   const job=answer.installation;if(!job||!/^[a-f0-9]{32}$/.test(job.id)||!['review','queued','running','succeeded','failed','attention','cancelled','expired','unknown'].includes(job.state))throw Error('INVALID_INSTALL_STATUS');
   if(Number(job.plan?.profile_id)!==Number(data.id))throw Error('INSTALL_PROFILE_CHANGED');return job;
  }finally{if(body)body.delete('root_password');if(payload&&Object.hasOwn(payload,'root_password'))payload.root_password='';}
 }
 function planInstallPoll(){clearTimeout(installTimer);if(!installJob||installTerminal.has(installJob.state)&&!installUncertain)return;installTimer=setTimeout(pollInstall,document.hidden?12000:installActive.has(installJob.state)||installUncertain?2000:7000);}
 async function pollInstall(){
  if(!installOpen||!installJob||installPolling||installWorking)return;const generation=installGeneration,id=installJob.id;installPolling=true;renderInstall();
  try{const next=await installationRequest('install_status');if(generation!==installGeneration||installJob?.id!==id)return;installJob=next;installUncertain=false;rememberInstall();installMessage('');if(installTerminal.has(next.state))status();}
  catch(error){if(generation===installGeneration){installUncertain=true;installMessage(installError(error));}}
  finally{if(generation===installGeneration){installPolling=false;renderInstall();planInstallPoll();}}
 }
 async function cancelInstall(){
  if(installWorking)return false;
  if(installJob?.state==='review'&&!installUncertain){
   const generation=installGeneration;installWorking=true;clearTimeout(installTimer);renderInstall();
   try{const next=await installationRequest('install_cancel',{job_id:installJob.id,token:installJob.token||''});if(generation!==installGeneration)return false;installJob=next;installUncertain=false;rememberInstall();}
   catch{installUncertain=true;installMessage(iw('cancelFailed'));return false;}
   finally{installWorking=false;renderInstall();planInstallPoll();}
  }
  return !installUncertain;
 }
 async function closeInstall(){
  if(!await cancelInstall())return;ie('password').value='';ie('reviewed').checked=false;
  if(installDialog.open){if(typeof installDialog.close==='function')installDialog.close();else installDialog.removeAttribute('open');}if(installReturnFocus?.isConnected)installReturnFocus.focus();installReturnFocus=null;
 }
 if(installOpen){
  installOpen.onclick=()=>{if(!data.id||dirty&&!installJob){show(iw('saveFirst'));return;}installReturnFocus=installOpen;ie('ip').value=data.profile.server_ip||'';ie('password').value='';installMessage('');renderInstall();if(!installDialog.open){if(typeof installDialog.showModal==='function')installDialog.showModal();else installDialog.setAttribute('open','');}if(!installJob)ie('password').focus();else pollInstall();};
  installForm.addEventListener('submit',async event=>{
   event.preventDefault();if(installWorking||installJob)return;if(dirty||!data.id){installMessage(iw('saveFirst'));return;}if(!installForm.reportValidity())return;
   const payload={revision:data.revision,ssh_port:ie('port').value,root_username:'root',root_password:ie('password').value,expected_hostkey:ie('fingerprint').value,tls_mode:ie('tls').value,fresh:ie('fresh').checked?'yes':''};
   ie('password').value='';const generation=++installGeneration;installWorking=true;clearTimeout(installTimer);installMessage('');renderInstall();
   try{const next=await installationRequest('install_prepare',payload);if(generation!==installGeneration)return;installJob=next;installUncertain=false;ie('reviewed').checked=false;rememberInstall();}
   catch(error){if(generation===installGeneration)installMessage(installError(error));}
   finally{payload.root_password='';ie('password').value='';if(generation===installGeneration){installWorking=false;renderInstall();planInstallPoll();}}
  });
  ie('reviewed').addEventListener('change',renderInstall);
  ie('confirm').onclick=async()=>{
   if(installWorking||installUncertain||installJob?.state!=='review'||!ie('reviewed').checked)return;if(dirty){installMessage(iw('saveFirst'));return;}
   const generation=installGeneration;installWorking=true;clearTimeout(installTimer);installMessage('');renderInstall();
   try{const next=await installationRequest('install_confirm',{job_id:installJob.id,token:installJob.token||''});if(generation!==installGeneration)return;installJob=next;installUncertain=false;rememberInstall();}
   catch(error){if(generation===installGeneration){installUncertain=true;installMessage(installError(error));}}
   finally{if(generation===installGeneration){installWorking=false;ie('password').value='';renderInstall();planInstallPoll();}}
  };
  ie('cancel').onclick=closeInstall;ie('close').onclick=closeInstall;ie('status').onclick=pollInstall;
  ie('new').onclick=()=>{if(installWorking||installUncertain||!installTerminal.has(installJob?.state))return;installGeneration++;installJob=null;clearTimeout(installTimer);installForm.reset();ie('reviewed').checked=false;rememberInstall();installMessage('');ie('ip').value=data.profile.server_ip||'';renderInstall();};
  installDialog.addEventListener('cancel',event=>{event.preventDefault();closeInstall();});
  document.addEventListener('visibilitychange',()=>{if(!document.hidden&&installJob)pollInstall();});
  const remembered=new URLSearchParams(location.search).get('install_job');if(/^[a-f0-9]{32}$/.test(remembered||'')){installJob={id:remembered,state:'unknown'};installUncertain=true;pollInstall();}
  renderInstall();
 }
 window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});status();setInterval(()=>{if(!document.hidden)status();},10000);
})();
