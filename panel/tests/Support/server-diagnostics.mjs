import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

// A small DOM seam runs the actual renderer. No browser, network, timer or
// copied formatting implementation is used by the CI fixture.
class Element {
    constructor(tag='div') { this.tagName=tag.toLowerCase();this.children=[];this.dataset={};this.style={};this.attributes={};this.className='';this.hidden=false;this.open=false;this._text='';this.replacements=0; }
    set textContent(value) { this._text=String(value);this.children=[]; }
    get textContent() { return this._text+this.children.map(child=>typeof child==='string'?child:child.textContent).join(''); }
    set innerHTML(_) { throw new Error('Renderer must not interpret remote text as HTML'); }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this._text='';this.children=children;this.replacements++; }
    setAttribute(key,value) { this.attributes[key]=String(value); }
    querySelectorAll(selector) {
        const matches=element=>{
            if (!(element instanceof Element)) return false;
            const tag=selector.match(/^[a-z]+/i)?.[0];if(tag&&element.tagName!==tag)return false;
            if(selector.includes('[open]')&&!element.open)return false;
            for(const match of selector.matchAll(/\[data-([a-z-]+)(?:="([^"]*)")?\]/g)){
                const key=match[1].replace(/-([a-z])/g,(_,letter)=>letter.toUpperCase());
                if(!(key in element.dataset)||(match[2]!==undefined&&element.dataset[key]!==match[2]))return false;
            }
            return true;
        };
        const found=[];const walk=parent=>{for(const child of parent.children){if(matches(child))found.push(child);if(child instanceof Element)walk(child);}};walk(this);return found;
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0]||null; }
}
const assetRoot=new URL('../../src/Public/assets/admin/xcvm/',import.meta.url);
const code=fs.readFileSync(new URL('server-diagnostics.js',assetRoot),'utf8');
const languages=['en','ar','fr','es'];
const locales=Object.fromEntries(languages.map(lang=>[lang,JSON.parse(fs.readFileSync(new URL('server-diagnostics-i18n/'+lang+'.json',assetRoot),'utf8'))]));
const keys=Object.keys(locales.en).sort();for(const lang of languages)assert.deepEqual(Object.keys(locales[lang]).sort(),keys,'All tenant languages expose the same diagnostics labels');
function fixture(lang='en') {
    let clock=1000000;const root=new Element(),payload=new Element('script');
    for(const name of ['system','cpu','memory','filesystems','disks','network','processes','services','library']){const section=new Element();section.dataset.sdSection=name;root.append(section);}
    for(const name of ['status','freshness','warning']){const section=new Element();section.dataset['sd'+name[0].toUpperCase()+name.slice(1)]='';root.append(section);}
    payload.textContent=JSON.stringify({lang,words:locales[lang]||locales.en,initial:{diagnostics:null,meta:{online:true}}});
    const document={getElementById:id=>id==='server-diagnostics'?root:id==='server-diagnostics-data'?payload:null,createElement:tag=>new Element(tag),createDocumentFragment:()=>new Element('#fragment')};
    const context={window:{},document,Node:Element,Date:class extends Date{static now(){return clock;}},fetch(){throw new Error('Diagnostics renderer must reuse the existing poll');},setTimeout(){throw new Error('Diagnostics renderer cannot create a second refresh loop');}};
    vm.runInNewContext(code,context);
    return {root,words:locales[lang]||locales.en,render:context.window.ServerDiagnostics.render,time:value=>clock=value,section:id=>root.querySelector('[data-sd-section="'+id+'"]')};
}
const data={schema:1,sampled_at:1000,system:{os_name:'<img src=x onerror=REMOTE_SENTINEL>',kernel:'fixture-kernel',architecture:'x86_64',cpu_model:'Fixture CPU',logical_cpus:24,uptime_seconds:90061},cpu:{total_percent:28.125,work_percent:25,user_percent:12.5,system_percent:7.8125,softirq_percent:4.6875,steal_percent:3.125,iowait_percent:6.25,idle_percent:65.625,load:[1.5,.75,.25],running:2,cores:[{id:0,percent:25},{id:1,percent:null}]},memory:{total_bytes:8*1024**3,used_bytes:2*1024**3,available_bytes:6*1024**3,cache_bytes:1024**3,swap_total_bytes:0,swap_used_bytes:0},filesystems:[{mount:'/',type:'ext4',total_bytes:1024**4,used_bytes:256*1024**3,available_bytes:768*1024**3,used_percent:25,inodes_used_percent:null}],disks:[{name:'sda1',read_bps:1024,write_bps:2048,read_iops:1,write_iops:2,await_ms:null,util_percent:1}],network:[{name:'eth0',state:'up',speed_mbps:1000,rx_bps:125000,tx_bps:250000,rx_errors:0,tx_errors:1,rx_drops:2,tx_drops:3}],processes:[{pid:123,name:'<svg onload=PROCESS_SENTINEL>',cpu_host_percent:10,cpu_core_percent:240,rss_bytes:4096}],processes_sampled_at:1000,services:[{id:'database',state:'active',substate:'running'},{id:'unknown-brand',state:'untrusted-state'}],services_sampled_at:1000};
const library={state:'running',phase:'preflight',operation:'sync',done:250,total:58000,created:900,updated:1000,refresh_minutes:15,preflight:{done:250,total:58000},counts:{live:7206,movie:49373,series:58,episode:1001}};
for(const lang of languages){
    const f=fixture(lang),w=f.words;
    assert.equal(f.root.dataset.status,'unavailable');assert(f.section('cpu').textContent.includes(w.unavailableHelp));assert(!f.section('cpu').textContent.includes('0%'),'Missing telemetry must not claim zero load');
    f.render(data,{online:true,status:1,server_epoch:1000,last_check_ago:1000,library});
    assert.equal(f.root.dataset.status,'fresh');
    assert(f.section('system').textContent.includes(data.system.os_name),'Remote system strings remain literal text');
    assert(f.section('processes').textContent.includes(data.processes[0].name),'Remote process names remain literal text');
    assert(f.section('cpu').textContent.includes(w.cpuSteal)&&f.section('cpu').textContent.includes(w.cpuIowait)&&f.section('cpu').textContent.includes(w.cpuWork),'CPU work, VM steal and IO wait stay distinguishable');
    assert(f.section('processes').textContent.includes(new Intl.NumberFormat(lang,{maximumFractionDigits:2}).format(240)+'%'),'Process one-core CPU can exceed 100% without being falsely clamped');
    assert(f.section('disks').textContent.includes('KiB/s')&&f.section('network').textContent.includes('Mbps'),'Storage and network rates retain distinct units');
    assert(f.section('memory').textContent.includes('GiB')&&f.section('filesystems').textContent.includes('TiB'),'Memory and capacity use binary byte units');
    assert(f.section('library').textContent.includes(w.phasePreflight)&&f.section('library').textContent.includes(w.libraryPreflight),'A bounded validation phase is visible independently of copied content');
    assert(f.section('services').textContent.includes(w.serviceOther)&&f.section('services').textContent.includes(w.unavailable),'Unknown services and states have safe generic labels');
    const coreDetails=f.section('cpu').querySelector('details[data-sd-persist]');coreDetails.open=true;const unchanged=f.section('cpu').replacements;
    f.render(data,{online:true,status:1,server_epoch:1000,last_check_ago:1000,library});
    assert.equal(f.section('cpu').replacements,unchanged,'Unchanged metrics do not rebuild the diagnostics DOM');
    f.render({...data,cpu:{...data.cpu,work_percent:26}},{online:true,status:1,server_epoch:1000,last_check_ago:1000,library});
    assert.equal(f.section('cpu').querySelector('details[data-sd-persist]').open,true,'An expanded per-core section survives a metric update');
    f.time(1040000);f.render(data,{online:true,status:1,last_check_ago:1000,library});assert.equal(f.root.dataset.status,'stale');
    f.render(undefined,{error:true});assert.equal(f.root.dataset.status,'error');assert(f.section('system').textContent.includes('Fixture CPU'),'Transport failure retains the last sample with a visible error state');
    f.render(undefined,{online:true,status:1,server_epoch:1040,last_check_ago:1040});assert.equal(f.root.dataset.status,'unavailable');assert(!f.section('library').textContent.includes(w.phasePreflight),'A missing MAIN snapshot clears the previous job instead of leaking it onto an older load balancer');
    f.render(data,{online:false,status:0,server_epoch:1000,last_check_ago:1000});assert.equal(f.root.dataset.status,'offline');
}
const fallback=fixture('unsupported');fallback.render(data,{online:true,server_epoch:1000,last_check_ago:1000});assert.equal(fallback.root.dataset.status,'fresh');
console.log('PASS: actual diagnostics renderer, four-language parity, unknown/stale/offline states, safe remote text, CPU semantics, byte units, DOM reuse and no extra polling');
