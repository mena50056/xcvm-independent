import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import {fileURLToPath} from 'node:url';

const root=path.dirname(fileURLToPath(import.meta.url));
const source=fs.readFileSync(path.join(root,'public/assets/usage-guide.js'),'utf8');
for(const app of ['control','manager/public'])for(const lang of ['en','ar','fr','es']){
 const words=JSON.parse(fs.readFileSync(path.join(root,app,'i18n',lang+'.json'),'utf8'));
 for(const key of ['title','close','search','contents','empty','loading','failed','missing'])assert.equal(typeof words['guide_'+key],'string',`${app}/${lang}/${key}`);
}
function fixture(api){
 let active=null,topic='client:main';const events={};
 class Element{
  constructor(tag){this.tagName=tag;this.children=[];this.attrs={};this.listeners={};this.value='';this.open=false;this.hidden=false;this.style={};this.isConnected=true;this._text='';}
  set innerHTML(value){throw Error('Unsafe HTML insertion');}
  set textContent(value){this._text=String(value);this.children=[];}
  get textContent(){return this._text+this.children.map(n=>n.textContent).join('');}
  append(...nodes){this.children.push(...nodes);}
  replaceChildren(...nodes){this._text='';this.children=[...nodes];}
  setAttribute(name,value){this.attrs[name]=String(value);}
  addEventListener(name,fn){(this.listeners[name]??=[]).push(fn);}
  focus(){active=this;}
  showModal(){assert.equal(this.open,false);this.open=true;}
  close(){this.open=false;for(const fn of this.listeners.close||[])fn();}
 }
 const body=new Element('body'),button=new Element('button');body.style.overflow='auto';active=button;
 const document={body,createElement:tag=>new Element(tag),get activeElement(){return active;}};
 const context={document,window:{addEventListener:(name,fn)=>{events[name]=fn;}}};vm.createContext(context);vm.runInContext(source,context);
 const ui=context.window.PanelUsageGuide({api,t:key=>key,context:()=>topic,button}),dialog=body.children[0],top=dialog.children[0],status=dialog.children[1],main=dialog.children[2],sidebar=main.children[0],content=main.children[1],search=sidebar.children[0],nav=sidebar.children[1];
 return {ui,button,dialog,top,status,content,search,nav,body,events,setTopic:value=>{topic=value;},active:()=>active};
}
const pages=[{id:'client:home',title_ar:'Home',summary:'Summary',related:['client:main']},{id:'client:main',title_ar:'MAIN',summary:'<img src=x onerror=alert(1)>',steps:['Connect MAIN'],fields:[{name:'IP',description:'Server IP'},{name:'Port',description:'Backend listener'}],related:['manager:security','client:home']}];
let calls=0;const f=fixture(async path=>{assert.equal(path,'guide');calls++;return {pages};});
await f.ui.open();assert.equal(calls,0,'Hidden logged-out reader performs no request');f.ui.session(true);await f.ui.open();assert.equal(calls,1);assert.equal(f.dialog.open,true);assert.equal(f.body.style.overflow,'hidden');assert.match(f.content.textContent,/MAIN/);assert.match(f.content.textContent,/<img src=x/,'Untrusted text stays text');assert.equal(f.nav.children.length,2);
f.search.value='server ip';f.search.listeners.input[0]();assert.match(f.content.textContent,/Server IP/);assert(!f.content.textContent.includes('Backend listener'),'Field search narrows long settings articles');
f.search.value='not found';f.search.listeners.input[0]();assert.equal(f.nav.children.length,1);assert.equal(f.nav.children[0].tagName,'p');f.search.value='';f.search.listeners.input[0]();f.nav.children[0].onclick();assert.match(f.content.textContent,/Home/);
f.setTopic('client:main');f.events.hashchange();assert.match(f.content.textContent,/Connect MAIN/);assert(!f.content.textContent.includes('manager:security'),'Missing related topics cannot escape the permitted payload');f.top.children[1].onclick();assert.equal(f.dialog.open,false);assert.equal(f.active(),f.button);assert.equal(f.body.style.overflow,'auto');assert.equal(f.content.textContent,'');await f.ui.open();assert.equal(calls,2,'Every open reads current documentation');f.ui.session(false);assert.equal(f.dialog.open,false);assert.equal(f.button.hidden,true);assert.equal(f.content.textContent,'');
let resolve;const pending=fixture(()=>new Promise(r=>{resolve=r;}));pending.ui.session(true);const work=pending.ui.open();pending.ui.session(false);resolve({pages});await work;assert.equal(pending.content.textContent,'','Logout discards an in-flight response');assert.equal(pending.dialog.open,false);
f.ui.session(true);f.setTopic('client:not-permitted');await f.ui.open();assert.equal(f.content.textContent,'');assert.equal(f.status.textContent,'guide_missing');f.ui.session(false);
const failed=fixture(async()=>{throw Error('network detail');});failed.ui.session(true);await failed.ui.open();assert.equal(failed.status.textContent,'guide_failed');assert(!failed.status.textContent.includes('network detail'));
console.log('PASS usage guide contextual navigation, filtering, session expiry, stale responses, text safety and four-language labels');
