import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import {fileURLToPath} from 'node:url';
const root=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
for(const scope of ['admin','player']){
 const filename=path.join(root,'panel/src/Public/assets',scope,'js/listings.js');
 const source=fs.readFileSync(filename,'utf8').replace(/\r\n/g,'\n');
 // Execute the bundled Handlebars runtime and its real compiled templates, without
 // loading unrelated DOM plugins or replacing rendering with a test implementation.
 const runtimeEnd=source.indexOf('\n    }),\n    function (e) {');
 const templateStart=source.indexOf('this.Handlebars = this.Handlebars || {}');
 const templateEnd=source.indexOf('}),\n    function (e) {',templateStart);
 assert(runtimeEnd>0&&templateStart>runtimeEnd&&templateEnd>templateStart,'Bundled template boundaries changed');
 const context={moment:()=>({unix:()=>1000})};context.window=context;
 vm.createContext(context);
 vm.runInContext(source.slice(0,runtimeEnd)+'\n    });',context,{filename,timeout:1000});
 vm.runInContext(source.slice(templateStart,templateEnd+2)+';',context,{filename,timeout:1000});
 const title='<img src=x onerror="alert(1)"> & "quoted"';
 const channel='<script>alert(2)</script>';
 for(const archived of [false,true]){
  const listing={ListingId:7,ChannelId:1,Title:title,StartTime:'00:00',EndTime:'01:00',End:500,RelativeSize:100,showContent:true,isTiny:false,offAir:false,Archive:archived};
  const html=context.Handlebars.templates.listingsGrid({Legend:{CurrentTimePeriodIdentifier:'test'},Channels:[{Id:1,DisplayName:channel,Image:'',CategoryName:'QA',TvListings:[listing]}]});
  assert(html.includes(context.Handlebars.escapeExpression(title)),'Programme title must remain visible as escaped text: '+scope);
  assert(!html.includes(title),'Programme title became executable markup: '+scope);
  assert(!html.includes(channel),'Channel name became executable markup: '+scope);
  assert(html.includes(context.Handlebars.escapeExpression(channel)),'Channel name lost its text');
  assert.equal(html.includes('icon-archive'),archived,'Trusted archive indicator must survive escaping');
  assert.equal(Object.hasOwn(context,'c'),false,'Programme handler variable leaked into global scope');
 }
}
console.log('PASS: actual bundled admin/player EPG templates escape programme/channel text, retain archive indicators and avoid global handler state');
