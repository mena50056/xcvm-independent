import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import {webcrypto} from 'node:crypto';
import {fileURLToPath} from 'node:url';

const root=path.dirname(fileURLToPath(import.meta.url));
const source=fs.readFileSync(path.join(root,'control/maintenance.js'),'utf8');
const html=fs.readFileSync(path.join(root,'control/index.html'),'utf8');
const words=JSON.parse(fs.readFileSync(path.join(root,'control/i18n/en.json'),'utf8'));
const required=new Set([...html.matchAll(/data-i18n="(maintenance_[^"]+)"/g)].map(v=>v[1]));
for(const match of source.matchAll(/\bt\('([A-Za-z0-9_]+)'/g))if(!match[1].endsWith('_'))required.add('maintenance_'+match[1]);
for(const lang of ['en','ar','fr','es']){
 const dictionary=JSON.parse(fs.readFileSync(path.join(root,'control/i18n/'+lang+'.json'),'utf8'));
 for(const key of required)assert.equal(typeof dictionary[key],'string',lang+' lacks '+key);
}

function fixture(){return {enabled:true,paired:true,current:{main:{version:'v0.1.0-lab.14',status:'online'},ui:{version:'v0.1.0-lab.14',status:'ready'},nodes:[]},release:{id:'release-15',version:'v0.1.0-lab.15',signed:true,compatible:true,source_commit:'a'.repeat(40),created_at:1796340000,summary:'Verified candidate',components:[{role:'main'},{role:'nodes'},{role:'ui'}]},checkpoints:[{id:'point-14',version:'v0.1.0-lab.14',created_at:1796340000,verified:true,restorable:true,components:['main','nodes','ui']}],job:null,history:[]};}
function makeUI(api,dictionaryOverrides={}){
 let activeElement=null,clock=1796340000000,dictionary={...words,...dictionaryOverrides};
 class Element{
  constructor(tag='div',id=''){this.tagName=tag.toUpperCase();this.id=id;this.children=[];this.attributes={};this.dataset={};this.hidden=false;this.disabled=false;this.value='';this.checked=false;this.open=false;this.listeners={};this.isConnected=true;this._text='';}
  set innerHTML(v){throw new Error('Untrusted HTML insertion');}
  set textContent(value){this._text=String(value);this.children=[];}
  get textContent(){return this._text+this.children.map(n=>n.textContent).join('');}
  append(...nodes){this.children.push(...nodes);}
  replaceChildren(...nodes){this._text='';this.children=[...nodes];}
  setAttribute(name,value){this.attributes[name]=String(value);if(name==='open')this.open=true;}
  removeAttribute(name){delete this.attributes[name];if(name==='open')this.open=false;}
  addEventListener(name,fn){(this.listeners[name]??=[]).push(fn);}
  focus(){activeElement=this;}
  showModal(){assert.equal(this.open,false);this.open=true;}
  close(){this.open=false;}
  querySelectorAll(selector){const tags=selector.split(',').map(s=>s.toUpperCase()),out=[];for(const child of this.children){if(tags.includes(child.tagName))out.push(child);out.push(...child.querySelectorAll(selector));}return out;}
  reset(){for(const child of this.querySelectorAll('input')){child.value='';child.checked=false;}}
  reportValidity(){return elements.get('maintenance-reviewed').checked&&!!elements.get('maintenance-account-password').value;}
 }
 const elements=new Map([...html.matchAll(/<([a-z][a-z0-9]*)\b[^>]*\bid="([^"]+)"/g)].map(v=>[v[2],new Element(v[1],v[2])]));
 const form=elements.get('maintenance-confirm-form');form.append(...['maintenance-reviewed','maintenance-account-password','maintenance-confirm-submit','maintenance-confirm-cancel','maintenance-confirm-close'].map(id=>elements.get(id)));
 const listeners={},timers=new Map();let timerId=0;
 const document={body:{dataset:{panelBrandName:'AZIPTV'}},hidden:false,getElementById:id=>{assert.ok(elements.has(id),id);return elements.get(id);},createElement:tag=>new Element(tag),addEventListener:(name,fn)=>{listeners[name]=fn;}};
 const context={window:{},document,crypto:webcrypto,Uint8Array,Date:class extends Date{static now(){return clock;}},setTimeout:(fn,delay)=>{const id=++timerId;timers.set(id,{fn,delay});return id;},clearTimeout:id=>timers.delete(id),console};vm.createContext(context);vm.runInContext(source,context);
 const ui=context.window.HorusMaintenance,translate=(key,values={})=>Object.entries(values).reduce((text,[name,value])=>text.replaceAll('{'+name+'}',String(value)),dictionary[key]||key);
 ui.mount({base:'/QA',api,t:translate,error:code=>dictionary['e_'+code]||'ERROR '+code,stamp:value=>'time '+value});
 return {ui,elements,timers,language:lang=>{dictionary=JSON.parse(fs.readFileSync(path.join(root,'control/i18n/'+lang+'.json'),'utf8'));ui.language();},clock:amount=>{clock+=amount;},activeElement:()=>activeElement,flush:async()=>{for(let i=0;i<8;i++)await Promise.resolve();},start:async()=>{ui.session(true,'qa-main-1');await ui.view(true);},submit:async()=>form.listeners.submit[0]({preventDefault(){}}),fill:()=>{elements.get('maintenance-reviewed').checked=true;elements.get('maintenance-account-password').value='private-fixture-password';}};
}

// Tenant labels are presentation data: translation parameters and release notes
// use the panel identity without changing the signed release or API requests.
{
 const state=fixture(),requests=[];state.release.summary='Horus / حورس verified candidate';
 const x=makeUI(async(p,d)=>{requests.push([p,d]);return structuredClone(state);},{maintenance_available:'Available release for {brand}'});await x.start();
 assert.equal(x.elements.get('maintenance-release-title').textContent,'Available release for AZIPTV');
 for(const lang of ['ar','fr','es','en']){x.language(lang);assert.equal(x.elements.get('maintenance-release-summary').textContent,'AZIPTV / AZIPTV verified candidate');}
 assert.equal(state.release.summary,'Horus / حورس verified candidate');
 assert.equal(state.release.id,'release-15');assert.equal(state.release.signed,true);
 assert.ok(requests.every(([p])=>p==='maintenance/status'));
}

// An invalid release or checkpoint never gains an actionable confirmation.
{
 const state=fixture();state.release.signed=false;state.checkpoints[0].verified=false;const requests=[];
 const x=makeUI(async(p,d)=>{requests.push([p,d]);return structuredClone(state);});await x.start();
 assert.equal(x.elements.get('maintenance-update').disabled,true);x.elements.get('maintenance-update').onclick();assert.equal(x.elements.get('maintenance-confirm').open,false);
 assert.match(x.elements.get('maintenance-current').textContent,/No registered load balancers/);
 const checkpoints=x.elements.get('maintenance-checkpoints');assert.equal(checkpoints.children[0]?.children.length,2,checkpoints.textContent+' | '+x.elements.get('maintenance-message').textContent);const restore=checkpoints.children[0].children[1].children[1];assert.equal(restore.disabled,true);restore.onclick();assert.equal(x.elements.get('maintenance-confirm').open,false);
 state.release.signed=true;state.release.compatible=false;await x.ui.refresh();assert.equal(x.elements.get('maintenance-update').disabled,true);
 assert.ok(requests.every(([p])=>p==='maintenance/status'));
}

// Equal versions are not an incompatibility warning once the root status proves
// the exact signed release is installed. The action stays disabled, including
// contradictory compatibility data. Four-language changes preserve the state.
{
 const state=fixture(),requests=[];state.current.main.version=state.current.ui.version=state.release.version;state.release.compatible=false;state.release.installed=true;
 const x=makeUI(async(p,d)=>{requests.push([p,d]);return structuredClone(state);});await x.start();
 assert.equal(x.elements.get('maintenance-release-title').textContent,words.maintenance_currentRelease);
 assert.equal(x.elements.get('maintenance-release-blocked').textContent,words.maintenance_alreadyInstalled);
 assert.equal(x.elements.get('maintenance-release-blocked').className,'info');
 assert.equal(x.elements.get('maintenance-release-blocked').hidden,false);
 assert.equal(x.elements.get('maintenance-update').textContent,words.maintenance_installed);
 assert.equal(x.elements.get('maintenance-update').disabled,true);
 x.elements.get('maintenance-update').onclick();assert.equal(x.elements.get('maintenance-confirm').open,false);
 for(const lang of ['ar','fr','es','en']){x.language(lang);const dictionary=JSON.parse(fs.readFileSync(path.join(root,'control/i18n/'+lang+'.json'),'utf8'));assert.equal(x.elements.get('maintenance-release-title').textContent,dictionary.maintenance_currentRelease);assert.equal(x.elements.get('maintenance-release-blocked').textContent,dictionary.maintenance_alreadyInstalled);assert.equal(x.elements.get('maintenance-update').textContent,dictionary.maintenance_installed);}
 state.release.compatible=true;await x.ui.refresh();assert.equal(x.elements.get('maintenance-update').disabled,true);
 // A subsequent release must reset the installed title, message and action.
 state.release.installed=false;state.release.version='v0.1.0-lab.16';state.release.id='release-16';await x.ui.refresh();
 assert.equal(x.elements.get('maintenance-release-title').textContent,words.maintenance_available);
 assert.equal(x.elements.get('maintenance-update').textContent,words.maintenance_update);
 assert.equal(x.elements.get('maintenance-update').disabled,false);
 assert.equal(x.elements.get('maintenance-release-blocked').hidden,true);
 assert.ok(requests.every(([p])=>p==='maintenance/status'));
}

// Matching version labels alone do not establish installed provenance. Missing
// proof, untrusted signatures, failed inspection or an active task stay blocked.
for(const problem of ['missing-proof','unsigned','inspection-error','active-task','needs-attention','transport-error']){
 const state=fixture();state.current.main.version=state.current.ui.version=state.release.version;state.release.compatible=false;state.release.installed=true;
 if(problem==='missing-proof')delete state.release.installed;
 if(problem==='unsigned')state.release.signed=false;
 if(problem==='inspection-error')state.error='MAINTENANCE_CONNECTION';
 if(problem==='active-task')state.job={operation:'update',state:'running'};
 if(problem==='needs-attention')state.job={operation:'update',state:'needs_attention'};
 let offline=false;const x=makeUI(async()=>{if(offline)throw Error('offline');return structuredClone(state);});await x.start();
 if(problem==='transport-error'){offline=true;await x.ui.refresh();}
 assert.notEqual(x.elements.get('maintenance-release-blocked').textContent,words.maintenance_alreadyInstalled,problem);
 assert.equal(x.elements.get('maintenance-update').disabled,true,problem);
 x.elements.get('maintenance-update').onclick();assert.equal(x.elements.get('maintenance-confirm').open,false,problem);
}

// Unenrolled inventory stays unknown; visible errors retranslate immediately.
{
 const state=fixture();state.current={main:null,ui:null,nodes:[]};const x=makeUI(async()=>structuredClone(state));await x.start();assert.doesNotMatch(x.elements.get('maintenance-current').textContent,/No registered load balancers/);assert.match(x.elements.get('maintenance-current').textContent,/Not verified/);
 state.error='MAINTENANCE_NOT_CONFIGURED';await x.ui.refresh();assert.equal(x.elements.get('maintenance-message').textContent,words.e_MAINTENANCE_NOT_CONFIGURED);x.language('ar');const arabic=JSON.parse(fs.readFileSync(path.join(root,'control/i18n/ar.json'),'utf8'));assert.equal(x.elements.get('maintenance-message').textContent,arabic.e_MAINTENANCE_NOT_CONFIGURED);assert.equal(x.elements.get('maintenance-message').dataset.error,'true');
}

// Ambiguous transport failures reuse the same key, never announce completion,
// and clear passwords before a background request is accepted. Once that exact
// request is acknowledged, an intentional retry after failure starts a new job.
{
 const state=fixture(),posts=[];let fail=true;
 const x=makeUI(async(p,d)=>{if(p==='maintenance/status')return structuredClone(state);posts.push(structuredClone(d));if(fail){fail=false;throw Error('offline');}const id='job-'+(posts.length-1);state.job={id,request_id:id,operation:'update',state:'queued',phase:'queued'};state.last_request={id,idempotency_key:d.idempotency_key};return {request_id:id};});await x.start();
 x.elements.get('maintenance-update').onclick();x.fill();await x.submit();await x.flush();assert.equal(x.elements.get('maintenance-account-password').value,'');assert.equal(posts.length,1);assert.equal(x.elements.get('maintenance-confirm').open,true);
 assert.match(x.elements.get('maintenance-message').textContent,/before the request was confirmed/);x.elements.get('maintenance-confirm-cancel').onclick();x.elements.get('maintenance-update').onclick();x.fill();await x.submit();await x.flush();
 assert.equal(posts.length,2);assert.equal(posts[0].idempotency_key,posts[1].idempotency_key);assert.match(posts[0].idempotency_key,/^[a-f0-9]{32}$/);assert.equal(posts[1].release_id,'release-15');assert.equal(posts[1].checkpoint_id,undefined);assert.equal(x.elements.get('maintenance-confirm').open,false);assert.equal(x.elements.get('maintenance-update').disabled,true);assert.match(x.elements.get('maintenance-progress-detail').textContent,/Waiting/);assert.doesNotMatch(x.elements.get('maintenance-progress-detail').textContent,/Update completed/);
 state.job.state='failed';state.job.phase='completed';state.job.rollback=true;state.job.error='HEALTH_FAILED';await x.ui.refresh();assert.match(x.elements.get('maintenance-progress-detail').textContent,/previous software and configuration were restored/);
 assert.equal(x.elements.get('maintenance-update').disabled,false);x.elements.get('maintenance-update').onclick();x.fill();await x.submit();await x.flush();assert.equal(posts.length,3);assert.notEqual(posts[2].idempotency_key,posts[1].idempotency_key);assert.equal(state.job.id,'job-2');assert.equal(state.job.state,'queued');assert.equal(x.elements.get('maintenance-update').disabled,true);
}

// Publishing a request ID alone does not retire its key or unblock mutations.
// Unrelated status data cannot acknowledge it; the exact job can do so later.
{
 const state=fixture(),posts=[];const x=makeUI(async(p,d)=>{if(p==='maintenance/status')return structuredClone(state);posts.push(structuredClone(d));return {request_id:'request-'+posts.length};});await x.start();
 x.elements.get('maintenance-update').onclick();x.fill();await x.submit();await x.flush();assert.equal(posts.length,1);assert.equal(x.elements.get('maintenance-update').disabled,true);assert.equal(x.elements.get('maintenance-confirm').open,false);
 state.last_request={id:'unrelated-request',idempotency_key:'unrelated-key'};state.job={id:'unrelated-job',request_id:'unrelated-request',operation:'update',state:'failed',phase:'completed'};await x.ui.refresh();assert.equal(x.elements.get('maintenance-update').disabled,true);x.elements.get('maintenance-update').onclick();assert.equal(x.elements.get('maintenance-confirm').open,false);assert.equal(posts.length,1);
 state.last_request=null;state.job={id:'accepted-job',request_id:'request-1',operation:'update',state:'failed',phase:'completed'};await x.ui.refresh();assert.equal(x.elements.get('maintenance-update').disabled,false);x.elements.get('maintenance-update').onclick();x.fill();await x.submit();await x.flush();assert.equal(posts.length,2);assert.notEqual(posts[1].idempotency_key,posts[0].idempotency_key);assert.equal(x.elements.get('maintenance-update').disabled,true);
}

// Recovery sends the reviewed checkpoint, and a changed selection is refused.
{
 const state=fixture(),posts=[];const x=makeUI(async(p,d)=>{if(p==='maintenance/status')return structuredClone(state);posts.push(structuredClone(d));return {request_id:'restore-1'};});await x.start();
 const button=()=>x.elements.get('maintenance-checkpoints').children[0].children[1].children[1];button().onclick();x.fill();state.checkpoints[0].version='replaced-without-review';await x.ui.refresh();await x.submit();assert.equal(posts.length,0);assert.equal(x.elements.get('maintenance-confirm').open,false);assert.match(x.elements.get('maintenance-message').textContent,/changed/);
 button().onclick();x.fill();await x.submit();await x.flush();assert.equal(posts.length,1);assert.equal(posts[0].operation,'restore');assert.equal(posts[0].checkpoint_id,'point-14');assert.equal(posts[0].release_id,undefined);
}

// Logout/MAIN changes invalidate late responses and clear open confirmation.
{
 let resolve;const stale=new Promise(done=>{resolve=done;});const x=makeUI(async()=>stale);x.ui.session(true,'old-main');x.ui.view(true);x.ui.session(false,'new-main');resolve(fixture());await x.flush();assert.equal(x.elements.get('maintenance-update').disabled,true);assert.equal(x.elements.get('maintenance-confirm').open,false);assert.doesNotMatch(x.elements.get('maintenance-current').textContent,/lab\.14/);
}

// A language change requires a new review and does not retain a typed password.
{
 const state=fixture();const x=makeUI(async()=>structuredClone(state));await x.start();x.elements.get('maintenance-update').onclick();x.fill();x.ui.language();assert.equal(x.elements.get('maintenance-confirm').open,false);assert.equal(x.elements.get('maintenance-account-password').value,'');
}

// No second request can be created while a submit is in flight. A logout also
// restores disabled form fields, so a new session can make its own request.
{
 let resolve,posts=0;const waiting=new Promise(done=>{resolve=done;});const state=fixture();const x=makeUI(async(p)=>p==='maintenance/status'?structuredClone(state):(posts++,waiting));await x.start();x.elements.get('maintenance-update').onclick();x.fill();const first=x.submit();const second=x.submit();await second;assert.equal(posts,1);assert.equal(x.elements.get('maintenance-account-password').value,'');x.ui.session(false,'signed-out');resolve({request_id:'late'});await first;await x.flush();assert.equal(x.elements.get('maintenance-account-password').disabled,false);assert.equal(x.elements.get('maintenance-confirm').open,false);assert.equal(x.elements.get('maintenance-update').disabled,true);
}

console.log('Maintenance UI: trust gates, confirmation identity, idempotency, job states, secret clearing, stale sessions and four-language coverage passed.');
