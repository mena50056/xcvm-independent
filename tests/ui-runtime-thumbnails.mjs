import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import {fileURLToPath} from 'node:url';
const root=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const source=fs.readFileSync(path.join(root,'panel/src/Public/assets/admin/xcvm/thumbnail-queue.js'),'utf8');
const flush=async()=>{for(let i=0;i<8;i++)await Promise.resolve();};
function fixture({navigation=true,observers=true}={}) {
    const base='https://panel.invalid/TREND/streams',images=[],requests=[],events=new Map(),timers=new Map(),attemptMaps=[];let now=0,serial=0,mutation=null,intersection=null;
    const on=(name,fn)=>{if(!events.has(name))events.set(name,[]);events.get(name).push(fn);};
    const selector='img[data-panel-thumbnail-src]',placeholder='assets/xcvm/thumbnail-placeholder.svg';
    const current=()=>requests.filter(request=>!request.done&&!request.canceled);
    class Image {
        constructor(url,{marked=true,visible=true}={}) {
            this.nodeType=1;this.isConnected=true;this.listeners=new Map();this.visible=visible;
            this.attributes={src:placeholder};if(marked)this.attributes['data-panel-thumbnail-src']=url;
            this.currentSrc=new URL(placeholder,base).href;this.changes=[];images.push(this);
        }
        getAttribute(name){return this.attributes[name]??null;}
        setAttribute(name,value){if(name==='src')this.src=value;else this.attributes[name]=value;}
        matches(value){assert.equal(value,selector);return this.getAttribute('data-panel-thumbnail-src')!==null;}
        querySelectorAll(){return [];}
        getClientRects(){return this.visible?[this.getBoundingClientRect()]:[];}
        getBoundingClientRect(){return {top:20,left:20,bottom:52,right:64,width:44,height:32};}
        addEventListener(name,fn){if(!this.listeners.has(name))this.listeners.set(name,new Set());this.listeners.get(name).add(fn);}
        removeEventListener(name,fn){this.listeners.get(name)?.delete(fn);}
        get src(){return new URL(this.attributes.src,base).href;}
        set src(value){
            for(const request of requests)if(request.image===this&&!request.done&&!request.canceled)request.canceled=true;
            this.attributes.src=value;this.changes.push(value);
            if(value===placeholder){this.currentSrc=new URL(placeholder,base).href;return;}
            const request={image:this,url:new URL(value,base).href,done:false,canceled:false,loaded:[...(this.listeners.get('load')||[])],failed:[...(this.listeners.get('error')||[])]};
            requests.push(request);assert(current().length<=1,'Preview image requests must never overlap, even duplicate URLs');
        }
    }
    const document={hidden:false,baseURI:base,documentElement:{clientWidth:390,clientHeight:800},addEventListener:on,
        querySelectorAll:value=>{assert.equal(value,selector);return images.filter(image=>image.isConnected&&image.matches(selector));}};
    const context={document,URL,WeakMap,WeakSet,Promise,console,Map:class extends Map {constructor(){super();attemptMaps.push(this);}},innerWidth:390,innerHeight:800,location:{href:base},
        setTimeout:(fn,delay)=>{const id=++serial;timers.set(id,{at:now+delay,fn});return id;},clearTimeout:id=>timers.delete(id),addEventListener:on,
        jQuery:()=>({on:(name,fn)=>on(name,fn)})};
    context.window=context;
    if(navigation)context.navigation={addEventListener:(name,fn)=>on('navigation:'+name,fn)};
    if(observers){
        context.MutationObserver=class{constructor(fn){mutation=fn;}observe(){}};
        context.IntersectionObserver=class{constructor(fn){intersection=fn;}observe(){}unobserve(){}};
    }
    vm.createContext(context);vm.runInContext(source,context);
    return {context,document,images,requests,Image,current,attemptMaps,
        emit:async(name,event={})=>{for(const fn of events.get(name)||[])fn(event);await flush();},
        changed:(removedNodes=[])=>{if(mutation)mutation([{removedNodes}]);},
        intersect:()=>intersection?.([]),
        navigate:({sameDocument=false,downloadRequest=null}={})=>{
            const controller=new AbortController();for(const fn of events.get('navigation:navigate')||[])fn({destination:{sameDocument},downloadRequest,signal:controller.signal,
                intercept:()=>assert.fail('Must not intercept navigation'),preventDefault:()=>assert.fail('Must not prevent navigation')});return controller;
        },
        complete:(request,ok=true)=>{
            request.done=true;request.image.currentSrc=request.url;
            for(const fn of ok?request.loaded:request.failed)fn();
        },
        placeholderLoad:request=>{request.image.currentSrc=new URL(placeholder,base).href;request.loaded.forEach(fn=>fn());},
        tick:async ms=>{const target=now+ms;for(;;){const next=[...timers].filter(([,timer])=>timer.at<=target).sort((a,b)=>a[1].at-b[1].at)[0];if(!next)break;now=next[1].at;timers.delete(next[0]);next[1].fn();await flush();}now=target;await flush();}
    };
}
const thumb='resize?maxw=96&maxh=32&url='+encodeURIComponent('https://images.invalid/logo.png?x=1&y=2');
{
    const f=fixture();const first=new f.Image(thumb),duplicate=new f.Image(thumb),offscreen=new f.Image(thumb,{visible:false});
    const foreign=new f.Image(thumb,{marked:false});const rejected=new f.Image('https://outside.invalid/image.png');
    f.changed();await f.tick(0);assert.equal(f.requests.length,1);assert.equal(f.requests[0].url,new URL(thumb,f.document.baseURI).href,'Keep the authenticated resize URL unchanged');
    f.placeholderLoad(f.requests[0]);await f.tick(0);assert.equal(f.requests.length,1,'Queued placeholder load must not release the active preview');
    await f.tick(12000);assert.equal(f.requests.length,1,'Slow preview must serialize subsequent rows');
    f.complete(f.requests[0]);await f.tick(0);assert.equal(f.requests.length,2,'A duplicate URL on a new node still must obey the queue');assert.equal(f.requests[1].image,duplicate);
    f.complete(f.requests[1],false);await f.tick(0);assert.equal(f.requests.length,2,'Hidden columns/offscreen previews must wait');
    await f.tick(60000);assert.equal(f.requests.length,2,'An error must not retry the same image forever');
    offscreen.visible=true;f.intersect();await f.tick(0);assert.equal(f.requests.length,3);f.complete(f.requests[2]);await f.tick(0);
    assert.equal(foreign.changes.length,0,'Foreign/manual images must remain untouched');assert.equal(rejected.changes.length,0,'Do not turn arbitrary opt-in URLs into new network requests');
    const redraw=new f.Image(thumb);f.changed();await f.tick(0);assert.equal(f.requests.length,4);assert.equal(f.requests[3].image,redraw);
    redraw.isConnected=false;f.changed([redraw]);await f.tick(0);assert(f.requests[3].canceled,'Removed rows must release only their owned request');
    const afterRemoval=new f.Image(thumb);f.changed();await f.tick(0);assert.equal(f.requests[4].image,afterRemoval);
    f.complete(f.requests[3]);await f.tick(0);assert.equal(f.requests.length,5,'Stale removed-node load must not release a later request');
    await f.tick(30000);assert(f.requests[4].canceled,'Stalled preview must time out');await f.tick(60000);assert.equal(f.requests.length,5,'Timeout must not retry the same node');
    first.setAttribute('data-panel-thumbnail-src','../resize?url=not-the-current-panel');f.changed();await f.tick(0);assert.equal(f.requests.length,5,'Adjacent tenant/route URL must not be loaded');
}
for(const supported of [true,false]) {
    const f=fixture({navigation:supported,observers:supported});const a=new f.Image(thumb),b=new f.Image(thumb);
    if(supported)f.changed();else await f.emit('draw.dt.panelThumbnails');
    await f.tick(0);assert.equal(f.requests.length,1);
    if(supported){
        f.navigate({sameDocument:true});f.navigate({downloadRequest:''});assert(!f.requests[0].canceled);
        const cancel=f.navigate();await f.tick(45000);assert(f.requests[0].canceled);assert.equal(f.requests.length,1,'No previews while cross-document navigation is pending');
        cancel.abort();await flush();await f.tick(0);assert.equal(f.requests.length,2);
        const older=f.navigate();older.abort();const latest=f.navigate();await flush();await f.tick(45000);assert.equal(f.requests.length,2,'Superseded cancellation must not restart previews');
        latest.abort();await flush();await f.tick(0);assert.equal(f.requests.length,3);
    }
    f.document.hidden=true;await f.emit('visibilitychange');const count=f.requests.length;await f.tick(45000);assert.equal(f.requests.length,count);assert.equal(f.current().length,0);
    f.document.hidden=false;await f.emit('visibilitychange');await f.tick(0);assert.equal(f.requests.length,count+1);
    await f.emit('pagehide');await f.tick(45000);assert.equal(f.requests.length,count+1);assert.equal(f.current().length,0);
    await f.emit('pageshow',{persisted:true});await f.tick(0);assert.equal(f.requests.length,count+2);
    f.complete(f.requests.at(-1));await f.tick(0);assert.equal(f.requests.at(-1).image,b);f.complete(f.requests.at(-1));await f.tick(0);
    vm.runInContext(source,f.context);await f.tick(0);assert.equal(f.current().length,0,'Loading helper twice must not duplicate observers/requests');
    assert(a.changes.includes(thumb));
}
for(const page of ['streams','movies','series']) {
    const template=fs.readFileSync(path.join(root,'panel/src/Public/Views/admin',page+'.php'),'utf8');
    assert(template.includes('src="assets/xcvm/thumbnail-placeholder.svg" data-panel-thumbnail-src="resize?'));
    assert(template.includes('href="resize?maxw=512&maxh='),'Manual full-size link must remain intact');
}
{
    // Execute the real shared footer as well as the real image asset. Each live
    // table response changes uptime, replacing its eight image DOM nodes every
    // 5s interval + 4s transport wait. Slow failed sources return a valid but
    // uncached transparent PNG after 10s; later good images must still complete.
    const f=fixture({navigation:false});f.document.querySelector=()=>null;
    const urls=Array.from({length:8},(_,index)=>'resize?maxw=96&maxh=32&url='+encodeURIComponent('https://images.invalid/fair-'+(index+1)+'.png'));
    const absolute=urls.map(url=>new URL(url,f.document.baseURI).href);
    let rows=urls.map((url,index)=>({id:index+1,uptime:0})),rowImages=urls.map(url=>new f.Image(url)),cycles=0;
    const descriptor=Object.getOwnPropertyDescriptor(f.Image.prototype,'src');
    Object.defineProperty(f.Image.prototype,'src',{get:descriptor.get,set:function(value){
        descriptor.set.call(this,value);
        const request=f.requests.at(-1);
        if(!request||request.image!==this||request.done||request.canceled||value==='assets/xcvm/thumbnail-placeholder.svg')return;
        const number=absolute.indexOf(request.url)+1;
        const delay=number===1?0:[2,3,4,8].includes(number)?10000:number===5?4000:100;
        f.context.setTimeout(()=>{if(!request.canceled)f.complete(request,true);},delay);
    }});
    const settings={bDrawing:false,jqXHR:{readyState:4}};
    const dt={settings:()=>[settings],ajax:{url:()=> './table',params:()=>({draw:1,start:0,length:10}),reload:()=>assert.fail('Stable row IDs must use soft updates')},
        rows:()=>({every:fn=>rows.forEach((row,index)=>fn.call({data:()=>row,index:()=>index}))}),
        row:index=>({data:value=>{if(value){rows[index]=value;const old=rowImages[index];old.isConnected=false;rowImages[index]=new f.Image(urls[index]);f.changed([old]);}return rows[index];}})};
    const jq=()=>({on:()=>{}});
    jq.ajax=()=>{
        const request={doneFns:[],alwaysFns:[],done(fn){this.doneFns.push(fn);return this;},always(fn){this.alwaysFns.push(fn);return this;},abort:()=>assert.fail('No navigation or manual draw in this case')};
        f.context.setTimeout(()=>{cycles++;const response={data:rows.map(row=>({...row,uptime:cycles}))};request.doneFns.forEach(fn=>fn(response));request.alwaysFns.forEach(fn=>fn());},4000);
        return request;
    };
    f.context.$=jq;f.context.pickTable=()=>dt;
    const footer=fs.readFileSync(path.join(root,'panel/src/Public/Views/admin/footer.php'),'utf8');
    const start=footer.indexOf('// BEGIN serial live tables'),end=footer.indexOf('// END serial live tables',start);
    assert(start>=0&&end>start);
    const code=footer.slice(start,end).replace(/<\?= json_encode\(AdminHelpers::getPageName\(\)\); \?>/,"'streams'");
    vm.runInContext(code,f.context);f.changed();await f.tick(55000);
    assert.equal(cycles,6,'Exercise six actual footer refreshes rather than only a simulated image redraw');
    const started=new Set(f.requests.map(request=>absolute.indexOf(request.url)+1));
    assert.equal(started.size,8,'Repeated redraws must not starve later URL previews behind a slow fallback');
    assert.equal(f.requests[0].url,absolute[0]);assert.equal(f.requests[1].url,absolute[1],'Initially unattempted ties retain DOM order');
    for(const number of [5,6,7])assert(f.requests.some(request=>request.url===absolute[number-1]&&request.done&&!request.canceled),'Later good preview must complete despite repeated row replacement: '+number);
    assert(f.attemptMaps.every(map=>map.size<=256),'Fairness bookkeeping must remain bounded');
}
{
    const f=fixture();
    for(let index=0;index<300;index++)new f.Image('resize?maxw=96&url='+encodeURIComponent('https://images.invalid/bounded-'+index+'.png'));
    f.changed();await f.tick(0);
    for(let index=0;index<300;index++){
        f.complete(f.requests[index]);await f.tick(0);
        assert(f.attemptMaps.every(map=>map.size<=256),'Attempt metadata must not grow with the full catalog');
    }
    assert.equal(f.requests.length,300);assert.equal(f.current().length,0,'All nodes still receive a serialized attempt after old attempt metadata is evicted');
}
{
    const template=fs.readFileSync(path.join(root,'panel/src/Public/Views/admin/streams.php'),'utf8');
    const start=template.indexOf('// BEGIN failures modal lazy init'),end=template.indexOf('// END failures modal lazy init',start);
    assert(start>=0&&end>start,'Actual lazy failures-modal section missing');
    const code=template.slice(start,end);let initialized=0,shown=0,click=null,configuration=null;const requests=[];
    const request=()=>{const data={};configuration.ajax.data(data);requests.push(data);};
    const jq=selector=>({
        on:(event,filter,fn)=>{assert.equal(selector,'#streams-table tbody');assert.equal(filter,'.js-fails');click=fn;},
        DataTable:options=>{assert.equal(selector,'#failures-table');initialized++;configuration=options;request();return {ajax:{reload:request}};}
    });
    const context={jQuery:jq,document:{getElementById:id=>({id})},bootstrap:{Modal:{getOrCreateInstance:node=>{assert.equal(node.id,'failuresModal');return {show:()=>shown++};}}},
        failsStream:null,failsServer:null,esc:value=>String(value),failureBadge:value=>String(value),encodeURIComponent};
    vm.createContext(context);vm.runInContext(code,context);
    assert.equal(initialized,0);assert.equal(requests.length,0,'Hidden failures table must not fetch at listing startup');
    click.call({getAttribute:name=>name==='data-id'?'53':'1'});
    assert.equal(initialized,1);assert.equal(requests.length,1,'First open must use exactly one initial DataTables request');assert.equal(shown,1);
    assert.deepEqual(requests[0],{id:'failures_modal',stream_id:'53',server_id:'1'});
    click.call({getAttribute:name=>name==='data-id'?'99':'2'});
    assert.equal(initialized,1);assert.equal(requests.length,2,'Later opens must reload the same table once');assert.equal(shown,2);
    assert.deepEqual(requests[1],{id:'failures_modal',stream_id:'99',server_id:'2'});
    assert.equal(configuration.serverSide,true);assert.equal(configuration.paging,false);assert.equal(configuration.columns.length,4);
    context.failsTable.ajax.reload();assert.equal(requests.length,3,'Existing manual clear action can still reload the initialized table');
}
console.log('PASS: real opt-in image queue stays bounded/fair through six actual footer redraws and slow fallbacks; navigation/manual images and lazy failures modal remain intact');
