/** Actual template + browser + asset integration. PLAYWRIGHT_MODULE may point at an existing installation. */
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFileSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import {fileURLToPath, pathToFileURL} from 'node:url';
import path from 'node:path';
const root=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const modulePath=process.env.PLAYWRIGHT_MODULE||path.join(root,'private/browser-check/node_modules/playwright/index.mjs');
const {chromium}=await import(pathToFileURL(modulePath));
function render(language){const file=path.join(root,'tests/activation-server-render.php');const linux=process.platform==='win32'?'/mnt/'+file[0].toLowerCase()+file.slice(2).replaceAll('\\','/'):file;const result=spawnSync(process.platform==='win32'?'wsl.exe':'php',process.platform==='win32'?['-d','Ubuntu-24.04','--exec','php',linux,language]:[file,language],{encoding:'utf8'});assert.equal(result.status,0,result.stderr);return result.stdout;}
const pages=Object.fromEntries(['en','ar','fr','es'].map(language=>[language,render(language)]));
let nodes=[],requests=[],jobs=0,installations=[];
const options=JSON.parse(pages.en.match(/id="activation-bootstrap">([\s\S]*?)<\/script>/)[1]).data.options;
const server=createServer(async(req,res)=>{
 const url=new URL(req.url,'http://localhost');
 if(url.pathname.startsWith('/assets/xcvm/')){const name=path.basename(url.pathname);if(!['activation-servers.js','activation-servers.css'].includes(name)){res.writeHead(404).end();return;}res.setHeader('Content-Type',name.endsWith('.js')?'application/javascript':'text/css');res.end(readFileSync(path.join(root,'panel/src/Public/assets/admin/xcvm',name)));return;}
 if(url.pathname==='/api'){
  let body='';for await(const chunk of req)body+=chunk;const params=req.method==='GET'?url.searchParams:new URLSearchParams(body),sub=params.get('sub');requests.push({sub,method:req.method,data:Object.fromEntries(params)});let answer={result:true};
  if(sub==='list')answer={...answer,nodes,options,installations};
  else if(sub==='save'){const profile=JSON.parse(params.get('profile'));const node={...profile,id:Number(params.get('id'))||1,revision:'b'.repeat(64),generation:1,install_mode:profile.server_id?'existing':'fresh',target_role:profile.server_id===1?'main':'node',ready:false,applied_revision:''};nodes=[node];answer.node=node;}
  else if(sub==='install_prepare'){jobs++;answer.installation={id:'d'.repeat(32),activation_id:1,ssh_port:22,target_ip:'9.9.9.9',token:'token',state:'review',fingerprint:'e'.repeat(40),plan:{listeners:[8444],package_sha256:'f'.repeat(64)}};}
  else if(sub==='install_confirm')answer.installation={id:'d'.repeat(32),token:'token2',state:'queued',fingerprint:'e'.repeat(40),plan:{listeners:[8444]}};
  else if(sub==='install_cancel')answer.installation={id:'d'.repeat(32),token:'token3',state:'cancelled',fingerprint:'e'.repeat(40),plan:{}};
  else if(sub==='install_reconcile')answer.installation={...installations[0],token:'review-reconciliation',reconciliation:{evidence:{safe_to_close:true,install_state:'owned',machine_id:'a'.repeat(32)},inspected_at:1,expires:9999999999}};
  else if(sub==='install_reconcile_accept'){answer.installation={...installations[0],token:'reconciled',state:'reconciled'};installations=[];}
  else if(sub==='history')answer.history=[];
  else if(sub==='key')answer.configured=true;
  else if(sub==='diagnose'||sub==='apply_local')answer.diagnostics={ready:false};
  else {res.writeHead(400);answer={result:false,error:'UNEXPECTED_FIXTURE_OPERATION'};}
  res.setHeader('Content-Type','application/json');res.end(JSON.stringify(answer));return;
 }
 const markup=pages[url.searchParams.get('lang')||'en'];const match=markup.match(/id="activation-bootstrap">([\s\S]*?)<\/script>/);const bootstrap=JSON.parse(match[1]);bootstrap.data.nodes=nodes;bootstrap.data.installations=installations;
 res.setHeader('Content-Type','text/html;charset=utf-8');res.end(markup.replace(match[1],JSON.stringify(bootstrap).replaceAll('<','\\u003c')));
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin='http://127.0.0.1:'+server.address().port;
if(process.argv.includes('--serve')){
 console.log('Isolated activation UI fixture: '+origin+'/?lang=en (also ar/fr/es). All API calls stay in fixture memory.');
 await new Promise(resolve=>{process.once('SIGINT',resolve);process.once('SIGTERM',resolve);});
 await new Promise(resolve=>server.close(resolve));process.exit(0);
}
const browser=await chromium.launch({headless:true,channel:'chrome'});let checks=0;
try{
 const page=await browser.newPage();const errors=[];page.on('pageerror',error=>errors.push(error.message));
 for(const language of ['en','ar','fr','es'])for(const width of [390,1440]){await page.setViewportSize({width,height:900});await page.goto(origin+'/?lang='+language);await page.locator('[name=server_id]').waitFor();assert.equal(await page.locator('html').getAttribute('lang'),language);assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);assert.equal(await page.locator('body').innerText().then(text=>/horus|حورس/i.test(text)),false);checks+=3;}
 await page.goto(origin);await page.locator('[name=name]').first().fill('Fixture activation');await page.locator('[name=server_id]').selectOption('2');
 for(const [name,max] of Object.entries({max_concurrency:64,requests_per_second:100,burst:200,timeout_seconds:30})){assert.equal(await page.locator('[name='+name+']').getAttribute('max'),String(max));checks++;}
 assert.equal(await page.locator('[name=server_ip]').inputValue(),'9.9.9.9');assert.equal(await page.locator('[name=enabled]').first().isChecked(),false);checks+=2;
 await page.click('[data-action=add-route]');const route=page.locator('.activation-route');assert.equal(await route.locator('[name=route_port]').inputValue(),'8444');checks++;
 await route.locator('[name=route_scope]').selectOption('groups');await page.locator('#activation-form button[type=submit]').click();await page.waitForTimeout(50);assert.equal(requests.some(request=>request.sub==='save'),false);checks++;
 await route.locator('[name=route_groups]').selectOption(['10','12']);await page.locator('#activation-form button[type=submit]').click();await page.waitForFunction(()=>document.querySelector('#activation-node-actions [data-action=install]'));
 let saved=JSON.parse(requests.find(request=>request.sub==='save').data.profile);assert.deepEqual(saved.routes[0].group_ids,[10,12]);assert.equal(saved.routes[0].context_id,null);assert.equal(saved.enabled,false);checks+=3;
 await route.locator('[name=route_backend]').selectOption('imported_trend_v1');await route.locator('[name=route_context]').selectOption('c'.repeat(32));await route.locator('[name=route_pools]').selectOption(['20']);await page.locator('#activation-form button[type=submit]').click();await page.waitForFunction(()=>!document.querySelector('#activation-center').hasAttribute('aria-busy'));
 saved=JSON.parse(requests.filter(request=>request.sub==='save').at(-1).data.profile);assert.deepEqual(saved.routes[0].group_ids,[]);assert.deepEqual(saved.routes[0].pool_ids,[20]);assert.equal(saved.routes[0].context_id,'c'.repeat(32));checks+=3;
 await route.locator('[name=route_scope]').selectOption('all');await page.locator('#activation-form button[type=submit]').click();await page.waitForFunction(()=>!document.querySelector('#activation-center').hasAttribute('aria-busy'));saved=JSON.parse(requests.filter(request=>request.sub==='save').at(-1).data.profile);assert.deepEqual(saved.routes[0].group_ids,[]);assert.deepEqual(saved.routes[0].pool_ids,[]);assert.equal(saved.routes[0].scope,'all');checks+=3;
 await page.click('[data-action=install]');assert.equal(await page.locator('#activation-install').evaluate(node=>node.open),true);await page.locator('[name=root_password]').fill('ONLY_FIXTURE_ROOT_SECRET');await page.locator('#activation-install-form button[type=submit]').click();await page.locator('#activation-review').waitFor({state:'visible'});
 assert.equal(jobs,1);assert.equal(await page.locator('[name=root_password]').inputValue(),'');assert.equal((await page.locator('body').innerText()).includes('ONLY_FIXTURE_ROOT_SECRET'),false);checks+=3;
 await page.click('[data-action=confirm]');assert.equal(requests.some(request=>request.sub==='install_confirm'),false);await page.check('#activation-reviewed');await page.click('[data-action=confirm]');await page.waitForFunction(()=>document.querySelector('#activation-install-state').textContent.includes('queued'));assert.equal(requests.filter(request=>request.sub==='install_confirm').length,1);checks+=2;
 await page.click('[data-action=cancel]');await page.waitForFunction(()=>document.querySelector('#activation-install-state').textContent.includes('cancelled'));assert.equal(requests.filter(request=>request.sub==='install_cancel').length,1);checks++;
 installations=[{id:'d'.repeat(32),activation_id:1,ssh_port:22,target_ip:'9.9.9.9',token:'uncertain',state:'unknown',fingerprint:'e'.repeat(40),plan:{listeners:[8444]}}];
 await page.reload();await page.click('[data-action=edit]');await page.click('[data-action=install]');assert.equal(await page.locator('#activation-install-form').isVisible(),true);assert.equal(await page.locator('[name=expected_hostkey]').inputValue(),'e'.repeat(40));assert.equal(await page.locator('[data-action=confirm]').isDisabled(),true);checks+=3;
 await page.locator('[name=root_password]').fill('ONLY_FIXTURE_RECONCILE_SECRET');await page.locator('#activation-install-form button[type=submit]').click();await page.waitForFunction(()=>document.querySelector('#activation-plan').textContent.includes('safe_to_close'));assert.equal(await page.locator('[name=root_password]').inputValue(),'');assert.equal(requests.filter(request=>request.sub==='install_reconcile').length,1);checks+=2;
 await page.click('[data-action=confirm]');assert.equal(requests.filter(request=>request.sub==='install_reconcile_accept').length,0);await page.check('#activation-reviewed');await page.click('[data-action=confirm]');await page.waitForFunction(()=>document.querySelector('#activation-install-state').textContent.includes('reconciled'));assert.equal(requests.filter(request=>request.sub==='install_reconcile_accept').length,1);assert.equal(requests.filter(request=>request.sub==='install_prepare').length,1);assert.equal(requests.filter(request=>request.sub==='install_confirm').length,1);checks+=4;
 assert.deepEqual(errors,[]);checks++;console.log(`PASS actual activation template/browser: ${checks} checks across four languages, desktop/mobile, selector serialization and reviewed SSH flow`);
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
