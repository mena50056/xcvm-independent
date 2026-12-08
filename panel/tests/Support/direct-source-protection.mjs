import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
const context={window:{}};
vm.runInNewContext(fs.readFileSync(new URL('../../src/Public/assets/admin/xcvm/direct-source-protection.js',import.meta.url),'utf8'),context);
const {normalize,inspect,bind}=context.window.DirectSourceProtection;
const plain=value=>JSON.parse(JSON.stringify(value));
assert.deepEqual(plain(normalize(false,true,'init')),{direct_source:true,direct_proxy:true});
assert.deepEqual(plain(normalize(false,true,'source')),{direct_source:false,direct_proxy:false});
assert.deepEqual(plain(normalize(true,false,'source')),{direct_source:true,direct_proxy:false});
assert.deepEqual(plain(normalize(false,true,'proxy')),{direct_source:true,direct_proxy:true});
assert.equal(inspect([],['1']).error,'direct_proxy_server_required');
assert.equal(inspect([{id:'2',parent:'source'}],['1','2']).valid,true);
for(const nodes of [[{id:'2',parent:'1'}],[{id:'9',parent:'source'}],[{id:'2',parent:'source'},{id:'2',parent:'source'}],[{id:true,parent:'source'}]])assert.equal(inspect(nodes,['1','2']).error,'direct_proxy_server_invalid');
function fixture({source=false,proxy=false,nodes=[],mainId=1}={}){
 const classes=new Set(),text={textContent:''},status={hidden:true,classList:{toggle:(key,on)=>on?classes.add(key):classes.delete(key),add:key=>classes.add(key),remove:key=>classes.delete(key)},querySelector:()=>text};
 const field=checked=>({checked,events:{},addEventListener(event,handler){this.events[event]=handler;},change(){this.events.change();}});
 const ds=field(source),dp=field(proxy),symlink=field(true),notices=[],moves=[],updates=[];let focused=0;
 const instance={nodes:[{id:'source',parent:'#'},...nodes],get_json(){return this.nodes;},get_node(id){return {id};},move_node(id,parent){moves.push([id,parent]);this.nodes.push({id,parent});return id;}};
 const treeElement={setAttribute(){},focus(){focused++;},scrollIntoView(){}};
 const elements={'#direct_source':ds,'#direct_proxy':dp,'#movie_symlink':symlink,'#direct-protection-status':status,'#server_tree':treeElement};
 const api=bind({form:{querySelector:selector=>elements[selector]||null},tree:()=>instance,serverIds:[1,2],mainId,update:()=>updates.push([ds.checked,dp.checked]),notify:message=>notices.push(message),messages:{required:'required',invalid:'invalid',selected:'selected {count}',mainSelected:'main selected',cacheFailed:'cache failed'}});
 return{api,ds,dp,symlink,instance,moves,notices,status,text,updates,focused:()=>focused};
}
let f=fixture({proxy:true});assert.equal(f.ds.checked,true);assert.equal(f.moves.length,0,'initializing stale DS0/DP1 must not choose a server');assert.equal(f.api.validate(),false);assert.equal(f.moves.length,0,'validation must not silently assign MAIN');assert.deepEqual(f.notices,['required']);assert.equal(f.focused(),1);
f=fixture();f.dp.checked=true;f.dp.change();assert.equal(f.ds.checked,true);assert.equal(f.symlink.checked,false);assert.deepEqual(f.moves,[['1','source']]);assert.equal(f.api.validate(),true);assert.equal(f.moves.length,1,'submission cannot repeat automatic selection');
f=fixture({source:true,proxy:true,nodes:[{id:'2',parent:'source'}]});assert.equal(f.api.validate(),true);assert.equal(f.moves.length,0,'a selected LB must not be replaced by MAIN');f.ds.checked=false;f.ds.change();assert.equal(f.dp.checked,false,'disabling Direct Link clears stale protection');assert.equal(f.status.hidden,true);f.ds.checked=true;f.ds.change();assert.equal(f.dp.checked,false,'enabling Direct Link later must not resurrect stale protection');
f=fixture({nodes:[{id:'2',parent:'1'}]});f.dp.checked=true;f.dp.change();assert.equal(f.moves.length,0,'an invalid nested selection must be corrected explicitly');assert.equal(f.api.validate(),false);assert.deepEqual(f.notices,['invalid']);
f=fixture({nodes:[{id:'invalid-node',parent:'source'}]});f.dp.checked=true;f.dp.change();assert.equal(f.moves.length,0,'malformed source nodes cannot trigger implicit MAIN replacement');assert.equal(f.api.validate(),false);
f=fixture({mainId:0});f.dp.checked=true;f.dp.change();assert.equal(f.moves.length,0);assert.equal(f.api.validate(),false,'no eligible MAIN cannot become an implicit relay');
assert.equal(f.api.handleResponse({data:{error:'direct_proxy_cache_failed'}}),true);assert.equal(f.text.textContent,'cache failed');assert.equal(f.status.hidden,false);assert.equal(f.api.handleResponse({data:{error:'unrelated'}}),false);
const base=new URL('../../src/Public/assets/admin/xcvm/direct-source-protection-i18n/',import.meta.url),english=JSON.parse(fs.readFileSync(new URL('en.json',base),'utf8'));
for(const lang of ['en','ar','fr','es']){const words=JSON.parse(fs.readFileSync(new URL(lang+'.json',base),'utf8'));assert.deepEqual(Object.keys(words).sort(),Object.keys(english).sort());for(const value of Object.values(words))assert.equal(typeof value,'string');}
assert.match(english.liveHelp,/MPEG-TS/);assert.match(english.liveHelp,/HLS.*unavailable/);
console.log('PASS: stale Direct Link/protection state, explicit-only relay assignment, preserved LBs, submit guards, cache errors and four-language scope');
