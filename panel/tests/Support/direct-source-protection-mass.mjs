import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const context={window:{},Event};
for(const asset of ['direct-source-protection.js','direct-source-protection-mass.js'])vm.runInNewContext(fs.readFileSync(new URL('../../src/Public/assets/admin/xcvm/'+asset,import.meta.url),'utf8'),context);
const {normalizeIntent,bind}=context.window.DirectSourceProtectionMass;
const plain=value=>JSON.parse(JSON.stringify(value));
assert.deepEqual(plain(normalizeIntent({sourceActive:false,source:false,proxyActive:true,proxy:true},'proxy')),{sourceActive:true,source:true,proxyActive:true,proxy:true});
assert.deepEqual(plain(normalizeIntent({sourceActive:true,source:false,proxyActive:true,proxy:true},'source')),{sourceActive:true,source:false,proxyActive:true,proxy:false});
assert.deepEqual(plain(normalizeIntent({sourceActive:false,source:true,proxyActive:false,proxy:true},'init')),{sourceActive:false,source:true,proxyActive:false,proxy:true},'inactive stored control values never activate a bulk change');

function fixture({sourceActive=false,source=false,proxyActive=false,proxy=false,nodes=[],serversActive=false,serverType='SET',mainId=1,live=false,onDemand=[]}={}){
 const field=(checked=false)=>({checked,disabled:false,value:'',hidden:false,events:{},addEventListener(type,handler){this.events[type]=handler;},dispatchEvent(event){this.events[event.type]?.(event);},change(){this.dispatchEvent(new Event('change'));},click(){this.dispatchEvent(new Event('click'));}});
 const ds=field(source),cDS=field(sourceActive),dp=field(proxy),cDP=field(proxyActive),cServers=field(serversActive),mode=field();mode.value=serverType;
 const summary={textContent:''},mainButton=field(),mainStatus={textContent:'',hidden:true},mainIntent=field(),od=field(),treeElement=field();mainIntent.disabled=true;od.value=onDemand;
 const moves=[],notices=[],focus=[],updates={programmatic:false};
 const jqEvent=(element,event)=>{for(const listener of element.jqEvents?.[event]||[])listener();};
 context.window.jQuery=element=>({on(events,listener){element.jqEvents??={};for(const event of events.split(' '))(element.jqEvents[event]??=[]).push(listener);return this;},trigger(event){jqEvent(element,event);return this;}});
 const instance={nodes:[{id:'source',parent:'#'},...nodes],get_json(){return this.nodes;},get_node(id){return this.nodes.find(node=>node.id===String(id))||(['1','2'].includes(String(id))?{id:String(id),parent:'offline'}:null);},move_node(id,parent){moves.push([id,parent]);this.nodes=this.nodes.filter(node=>node.id!==id);this.nodes.push({id,parent});jqEvent(treeElement,'move_node.jstree');return id;}};
 const panel=id=>({setAttribute(){},focus(){focus.push(id);},scrollIntoView(){}});
 const elements={'#direct_source':ds,'#c_direct_source':cDS,'#direct_proxy':dp,'#c_direct_proxy':cDP,'#c_server_tree':cServers,'#server_type':mode,'#mass-protection-summary':summary,'#mass-protection-main':mainButton,'#mass-server-change-summary':mainStatus,'#movie-servers':panel('servers'),'#movie-selection':panel('selection'),'#movie-details':panel('details'),'#load-balancing':panel('live servers'),'#stream-selection':panel('live selection'),'#stream-details':panel('live details'),'#on_demand':od,'#server_tree':treeElement,'input[name="direct_proxy_add_main_only"]':live?mainIntent:null};
 const messages={massUnchanged:'unchanged',massEnableHelp:live?'live enable MPEG-TS':'enable',massDisableHelp:'disable',massMainAdded:'main added',massRequired:'required',invalid:'invalid',massMoviesOnly:'movies only',massStreamsOnly:'channels only',massDriverDirect:'driver direct',massDriverLlod:'driver llod',massDriverMain:'driver main',massSaveFailed:'save failed',massCacheFailed:'cache failed',massFollowupFailed:'followup failed'};
 const form={querySelector:selector=>elements[selector]||null};
 const config={form,tree:()=>instance,mainId,serverIds:[1,2],messages,notify:message=>notices.push(message)};
 if(live)Object.assign(config,{tabs:{servers:'#load-balancing',selection:'#stream-selection',details:'#stream-details'},mainIntentField:'direct_proxy_add_main_only',manualServerFields:['#on_demand'],canPreserveMainIntent:()=>od.value.length===0,serverFieldsUpdating:()=>updates.programmatic});
 const api=bind(config);
 return{api,ds,cDS,dp,cDP,cServers,mode,summary,mainButton,mainStatus,mainIntent,od,treeElement,jqEvent,instance,moves,notices,focus,updates};
}
function enable(f){f.cDP.checked=true;f.cDP.change();f.dp.checked=true;f.dp.change();}
function payload(f){const data=new FormData();data.set('other','preserved');data.set('direct_source','stale');data.set('c_direct_source','stale');data.set('direct_proxy','stale');data.set('c_direct_proxy','stale');return f.api.prepare(data);}

