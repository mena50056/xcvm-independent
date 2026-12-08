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

function fixture({sourceActive=false,source=false,proxyActive=false,proxy=false,nodes=[],serversActive=false,serverType='SET',mainId=1}={}){
 const field=(checked=false)=>({checked,disabled:false,value:'',hidden:false,events:{},addEventListener(type,handler){this.events[type]=handler;},dispatchEvent(event){this.events[event.type]?.(event);},change(){this.dispatchEvent(new Event('change'));},click(){this.dispatchEvent(new Event('click'));}});
 const ds=field(source),cDS=field(sourceActive),dp=field(proxy),cDP=field(proxyActive),cServers=field(serversActive),mode=field();mode.value=serverType;
 const summary={textContent:''},mainButton=field(),mainStatus={textContent:'',hidden:true};
 const moves=[],notices=[],focus=[];
 const instance={nodes:[{id:'source',parent:'#'},...nodes],get_json(){return this.nodes;},get_node(id){return ['1','2'].includes(String(id))?{id:String(id)}:null;},move_node(id,parent){moves.push([id,parent]);this.nodes=this.nodes.filter(node=>node.id!==id);this.nodes.push({id,parent});return id;}};
 const panel=id=>({setAttribute(){},focus(){focus.push(id);},scrollIntoView(){}});
 const elements={'#direct_source':ds,'#c_direct_source':cDS,'#direct_proxy':dp,'#c_direct_proxy':cDP,'#c_server_tree':cServers,'#server_type':mode,'#mass-protection-summary':summary,'#mass-protection-main':mainButton,'#mass-server-change-summary':mainStatus,'#movie-servers':panel('servers'),'#movie-selection':panel('selection')};
 const messages={massUnchanged:'unchanged',massEnableHelp:'enable',massDisableHelp:'disable',massMainAdded:'main added',massRequired:'required',invalid:'invalid',massMoviesOnly:'movies only',massSaveFailed:'save failed',massCacheFailed:'cache failed',massFollowupFailed:'followup failed'};
 const form={querySelector:selector=>elements[selector]||null};
 const api=bind({form,tree:()=>instance,mainId,serverIds:[1,2],messages,notify:message=>notices.push(message)});
 return{api,ds,cDS,dp,cDP,cServers,mode,summary,mainButton,mainStatus,instance,moves,notices,focus};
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
const wordsRoot=new URL('../../src/Public/assets/admin/xcvm/direct-source-protection-i18n/',import.meta.url);
const keys=Object.keys(JSON.parse(fs.readFileSync(new URL('en.json',wordsRoot),'utf8'))).sort();
for(const language of ['en','ar','fr','es'])assert.deepEqual(Object.keys(JSON.parse(fs.readFileSync(new URL(language+'.json',wordsRoot),'utf8'))).sort(),keys);
console.log('PASS: actual bulk protection activation, safe FormData, reversible intent, explicit additive MAIN, final-server submit gates and actionable errors');
