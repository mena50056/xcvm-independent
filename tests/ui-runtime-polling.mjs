import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import {fileURLToPath} from 'node:url';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
function section(filename, begin, end) {
    const source = fs.readFileSync(path.join(root,filename),'utf8');
    const start = source.indexOf(begin), finish = source.indexOf(end,start);
    assert(start >= 0 && finish > start,'Real application section not found');
    return source.slice(start + begin.length,finish);
}
const flush = async () => { for(let i=0;i<12;i++) await Promise.resolve(); };
function fixture() {
    let now=0, serial=0;
    const timers=new Map(), events=new Map();
    const document={hidden:false,querySelector:()=>null,addEventListener:(event,fn)=>on(event,fn)};
    const on=(event,fn)=>{ if(!events.has(event)) events.set(event,[]); events.get(event).push(fn); };
    const context={document,AbortController,Promise,console,
        setTimeout:(fn,delay)=>{const id=++serial;timers.set(id,{at:now+delay,fn});return id;},
        clearTimeout:id=>timers.delete(id),addEventListener:on};
    context.window=context;
    vm.createContext(context);
    return {context,document,events,
        emit:async(event,payload={})=>{for(const fn of events.get(event)||[])fn(payload);await flush();},
        tick:async ms=>{
            const target=now+ms;
            for(;;){const next=[...timers].filter(([,v])=>v.at<=target).sort((a,b)=>a[1].at-b[1].at)[0];if(!next)break;now=next[1].at;timers.delete(next[0]);next[1].fn();await flush();}
            now=target;await flush();
        },
        get timers(){return timers.size;}
    };
}

// Execute the shipped scheduler, not a second implementation of its behavior.
const dashboard=section('panel/src/Public/Views/admin/dashboard.php','// BEGIN dashboard serial poll:', '// END dashboard serial poll');
// The first marker line is an explanatory comment; retain the function below it.
const dashboardCode=dashboard.slice(dashboard.indexOf('\n')+1);
{
    const f=fixture(),requests=[];
    vm.runInContext(dashboardCode,f.context);
    f.context.xcDashboardPoll(signal=>new Promise((resolve,reject)=>{
        requests.push({resolve,reject,signal});signal.addEventListener('abort',()=>reject(new Error('aborted')));
    }),5000);
    await flush(); assert.equal(requests.length,1);
    await f.tick(12000);assert.equal(requests.length,1,'Slow request must not enqueue another');
    requests[0].resolve();await flush();
    await f.tick(4999);assert.equal(requests.length,1,'Interval must start at completion');
    await f.tick(1);assert.equal(requests.length,2);
    requests[1].reject(new Error('temporary outage'));await flush();await f.tick(5000);
    assert.equal(requests.length,3,'Transient failure must retry after the selected interval');
    f.document.hidden=true;await f.emit('visibilitychange');
    requests[2].resolve();await flush();await f.tick(60000);assert.equal(requests.length,3,'Hidden page must pause');
    f.document.hidden=false;await f.emit('visibilitychange');await f.tick(0);assert.equal(requests.length,4);
    await f.emit('visibilitychange');await f.tick(0);assert.equal(requests.length,4,'Visibility events must not overlap an active request');
    await f.emit('pagehide');assert(requests[3].signal.aborted,'Navigation must abort the owned read');
    await f.tick(60000);assert.equal(requests.length,4,'A completed navigation must stop polling');
    await f.emit('pageshow',{persisted:true});await f.tick(0);assert.equal(requests.length,5,'Back/forward restored page must resume');
    await f.tick(30000);assert(requests[4].signal.aborted,'A stalled request must be bounded');
    await f.tick(5000);assert.equal(requests.length,6,'Timed-out request must release its slot');
    await f.emit('pagehide');
}