let f=fixture({source:true,proxy:true});
let data=payload(f);
assert.equal(data.has('direct_source'),false);assert.equal(data.has('direct_proxy'),false);assert.equal(data.has('c_direct_source'),false);assert.equal(data.has('c_direct_proxy'),false);assert.equal(data.get('other'),'preserved');
assert.equal(f.summary.textContent,'unchanged');assert.equal(f.mainButton.hidden,true);assert.equal(f.moves.length,0);assert.equal(f.api.validate(),true);

f=fixture({nodes:[{id:'2',parent:'source'}]});enable(f);
assert.equal(f.cDS.checked,true);assert.equal(f.ds.checked,true);assert.equal(f.cServers.checked,false);assert.equal(f.moves.length,0,'enabling bulk protection must not silently change relay assignments');
data=payload(f);assert.deepEqual([...data.entries()],[['other','preserved'],['c_direct_source','1'],['direct_source','1'],['c_direct_proxy','1'],['direct_proxy','1']]);
assert.equal(f.api.validate(),true);assert.equal(f.moves.length,0,'validation must leave each movie saved relays for backend final-set checks');
f.mainButton.click();assert.deepEqual(f.moves,[['1','source']]);assert.equal(f.cServers.checked,true);assert.equal(f.mode.value,'ADD');assert.equal(f.mode.disabled,false);assert.equal(f.mainStatus.textContent,'main added');assert.equal(f.mainStatus.hidden,false);
assert.deepEqual(f.instance.nodes.filter(node=>node.parent==='source').map(node=>node.id),['2','1'],'the explicit MAIN button adds to the selected LB rather than replacing it');
f.mainButton.click();assert.equal(f.moves.length,1,'repeating explicit MAIN does not move or duplicate an already selected MAIN');
f.mode.change();assert.equal(f.mainStatus.hidden,true,'changing the server operation clears a stale MAIN-added notice');

f=fixture();enable(f);f.cDP.checked=false;f.cDP.change();data=payload(f);
assert.equal(f.cDS.checked,false);assert.equal(f.ds.checked,false);assert.equal(data.has('c_direct_source'),false);assert.equal(data.has('c_direct_proxy'),false,'deactivating bulk protection restores the original inactive Direct Link intent');
f=fixture({sourceActive:true,source:true});enable(f);f.dp.checked=false;f.dp.change();data=payload(f);
assert.equal(data.get('c_direct_source'),'1');assert.equal(data.get('direct_source'),'1');assert.equal(data.get('c_direct_proxy'),'1');assert.equal(data.has('direct_proxy'),false,'turning protection off preserves an independent active Direct Link edit');
f=fixture();enable(f);f.ds.checked=false;f.ds.change();data=payload(f);
assert.equal(data.get('c_direct_source'),'1');assert.equal(data.has('direct_source'),false);assert.equal(data.get('c_direct_proxy'),'1');assert.equal(data.has('direct_proxy'),false,'Direct Link off explicitly clears stale bulk protection');

f=fixture({proxyActive:true,proxy:true,serversActive:true});
assert.equal(f.api.validate(),false);assert.deepEqual(f.notices,['required']);assert.equal(f.moves.length,0);assert.deepEqual(f.focus,['servers']);
f.mode.value='ADD';assert.equal(f.api.validate(),true,'empty ADD may preserve already assigned relays and must be checked per movie by the backend');
f.mode.value='DEL';assert.equal(f.api.validate(),true,'DEL must be validated against every saved final assignment on the backend');
f=fixture({proxyActive:true,proxy:true,serversActive:true,nodes:[{id:'2',parent:'1'}]});
assert.equal(f.api.validate(),false);assert.deepEqual(f.notices,['invalid']);assert.equal(f.moves.length,0);
f=fixture({mainId:0});enable(f);assert.equal(f.mainButton.hidden,true);f.mainButton.click();assert.equal(f.cServers.checked,false);assert.equal(f.moves.length,0,'no eligible MAIN means no implicit server operation');

