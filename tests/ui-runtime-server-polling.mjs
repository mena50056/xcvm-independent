import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import {fileURLToPath} from 'node:url';
const root=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const source=fs.readFileSync(path.join(root,'panel/src/Public/Views/admin/server_view.php'),'utf8');
const fragment=name=>{
    const begin='// BEGIN '+name,end='// END '+name,start=source.indexOf(begin),finish=source.indexOf(end,start);
    assert(start>=0&&finish>start,'Real server-view section missing');return source.slice(start+begin.length,finish);
};
const code=['server read lifecycle','server metric request','server table polling'].map(fragment).join('\n');
const flush=async()=>{for(let i=0;i<16;i++)await Promise.resolve();};
async function fixture({navigation=true,tables=true,initialBusy=false}={}) {
    let now=0,id=0,modal=false;const timers=new Map(),events=new Map(),fetches=[],reloads=[],tableRequests=[],values=new Map(),diagnostics=[];
    const on=(name,fn)=>{if(!events.has(name))events.set(name,[]);events.get(name).push(fn);};
    const document={hidden:false,addEventListener:on,querySelector:()=>modal?{}:null};
    const xhr={headers:{'X-Requested-With':'XMLHttpRequest'}};const originalXhr=JSON.stringify(xhr);
    function tableRequest() {
        const request={readyState:1,callbacks:[],aborts:0,always(fn){this.callbacks.push(fn);return this;},
            finish(){this.readyState=4;this.callbacks.splice(0).forEach(fn=>fn());},
            fail(){this.finish();},abort(){this.aborts++;this.finish();}};
        tableRequests.push(request);return request;
    }
    const tableMap=new Map();
    if(tables)for(const selector of ['#datatable_connections','#datatable_streams']) {
        const settings={bDrawing:false,jqXHR:initialBusy?tableRequest():{readyState:4}};
        const table={settings:()=>[settings],ajax:{reload:(callback,reset)=>{
            assert.equal(reset,false,'Autonomous refresh must preserve table page');reloads.push(selector);settings.jqXHR=tableRequest();
        }}};
        tableMap.set(selector,{settings,table});
    }
    const jq=selector=>({DataTable:()=>tableMap.get(selector).table});jq.fn={dataTable:{isDataTable:selector=>tableMap.has(selector)}};
    const context={document,AbortController,Promise,Set,console,serverId:1,xhr,diagnosticsMeta:{},netspeed:1000,lang:{idle:'idle'},$:jq,
        num:value=>String(value||0),setText:(key,value)=>values.set(key,value),setBar:()=>{},
        ServerDiagnostics:{render:(data,meta)=>diagnostics.push({data,meta})},
        setTimeout:(fn,delay)=>{const current=++id;timers.set(current,{at:now+delay,fn});return current;},clearTimeout:current=>timers.delete(current),
        addEventListener:on,fetch:(url,options)=>new Promise((resolve,reject)=>{
            assert.equal(url,'./api?action=server_view&server_id=1');assert.equal(options.headers,xhr.headers,'Own options must retain headers');
            const request={signal:options.signal,resolve,reject};fetches.push(request);
            options.signal.addEventListener('abort',()=>reject(new Error('aborted')));
        })};
    context.window=context;if(navigation)context.navigation={addEventListener:(name,fn)=>on('navigation:'+name,fn)};
    vm.createContext(context);vm.runInContext(code,context);
    return {context,document,fetches,reloads,tableRequests,tableMap,values,diagnostics,
        modal:value=>{modal=value;},
        emit:async(name,event={})=>{for(const fn of events.get(name)||[])fn(event);await flush();},
        navigate:({sameDocument=false,downloadRequest=null}={})=>{
            const controller=new AbortController();const event={destination:{sameDocument},downloadRequest,signal:controller.signal,
                preventDefault:()=>assert.fail('Must not cancel navigation'),intercept:()=>assert.fail('Must not intercept navigation')};
            for(const fn of events.get('navigation:navigate')||[])fn(event);return controller;
        },
        success:async(request,data={open_connections:7,total_running_streams:3,online_users:4,offline_streams:1,watchdog:{cpu:3,total_mem_used_percent:20}})=>{
            request.resolve({ok:true,json:async()=>({result:true,data})});await flush();
        },
        tick:async ms=>{const target=now+ms;for(;;){const next=[...timers].filter(([,v])=>v.at<=target).sort((a,b)=>a[1].at-b[1].at)[0];if(!next)break;now=next[1].at;timers.delete(next[0]);next[1].fn();await flush();}now=target;await flush();},
        assertOwnership:()=>{assert.equal(JSON.stringify(xhr),originalXhr,'Shared action xhr options were mutated');assert(tableRequests.every(request=>request.aborts===0),'Never abort any DataTables request, including a manual one');},
        manual:selector=>{const request=tableRequest();tableMap.get(selector).settings.jqXHR=request;return request;}
    };
}
{
    const f=await fixture({tables:false});f.context.getStats(true);await flush();
    await f.tick(12000);assert.equal(f.fetches.length,1,'Slow metric request must not overlap');
    await f.success(f.fetches[0]);assert.equal(f.values.get('open_connections'),'7');
    await f.tick(4999);assert.equal(f.fetches.length,1);await f.tick(1);assert.equal(f.fetches.length,2,'Wait five seconds from completion');
    f.fetches[1].reject(new Error('MAIN unavailable'));await flush();assert.equal(f.values.get('open_connections'),'7');assert(f.diagnostics.at(-1).meta.error);
    await f.tick(5000);f.fetches[2].resolve({ok:false,json:async()=>({result:false})});await flush();assert.equal(f.values.get('open_connections'),'7');
    await f.tick(5000);f.fetches[3].resolve({ok:true,json:async()=>({result:false})});await flush();assert(f.diagnostics.at(-1).meta.error);
    await f.tick(5000);await f.tick(30000);assert(f.fetches[4].signal.aborted,'Metric request must have bounded timeout');
    await f.tick(5000);assert.equal(f.fetches.length,6);await f.emit('pagehide');f.assertOwnership();
}
{
    const f=await fixture({initialBusy:true});f.context.scheduleServerTables(5000);
    await f.tick(20000);assert.equal(f.reloads.length,0,'Both tables must wait for initial/manual reads');
    f.tableRequests[0].finish();await f.tick(10000);assert.equal(f.reloads.length,0,'One completed table must not release the other');
    f.tableRequests[1].finish();await f.tick(4999);assert.equal(f.reloads.length,0);await f.tick(1);assert.equal(f.reloads.length,2);
    f.tableRequests[2].finish();await f.tick(12000);assert.equal(f.reloads.length,2,'No reload until the last table settles');
    f.tableMap.get('#datatable_streams').settings.bDrawing=true; // DataTables retains this flag after HTTP/parse errors.
    f.tableRequests[3].fail();await f.tick(5000);assert.equal(f.reloads.length,4,'A settled errored table must retry despite a stale drawing flag');
    assert.equal(f.tableMap.get('#datatable_streams').settings.bDrawing,true,'Do not mutate DataTables drawing state to recover');
    f.tableRequests[4].finish();f.tableRequests[5].finish();const manual=f.manual('#datatable_streams');await f.tick(5000);assert.equal(f.reloads.length,4,'Manual busy table must block both background reloads');
    manual.finish();f.modal(true);await f.tick(5000);assert.equal(f.reloads.length,4,'Open controls must pause refresh');
    f.modal(false);await f.tick(5000);assert.equal(f.reloads.length,6);
    await f.emit('pagehide');f.assertOwnership();
}
for(const navigation of [true,false]) {
    const f=await fixture({navigation});f.context.getStats(true);f.context.scheduleServerTables(5000);await flush();await f.tick(5000);
    assert.equal(f.fetches.length,1);assert.equal(f.reloads.length,2);
    f.document.hidden=true;await f.emit('visibilitychange');await f.success(f.fetches[0]);f.tableRequests.forEach(request=>request.finish());
    await f.tick(45000);assert.equal(f.fetches.length,1);assert.equal(f.reloads.length,2,'Hidden page must pause both tables');
    f.document.hidden=false;await f.emit('visibilitychange');await f.tick(0);assert.equal(f.fetches.length,2);assert.equal(f.reloads.length,4);
    if(navigation) {
        f.navigate({sameDocument:true});f.navigate({downloadRequest:''});assert(!f.fetches[1].signal.aborted,'Same-document/download must not pause');
        const canceled=f.navigate();await flush();assert(f.fetches[1].signal.aborted);
        f.tableRequests.forEach(request=>request.finish());await f.tick(45000);assert.equal(f.fetches.length,2);assert.equal(f.reloads.length,4,'Pending cross-document navigation must not queue reads before pagehide');
        canceled.abort();await flush();await f.tick(5000);assert.equal(f.fetches.length,3);assert.equal(f.reloads.length,6);
        const older=f.navigate();older.abort();const latest=f.navigate();await flush();f.tableRequests.forEach(request=>request.finish());
        await f.tick(45000);assert.equal(f.fetches.length,3);assert.equal(f.reloads.length,6,'Stale cancellation must not resume');
        latest.abort();await flush();await f.tick(5000);assert.equal(f.fetches.length,4);assert.equal(f.reloads.length,8);
    }
    await f.emit('pagehide');const count=f.fetches.length,tableCount=f.reloads.length;f.tableRequests.forEach(request=>request.finish());
    await f.tick(45000);assert.equal(f.fetches.length,count);assert.equal(f.reloads.length,tableCount);
    await f.emit('pageshow',{persisted:true});await f.tick(5000);assert.equal(f.fetches.length,count+1);assert.equal(f.reloads.length,tableCount+2);
    f.assertOwnership();await f.emit('pagehide');
}
console.log('PASS: real server metrics/two tables serialize slow/error/manual reads, retain values/options, respect visibility/navigation/BFCache and never abort DataTables');
