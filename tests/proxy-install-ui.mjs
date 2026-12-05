import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const root=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const template=path.join(root,'panel/src/Public/Views/admin/horus_proxy.php');
const html=fs.readFileSync(template,'utf8');
const source=fs.readFileSync(path.join(root,'panel/src/Public/assets/admin/horus/proxy.js'),'utf8');
const php=String.raw`$s=file_get_contents($argv[1]);$a=strpos($s,'$installWords=[');$b=strpos($s,'$it=',$a);if($a===false||$b===false)exit(1);$chunk=substr($s,$a,$b-$a);$sets=[];foreach(['en','ar','fr','es'] as $lang){$rUserInfo=['lang'=>$lang];eval($chunk);$sets[$lang]=$installWords;}echo json_encode($sets,JSON_THROW_ON_ERROR);`;
const phpPath=process.platform==='win32'?'/mnt/'+template[0].toLowerCase()+template.slice(2).replaceAll('\\','/'):template;
// Node may expose child stdin as a socket on Linux, which PHP cannot reopen
// through /dev/stdin. Pass the fixed extractor as argv; --exec avoids a shell
// interpreting PHP variables when Windows launches the WSL PHP runtime.
const dictionariesResult=spawnSync(process.platform==='win32'?'wsl.exe':'php',process.platform==='win32'?['-d','Ubuntu-24.04','-u','root','--exec','/usr/bin/php','-n','-r',php,phpPath]:['-n','-r',php,phpPath],{encoding:'utf8'});
assert.equal(dictionariesResult.status,0,dictionariesResult.stdout+dictionariesResult.stderr);
const dictionaries=JSON.parse(dictionariesResult.stdout);
for(const lang of ['en','ar','fr','es'])assert.deepEqual(Object.keys(dictionaries[lang]).sort(),Object.keys(dictionaries.en).sort(),lang);

// The secret form cannot become part of the profile/history serializer.
const profileStart=html.indexOf('<form id="hp-form">'),profileEnd=html.indexOf('</form>',profileStart);
assert.ok(profileStart>=0&&profileEnd>profileStart);
assert.doesNotMatch(html.slice(profileStart,profileEnd),/name="root_password"/);
assert.ok(html.indexOf('id="hp-install-password"')>profileEnd);

