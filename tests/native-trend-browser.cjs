/* Actual desktop/mobile native pages; fixture credentials never appear in reports/screenshots. */
'use strict';
const fs=require('fs'),path=require('path'),cp=require('child_process');
const arg=process.argv[2],isWork=fs.existsSync(arg)&&fs.statSync(arg).isDirectory();
const input=JSON.parse(fs.readFileSync(isWork?path.join(arg,'http-fixture.private.json'):arg,'utf8').replace(/^\uFEFF/,'')),out=path.resolve(process.argv[3]);
const work=isWork?arg:input.work;
if(!/^\/tmp\/horus-native-trend-[a-f0-9]{12}$/.test(work))throw Error('PRIVATE_WORK_REQUIRED');
if(!/^http:\/\/127\.0\.0\.1:\d+$/.test(input.base))throw Error('LOOPBACK_FIXTURE_REQUIRED');
fs.mkdirSync(out,{recursive:true});
const playwright=require(process.env.HORUS_PLAYWRIGHT_MODULE||'playwright-core');
(async()=>{
 const executable=process.env.HORUS_BROWSER_EXECUTABLE||process.env.CHROME_PATH;
 const browser=await playwright.chromium.launch({headless:true,...(executable?{executablePath:executable}:{channel:'chrome'})});
 const report={screens:[],checks:[],errors:[],production_contacted:false};
 const check=(ok,label)=>{if(!ok)throw Error(label);report.checks.push(label);};
 try{
  for(const role of ['admin','reseller']){
   const context=await browser.newContext({viewport:{width:1440,height:1000}});await context.route('**/*',route=>new URL(route.request().url()).hostname==='127.0.0.1'?route.continue():route.abort());
   const page=await context.newPage();page.on('pageerror',e=>report.errors.push(String(e.message).slice(0,180)));
   const scope=role==='admin'?'horus_xc':'reseller_qa',actor=input.actors[role==='admin'?'1':'2'];
   await page.goto(input.base+'/'+scope+'/login');await page.fill('#username',actor.username);await page.fill('#password',actor.password);await Promise.all([page.waitForURL('**/dashboard'),page.click('#login_button')]);
   for(const lang of ['en','ar','fr','es']){
    const dbArgs=['--no-defaults','--socket='+work+'/mysql.sock','-uroot','native_trend_qa','-Nse',"SELECT IF(@@skip_networking=1 AND @@socket='"+work+"/mysql.sock',1,0);UPDATE users SET lang='"+lang+"' WHERE id="+(role==='admin'?1:2)+" AND @@skip_networking=1 AND @@socket='"+work+"/mysql.sock'"];
    const langResult=process.platform==='win32'?cp.spawnSync('wsl',['-d','Ubuntu-24.04','-u','root','--exec','mariadb',...dbArgs],{encoding:'utf8'}):cp.spawnSync('mariadb',dbArgs,{encoding:'utf8'});
    check(langResult.status===0&&langResult.stdout.trim()==='1','Fixture user language changes only on its private nonnetworked database');
    await context.addCookies([{name:'lang',value:lang,url:input.base}]);
    for(const width of [1440,390]){
     await page.setViewportSize({width,height:1000});await page.goto(input.base+'/'+scope+'/active_code_groups');await page.waitForSelector('#acg-list .acg-row');await page.waitForFunction(()=>!document.querySelector('#acg-list').hasAttribute('aria-busy'));
     const key=role+'-'+lang+'-'+width;
     check(await page.locator('#active-code-groups').isVisible(),key+' group management renders');
     check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),key+' has no horizontal page overflow');
     check((await page.locator('html').getAttribute('dir'))===(lang==='ar'?'rtl':'ltr'),key+' uses the correct reading direction');
     check(await page.locator('#active-code-gateway-form').count()===(role==='admin'?1:0),key+' gateway permission visibility');
     const file='native-groups-'+key+'.png';await page.screenshot({path:path.join(out,file),fullPage:true});report.screens.push({role,lang,width,file});
    }
   }
   await context.addCookies([{name:'lang',value:'en',url:input.base}]);await page.setViewportSize({width:1440,height:1000});
   if(role==='admin'){
    await page.goto(input.base+'/'+scope+'/active_code_groups');await page.waitForSelector('#active-code-gateway-form');const key=page.locator('#active-code-gateway-form input[name=wire_key]');check(await key.inputValue()==='','Saved gateway application key is absent from the rendered form');
    await key.fill(input.wire_key);await page.locator('#active-code-gateway-form input[name=enabled]').check();await page.locator('#active-code-gateway-form button[type=submit]').click();await page.waitForFunction(()=>document.querySelector('#active-code-gateway-form input[name=wire_key]').value==='');check(await key.inputValue()==='','Saving the gateway clears the write-only key field');
   }
   await page.goto(input.base+'/'+scope+'/active_code_groups');await page.waitForSelector('#acg-list .acg-row');await page.locator('#acg-new').click();
   const unique='Browser '+role+' '+Date.now(),form=page.locator('#active-code-group-form');await form.locator('[name=name]').fill(unique);if(role==='admin')await form.locator('[name=owner_id]').selectOption('2');await form.locator('[name=package_id]').selectOption(String(input.package_id));
   const savedResponse=page.waitForResponse(r=>r.url().endsWith('/api')&&r.request().postData()?.includes('sub=save'));await form.locator('button[type=submit]').click();check((await (await savedResponse).json()).result===true,role+' creates a native group using its actual rendered editor');
   const row=page.locator('#acg-list .acg-row').filter({has:page.locator('h3',{hasText:unique})});await row.waitFor();await row.locator('[data-action=generate]').click();
   const generate=page.locator('#active-code-group-generate-form');check(!(await generate.locator('[name=is_trial]').isChecked()),role+' mixed-package quick generation defaults to official');await generate.locator('[name=is_trial]').check();await generate.locator('[name=num_codes]').fill('1');await generate.locator('[name=batch_name]').fill('BROWSER-NATIVE-QA');
   const generatedResponse=page.waitForResponse(r=>r.url().endsWith('/api')&&r.request().postData()?.includes('sub=generate'));await generate.locator('button[type=submit]').click();const generatedResult=await (await generatedResponse).json();check(generatedResult.result===true&&generatedResult.data.codes.length===1,role+' explicitly generates a trial from its actual quick form');
   await page.waitForFunction(()=>document.querySelector('#acg-result-text').value.length>0);const generatedFile='native-generated-'+role+'.png';await page.screenshot({path:path.join(out,generatedFile),fullPage:true,mask:[page.locator('#acg-result-text')]});report.screens.push({role,file:generatedFile});
   await page.goto(input.base+'/'+scope+'/active_code');await page.waitForSelector('#generation-group-id');
   const picker=page.locator('#generation-group-id');const pickerGroups=await page.locator('#active-code-group-picker-config').evaluate(e=>JSON.parse(e.textContent).groups);const codeGroup=pickerGroups.find(g=>g.lookup_type==='code'),hardwareGroup=pickerGroups.find(g=>g.lookup_type!=='code');check(!!codeGroup&&!!hardwareGroup,role+' wizard has native code and hardware group choices');const selections=[String(codeGroup.id),String(hardwareGroup.id)];
   const before=await page.evaluate(()=>{const f=document.querySelector('#admin-active-code-form,#active-code-form');const p=f.querySelector('select[name=package_id]'),n=f.querySelector('[name=num_codes]');const options=Array.from(p.options);const trial=options.findIndex(o=>!o.disabled&&o.dataset.trial==='1');p.selectedIndex=trial>=0?trial:options.findIndex(o=>!o.disabled&&Number(o.value)>0);p.dispatchEvent(new Event('change',{bubbles:true}));if(n)n.value='5';return {index:p.selectedIndex,quantity:n?.value,readOnly:n?.readOnly,format:f.querySelector('[name=code_format]')?.value,length:f.querySelector('[name=code_length]')?.value};});
   await picker.selectOption(selections[0]);await picker.selectOption(selections[1]);await picker.selectOption('0');
   const after=await page.evaluate(()=>{const f=document.querySelector('#admin-active-code-form,#active-code-form');const p=f.querySelector('select[name=package_id]'),n=f.querySelector('[name=num_codes]');return {index:p.selectedIndex,quantity:n?.value,readOnly:n?.readOnly,format:f.querySelector('[name=code_format]')?.value,length:f.querySelector('[name=code_length]')?.value};});
   check(JSON.stringify(before)===JSON.stringify(after),role+' group A to B to independent restores package and generation values');
   check(await page.evaluate(()=>{const f=document.querySelector('#admin-active-code-form,#active-code-form');return new FormData(f).getAll('package_id').length===1;}),role+' independent mode serializes one package field');
   for(const width of [1440,390]){await page.setViewportSize({width,height:1000});const file='native-wizard-'+role+'-'+width+'.png';await page.screenshot({path:path.join(out,file),fullPage:true});report.screens.push({role,width,file});}
   await context.close();
  }
  check(report.errors.length===0,'Real pages complete without uncaught JavaScript errors');report.complete=true;fs.writeFileSync(path.join(out,'native-trend-browser-report.json'),JSON.stringify(report,null,2));console.log(JSON.stringify({complete:true,screens:report.screens.length,checks:report.checks.length,production_contacted:false}));
 }finally{await browser.close();}
})().catch(e=>{console.error('NATIVE_BROWSER_TEST: '+e.message);process.exitCode=1;});