for(const [error,message] of Object.entries({direct_proxy_server_required:'required',direct_proxy_server_invalid:'invalid',direct_proxy_movies_only:'movies only',direct_proxy_save_failed:'save failed',direct_proxy_cache_failed:'cache failed',direct_proxy_followup_failed:'followup failed'})){
 f=fixture();assert.equal(f.api.handleResponse({data:{error}}),true);assert.deepEqual(f.notices,[message]);
}
assert.equal(f.api.handleResponse({data:{error:'unrelated'}}),false);

// Live pages use the same binder with their real tab names and an opt-in
// MAIN-only intent marker, leaving movie payloads and defaults untouched.
f=fixture({live:true});enable(f);
assert.equal(f.summary.textContent,'live enable MPEG-TS');assert.equal(f.moves.length,0);
f.mainButton.click();assert.equal(f.mode.value,'ADD');assert.equal(f.mainIntent.disabled,false);assert.equal(f.mainIntent.value,'1');assert.deepEqual(f.focus,['live servers']);
data=payload(f);assert.equal(data.get('direct_proxy_add_main_only'),'1');
data.append('on_demand[]','2');data=f.api.prepare(data);assert.deepEqual(data.getAll('on_demand[]'),['2'],'preparing policy fields preserves unrelated On Demand form values');
f.jqEvent(f.mode,'change.select2');assert.equal(f.mainIntent.disabled,false,'programmatic Select2 redraw does not cancel explicit MAIN-only intent');
f.updates.programmatic=true;f.od.change();f.jqEvent(f.od,'select2:clear');f.updates.programmatic=false;assert.equal(f.mainIntent.disabled,false,'programmatic On Demand option rebuilding preserves an explicit MAIN-only intent');
f.dp.checked=false;f.dp.change();assert.equal(payload(f).get('direct_proxy_add_main_only'),'1','disabling protection does not cancel a separately requested MAIN ADD');
for(const manual of ['nativeOD','select2OD','mode','activation','tree']){
 f=fixture({live:true});enable(f);f.mainButton.click();
 if(manual==='nativeOD')f.od.change();
 if(manual==='select2OD')f.jqEvent(f.od,'select2:select');
 if(manual==='mode')f.mode.change();
 if(manual==='activation')f.cServers.change();
 if(manual==='tree')f.jqEvent(f.treeElement,'move_node.jstree');
 assert.equal(f.mainIntent.disabled,true,manual+' clears MAIN-only preservation after a manual server change');assert.equal(f.mainStatus.hidden,true);assert.equal(payload(f).has('direct_proxy_add_main_only'),false);
}
f=fixture({live:true,onDemand:['1']});enable(f);f.mainButton.click();assert.equal(f.mainIntent.disabled,true);assert.equal(payload(f).has('direct_proxy_add_main_only'),false,'selected On Demand values require ordinary ADD semantics');
f=fixture({live:true,nodes:[{id:'2',parent:'source'}]});enable(f);f.mainButton.click();assert.equal(payload(f).has('direct_proxy_add_main_only'),false,'a manually selected LB prevents a MAIN-only preservation marker');assert.deepEqual(f.instance.nodes.filter(node=>node.parent==='source').map(node=>node.id),['2','1']);
f=fixture({live:true});enable(f);f.mainButton.click();f.instance.nodes.push({id:'2',parent:'source'});assert.equal(payload(f).has('direct_proxy_add_main_only'),false,'prepare rechecks the actual tree rather than trusting a stale hidden marker');
f=fixture({live:true,proxyActive:true,proxy:true,serversActive:true});assert.equal(f.api.validate(),false);assert.deepEqual(f.focus,['live servers']);
for(const [error,tab] of [['direct_proxy_streams_only','live selection'],['source_driver_no_direct','live details'],['source_driver_no_llod2','live servers'],['source_driver_main_only','live servers']]){
 f=fixture({live:true});assert.equal(f.api.handleResponse({data:{error}}),true);assert.deepEqual(f.focus,[tab]);
}
f=fixture();enable(f);f.mainButton.click();assert.equal(payload(f).has('direct_proxy_add_main_only'),false,'the movie page never opts into the live-only preservation marker');
const wordsRoot=new URL('../../src/Public/assets/admin/xcvm/direct-source-protection-i18n/',import.meta.url);
const keys=Object.keys(JSON.parse(fs.readFileSync(new URL('en.json',wordsRoot),'utf8'))).sort();
for(const language of ['en','ar','fr','es'])assert.deepEqual(Object.keys(JSON.parse(fs.readFileSync(new URL(language+'.json',wordsRoot),'utf8'))).sort(),keys);
console.log('PASS: actual movie/live bulk protection, configurable tabs, safe FormData, reversible intent, MAIN-only attribute preservation, explicit server changes and actionable errors');