function makeUI({id=2,lang='en',onRequest}={}){
 let activeElement=null;
 class Element{
  constructor(tag='div',id=''){Object.assign(this,{tagName:tag.toUpperCase(),id,children:[],attributes:{},dataset:{},hidden:false,disabled:false,value:'',defaultValue:'',checked:false,open:false,listeners:{},isConnected:true,_text:'',options:[],type:'text',name:''});}
  set innerHTML(value){throw Error('Unsafe HTML insertion');}
  set textContent(value){this._text=String(value);this.children=[];}
  get textContent(){return this._text+this.children.map(child=>child.textContent).join('');}
  append(...children){this.children.push(...children);}
  replaceChildren(...children){this._text='';this.children=[...children];}
  setAttribute(name,value){this.attributes[name]=String(value);if(name==='open')this.open=true;}
  removeAttribute(name){delete this.attributes[name];if(name==='open')this.open=false;}
  addEventListener(name,handler){(this.listeners[name]??=[]).push(handler);}
  focus(){activeElement=this;}
  showModal(){assert.equal(this.open,false);this.open=true;}
  close(){this.open=false;}
  add(option){this.options.push(option);}
  get selectedOptions(){return this.options.filter(option=>option.selected);}
  querySelector(){return null;}
  reportValidity(){return this.id!=='hp-install-form'||(!!elements.get('hp-install-password').value&&elements.get('hp-install-fresh').checked&&Number(elements.get('hp-install-port').value)>0&&Number(elements.get('hp-install-port').value)<65536);}
  reset(){for(const element of this.elements||[]){element.value=element.defaultValue;element.checked=false;}}
 }
 const elements=new Map([...html.matchAll(/<([a-z][a-z0-9]*)\b[^>]*\bid="([^"]+)"/g)].map(match=>[match[2],new Element(match[1],match[2])]));
 const data={id,ar:lang==='ar',revision:'saved-revision',csrf:'session-csrf',parents:[{id:1,name:'MAIN'}],install_words:dictionaries[lang],profile:{name:'Test edge',server_ip:'192.0.2.20',parent_ids:[1],default_parent_id:1,http_ports:[80,8080],https_ports:[443,8443],hosts:[],upstream_cas:{},upstream_tls_names:{}}};
 elements.get('hp-data').textContent=JSON.stringify(data);
 const profile=elements.get('hp-form');
 profile.elements=['name','server_ip','parent_ids','default_parent_id','http_ports','https_ports'].map(name=>{const element=new Element('input');element.name=name;element.type=name==='default_parent_id'?'number':'text';return element;});
 for(const element of profile.elements)profile.elements[element.name]=element;
 profile.elements.namedItem=name=>profile.elements.find(element=>element.name===name);
 const parent=profile.elements.parent_ids;parent.multiple=true;parent.options=[{value:'1',selected:true}];
 const install=elements.get('hp-install-form');install.elements=['port','user','password','fingerprint','tls','fresh'].map(name=>elements.get('hp-install-'+name));
 for(const [name,value] of [['port','22'],['user','root'],['tls','later']])elements.get('hp-install-'+name).value=elements.get('hp-install-'+name).defaultValue=value;
 const requests=[],urls=[],timers=new Map(),listeners={};let timerId=0;
 const location={href:'https://panel.test/AZIPTV/proxy?id='+id,search:'?id='+id};
 const history={replaceState(_state,_title,url){urls.push(url);const next=new URL(url,location.href);location.href=next.href;location.search=next.search;}};
 const server={job:null};
 function review(){return {id:'a'.repeat(32),token:'review-token',state:'review',ssh_user:'root',plan:{profile_id:id,profile_revision:'saved-revision',ip:'192.0.2.20',name:'<img src=x onerror=alert(1)>',ssh_port:22,fingerprint:'b'.repeat(40),http_ports:[80,8080],https_ports:[443,8443],hosts:[{host:'edge.example.test',parent_id:1,certificate:'auto'}]},notes:['Reviewed test-only service impact']};}
 async function fetch(url,options={}){
  const parsed=new URL(url,location.href),action=parsed.searchParams.get('sub');
  const payload=options.body?(typeof options.body==='string'?JSON.parse(options.body):Object.fromEntries(options.body)):null;
  const request={action,method:options.method||'GET',payload:payload?structuredClone(payload):null,url};requests.push(request);
  let result;
  if(onRequest)result=await onRequest(request,server,review);
  if(result===undefined){
   if(action==='status')result={result:true,status:{state:'applied',last_sync:1796460000,desired_revision:'desired'}};
   else if(action==='save')result={result:true,id:2,revision:'new-revision'};
   else if(action==='install_prepare'){server.job=review();result={result:true,installation:server.job};}
   else if(action==='install_confirm'){server.job={...server.job,state:'queued',phase:'queued'};result={result:true,installation:server.job};}
   else if(action==='install_cancel'){server.job={...server.job,state:'cancelled'};result={result:true,installation:server.job};}
   else if(action==='install_status')result={result:true,installation:server.job};
   else throw Error('Unexpected fixture request '+action);
  }
  return {json:async()=>structuredClone(result)};
 }
 const document={hidden:false,getElementById:id=>{assert.ok(elements.has(id),id);return elements.get(id);},createElement:tag=>new Element(tag),querySelectorAll:()=>[],addEventListener:(name,handler)=>{listeners[name]=handler;}};
 const context={document,window:{addEventListener(){}},Option:class{constructor(text,value){this.text=text;this.value=String(value);}},URL,URLSearchParams,location,history,fetch,Date,console,setTimeout:(fn,delay)=>{const id=++timerId;timers.set(id,{fn,delay});return id;},clearTimeout:id=>timers.delete(id),setInterval:()=>1};
 Object.defineProperty(context,'localStorage',{get(){throw Error('Installation must not use local storage');}});Object.defineProperty(context,'sessionStorage',{get(){throw Error('Installation must not use session storage');}});
 vm.createContext(context);vm.runInContext(source,context);
 const flush=async()=>{for(let i=0;i<12;i++)await Promise.resolve();};
 return {elements,requests,urls,server,timers,data,flush,activeElement:()=>activeElement,words:dictionaries[lang],
  click:async name=>{await elements.get('hp-install-'+name).onclick?.();await flush();},
  fill:()=>{elements.get('hp-install-password').value='PRIVATE_FIXTURE_PASSWORD';elements.get('hp-install-fresh').checked=true;},
  prepare:async()=>{await install.listeners.submit[0]({preventDefault(){}});await flush();},
  reviewed:()=>{elements.get('hp-install-reviewed').checked=true;elements.get('hp-install-reviewed').listeners.change[0]();},
  dirty:()=>profile.listeners.input[0](),
  save:async()=>{await profile.listeners.submit[0]({preventDefault(){}});await flush();},
  domText:()=>[...elements.values()].map(element=>element.textContent+' '+element.value).join(' ')};
}

// Starting requires a saved, unchanged profile. New credentials never join the
// separate profile-save request even when a password input currently has text.
{
 const x=makeUI({id:0});await x.flush();assert.equal(x.elements.get('hp-install-open').disabled,true);await x.click('open');assert.equal(x.elements.get('hp-install-dialog').open,false);
 await x.save();assert.equal(x.elements.get('hp-install-open').disabled,false);x.fill();await x.save();
 assert.ok(x.requests.filter(request=>request.action==='save').every(request=>!JSON.stringify(request.payload).includes('PRIVATE_FIXTURE_PASSWORD')&&!JSON.stringify(request.payload).includes('root_password')));
 x.dirty();assert.equal(x.elements.get('hp-install-open').disabled,true);await x.click('open');assert.equal(x.elements.get('hp-install-dialog').open,false);
}

// A pending prepare clears the password immediately and cannot be double-posted.
// The returned review shows the captured SSH pin, every port and host safely.
{
 let resolve;const waiting=new Promise(done=>resolve=done);
 const x=makeUI({onRequest:async(request,server,review)=>{if(request.action==='install_prepare'){await waiting;server.job=review();return {result:true,installation:server.job};}}});await x.flush();await x.click('open');x.fill();
 const first=x.prepare();await x.flush();assert.equal(x.elements.get('hp-install-password').value,'');await x.prepare();assert.equal(x.requests.filter(request=>request.action==='install_prepare').length,1);
 resolve();await first;assert.equal(x.elements.get('hp-install-review').hidden,false);assert.match(x.elements.get('hp-install-plan').textContent,/8080/);assert.match(x.elements.get('hp-install-plan').textContent,/8443/);assert.match(x.elements.get('hp-install-plan').textContent,/edge\.example\.test/);assert.match(x.elements.get('hp-install-plan').textContent,RegExp('b'.repeat(40)));
 assert.equal(x.elements.get('hp-install-notes').textContent,'Reviewed test-only service impact');
 assert.equal(x.elements.get('hp-install-confirm').disabled,true);await x.click('confirm');assert.equal(x.requests.filter(request=>request.action==='install_confirm').length,0);
 x.reviewed();await x.click('confirm');assert.equal(x.requests.filter(request=>request.action==='install_confirm').length,1);assert.equal(x.elements.get('hp-install-state').textContent,x.words.queued);
 // Agent state is already applied in the fixture, but only job completion can
 // announce verified installation. It stays queued/running until that receipt.
 x.server.job={...x.server.job,state:'running',phase:'verifying'};await x.click('status');assert.equal(x.elements.get('hp-install-state').textContent,x.words.running);assert.notEqual(x.elements.get('hp-install-state').textContent,x.words.succeeded);
 x.server.job={...x.server.job,state:'succeeded',result:'proxy_ports_verified',phase:'finished'};await x.click('status');assert.equal(x.elements.get('hp-install-state').textContent,x.words.succeeded);
 assert.ok(x.urls.every(url=>!url.includes('PRIVATE_FIXTURE_PASSWORD')&&!url.includes('review-token')));assert.ok(!x.domText().includes('PRIVATE_FIXTURE_PASSWORD'));
}

// A lost confirm reply does not invite a second installation. Status reconciles
// the same task before a terminal result or another plan becomes actionable.
{
 const x=makeUI({onRequest:async(request,server)=>{if(request.action==='install_confirm'){server.job={...server.job,state:'queued',phase:'queued'};throw Error('transport lost');}}});await x.flush();await x.click('open');x.fill();await x.prepare();x.reviewed();await x.click('confirm');
 assert.equal(x.elements.get('hp-install-state').textContent,x.words.unknown);assert.equal(x.elements.get('hp-install-new').hidden,true);await x.click('confirm');assert.equal(x.requests.filter(request=>request.action==='install_confirm').length,1);
 await x.click('status');assert.equal(x.elements.get('hp-install-state').textContent,x.words.queued);assert.equal(x.elements.get('hp-install-new').hidden,true);
 x.server.job={...x.server.job,state:'attention',result:'proxy_installed_check_tls_firewall'};await x.click('status');assert.equal(x.elements.get('hp-install-state').textContent,x.words.attention);assert.equal(x.elements.get('hp-install-result').textContent,x.words.tlsFailed);
}

// Closing a review cancels its encrypted server-side credential plan; a failed
// prepare still clears the password and never puts it in an error or URL.
{
 const x=makeUI();await x.flush();await x.click('open');x.fill();await x.prepare();await x.click('close');assert.equal(x.elements.get('hp-install-dialog').open,false);assert.equal(x.requests.filter(request=>request.action==='install_cancel').length,1);assert.equal(x.elements.get('hp-install-password').value,'');
 const failed=makeUI({onRequest:async request=>request.action==='install_prepare'?{result:false,error:'INSTALL_PROFILE_CHANGED'}:undefined});await failed.flush();await failed.click('open');failed.fill();await failed.prepare();assert.equal(failed.elements.get('hp-install-password').value,'');assert.equal(failed.elements.get('hp-install-message').textContent,failed.words.profileChanged);assert.ok(!failed.domText().includes('PRIVATE_FIXTURE_PASSWORD'));
}

// V3 note codes select only explicit translated plan notes. Legacy text is
// retained only when no codes were supplied, never mixed into coded plans.
const planNoteCodes=['savedProfile','freshProxy','passwordSecret','sshFingerprint','partialFailure','publicTLS','localTLS'];
for(const lang of ['en','ar','fr','es']){
 for(const key of planNoteCodes){assert.equal(typeof dictionaries[lang][key],'string');assert.ok(dictionaries[lang][key].length>40,key);if(lang!=='en')assert.notEqual(dictionaries[lang][key],dictionaries.en[key]);}
 const notesUI=makeUI({lang,onRequest:async(request,server,review)=>{if(request.action==='install_prepare'){server.job={...review(),note_codes:[...planNoteCodes,'unknown','confirm','<img src=x onerror=alert(1)>'],notes:['DO_NOT_MIX_LEGACY_NOTES']};return {result:true,installation:server.job};}}});
 await notesUI.flush();await notesUI.click('open');notesUI.fill();await notesUI.prepare();
 assert.deepEqual(notesUI.elements.get('hp-install-notes').children.map(note=>note.textContent),planNoteCodes.map(code=>notesUI.words[code]));
 assert.doesNotMatch(notesUI.elements.get('hp-install-notes').textContent,/DO_NOT_MIX_LEGACY_NOTES|onerror|unknown/);
 const emptyCodes=makeUI({lang,onRequest:async(request,server,review)=>{if(request.action==='install_prepare'){server.job={...review(),note_codes:[]};return {result:true,installation:server.job};}}});
 await emptyCodes.flush();await emptyCodes.click('open');emptyCodes.fill();await emptyCodes.prepare();assert.equal(emptyCodes.elements.get('hp-install-notes').textContent,'Reviewed test-only service impact');
 const x=makeUI({lang});await x.flush();await x.click('open');x.fill();await x.prepare();x.reviewed();await x.click('confirm');assert.equal(x.elements.get('hp-install-state').textContent,x.words.queued);assert.equal(x.elements.get('hp-install-open').textContent,x.words.progress);
 x.server.job={...x.server.job,state:'succeeded',phase:'finished',result:'proxy_installed_disabled'};await x.click('status');assert.equal(x.elements.get('hp-install-result').textContent,x.words.installedDisabled);
 for(const [code,key] of [['INSTALL_ENABLE_FOR_PUBLIC_TLS','enableForTls'],['INSTALL_PUBLIC_TLS_PORT80','port80ForTls']]){const refused=makeUI({lang,onRequest:async request=>request.action==='install_prepare'?{result:false,error:code}:undefined});await refused.flush();await refused.click('open');refused.fill();await refused.prepare();assert.equal(refused.elements.get('hp-install-message').textContent,refused.words[key]);assert.equal(refused.elements.get('hp-install-password').value,'');}
}
console.log('Proxy SSH installation UI: separate secrets, saved profile, host/port review, no duplicate submits, authoritative task results, uncertain replies and translated plan notes in four languages passed.');