const footerCode=section('panel/src/Public/Views/admin/footer.php','// BEGIN serial live tables','// END serial live tables')
    .replace(/<\?= json_encode\(AdminHelpers::getPageName\(\)\); \?>/,"'streams'");
{
    const f=fixture(),requests=[];let manualAborts=0,reloads=0,changedRows=0;
    let params={draw:1,start:20,length:10,search:{value:'fixture'},order:[{column:1,dir:'desc'}]};
    const settings={bDrawing:false,jqXHR:{readyState:1,abort:()=>manualAborts++}};
    let rows=[{id:7,name:'Original'}];
    const dt={settings:()=>[settings],ajax:{url:()=> './table?id=streams',params:()=>params,reload:(callback,reset)=>{assert.equal(reset,false,'Background reload must retain page');reloads++;}},
        rows:()=>({every:fn=>rows.forEach((row,index)=>fn.call({data:()=>row,index:()=>index}))}),
        row:index=>({data:value=>{if(value){rows[index]=value;changedRows++;}return rows[index];}})};
    const jq=()=>({on:(event,fn)=>{if(!f.events.has(event))f.events.set(event,[]);f.events.get(event).push(fn);}});
    jq.ajax=options=>{
        assert.equal(options.timeout,30000);assert.equal(options.data.start,20);assert.equal(options.data.search.value,'fixture');
        const item={doneFns:[],alwaysFns:[],aborted:false,done(fn){this.doneFns.push(fn);return this;},always(fn){this.alwaysFns.push(fn);return this;},
            abort(){this.aborted=true;this.alwaysFns.forEach(fn=>fn());},
            finish(value){this.doneFns.forEach(fn=>fn(value));this.alwaysFns.forEach(fn=>fn());},
            fail(){this.alwaysFns.forEach(fn=>fn());}};
        requests.push(item);return item;
    };
    Object.assign(f.context,{$:jq,pickTable:()=>dt});
    vm.runInContext(footerCode,f.context);
    await f.tick(10000);assert.equal(requests.length,0,'Initial or manual DataTables request must win');
    settings.jqXHR.readyState=4;await f.tick(5000);assert.equal(requests.length,1);
    await f.tick(20000);assert.equal(requests.length,1,'Soft refresh must stay single-flight');
    requests[0].finish({data:[{id:7,name:'Changed'}]});assert.equal(changedRows,1);assert.equal(reloads,0);
    await f.tick(4999);assert.equal(requests.length,1);await f.tick(1);assert.equal(requests.length,2);
    requests[1].fail();await f.tick(5000);assert.equal(requests.length,3,'Failed soft refresh must recover');
    await f.emit('preXhr.dt');assert(requests[2].aborted);assert.equal(manualAborts,0,'Never abort a manual DataTables request');
    settings.jqXHR.readyState=1;await f.tick(10000);assert.equal(requests.length,3);
    settings.jqXHR.readyState=4;await f.tick(5000);assert.equal(requests.length,4);
    params={...params,draw:2};requests[3].finish({data:[{id:7,name:'Stale'}]});assert.equal(changedRows,1,'Stale draw must not overwrite a newer search/page');
    f.document.hidden=true;await f.emit('visibilitychange');await f.tick(60000);assert.equal(requests.length,4);
    f.document.hidden=false;await f.emit('visibilitychange');await f.tick(0);assert.equal(requests.length,5);
    requests[4].finish({data:[{id:8,name:'New set'}]});assert.equal(reloads,1,'Changed row set requires count-preserving DataTables reload');
    await f.tick(5000);assert.equal(requests.length,6);
    await f.emit('pagehide');assert(requests[5].aborted);assert.equal(manualAborts,0);await f.tick(60000);assert.equal(requests.length,6);
    await f.emit('pageshow',{persisted:true});await f.tick(0);assert.equal(requests.length,7);
    await f.emit('pagehide');
}
console.log('PASS: real dashboard/table pollers serialize slow/error requests, pause hidden pages, release navigation, preserve manual draws and filters, and reject stale responses');
