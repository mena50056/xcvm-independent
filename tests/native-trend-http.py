"""Real authenticated controllers and Trend wire protocol against the disposable native fixture."""
import base64,concurrent.futures,hashlib,http.cookiejar,json,pathlib,re,subprocess,sys,time,urllib.error,urllib.parse,urllib.request

work=pathlib.Path(sys.argv[1]);assert re.fullmatch('/tmp/horus-native-trend-[a-f0-9]{12}',str(work)) and work.resolve()==work
fixture=json.loads((work/'fixture.private.json').read_text());base=fixture['base'];assert re.fullmatch(r'http://127\.0\.0\.1:[0-9]+',base)
checks=0
def check(ok,label):
 global checks
 if not ok:raise RuntimeError('NATIVE_HTTP_TEST: '+label)
 checks+=1;print('PASS '+label,flush=True)
def session(actor,scope):
 op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()));url=base+'/'+scope+'/'
 op.open(url+'login',timeout=15).read();data=urllib.parse.urlencode(dict(username=actor['username'],password=actor['password'],login='1')).encode();r=op.open(url+'login',data,timeout=20);body=r.read()
 check(b'id="loginForm"' not in body,'Native '+scope+' login uses the real session and access-code gate')
 page=op.open(url+'active_code_groups',timeout=20).read().decode();m=re.search(r'<script id="active-code-groups-config"[^>]*>(.*?)</script>',page,re.S);assert m
 return op,url,json.loads(m[1]),page
def request(op,url,fields=None,headers=None):
 data=None if fields is None else urllib.parse.urlencode(fields).encode();req=urllib.request.Request(url,data,headers=headers or {})
 try:r=op.open(req,timeout=30)
 except urllib.error.HTTPError as e:r=e
 return r.status,r.read(),dict(r.headers)
admin,au,ac,ap=session(fixture['actors']['1'],'horus_xc');reseller,ru,rc,rp=session(fixture['actors']['2'],'reseller_qa');other,ou,oc,_=session(fixture['actors']['3'],'reseller_qa')
check('id="active-code-gateway-form"' in ap and 'id="active-code-gateway-form"' not in rp,'Gateway settings are visible only to the full administrator')
anon=urllib.request.build_opener();_,body,_=request(anon,au+'active_code_groups');check(b'id="loginForm"' in body,'An unauthenticated request cannot open native group management')
def post(op,url,config,sub,data,csrf=None,xhr=True):
 fields={'action':'active_code_groups','csrf':config['csrf'] if csrf is None else csrf,'sub':sub,'data':json.dumps(data)}
 return request(op,url+'api',fields,{'X-Requested-With':'XMLHttpRequest'} if xhr else {})
for label,args in [('GET',None),('missing CSRF',{'action':'active_code_groups','sub':'list','data':'{}'}),('wrong CSRF',{'action':'active_code_groups','csrf':'0'*64,'sub':'list','data':'{}'})]:
 status,body,_=request(admin,au+'api?action=active_code_groups' if args is None else au+'api',args,{'X-Requested-With':'XMLHttpRequest'});check(status==403,'Group mutations reject '+label)
check(post(admin,au,ac,'list',{},xhr=False)[0]==403,'A session and token without XHR cannot mutate group management')
status,body,_=post(admin,au,ac,'save',dict(name='HTTP native QA group',owner_id=2,package_id=fixture['package_id'],lookup_type='code',code_format='numeric',code_length=10));saved=json.loads(body);check(status==200 and saved.get('result') is True,'Actual admin HTTP controller creates a native group');group=saved['data']['group']['id']
status,body,_=post(other,ou,oc,'generate',dict(id=group,num_codes=1));check(json.loads(body).get('result') is False,'A different reseller cannot generate in this group')
status,body,_=post(reseller,ru,rc,'generate',dict(id=group,num_codes=2,batch_name='HTTP-NATIVE-QA'));generated=json.loads(body);check(status==200 and generated.get('result') is True and len(generated['data']['codes'])==2,'Actual reseller HTTP generation creates only owned native stock');codes=generated['data']['codes']
# Exercise the original wizard and batch routes as well as the new group controller.
status,body,_=post(admin,au,ac,'save',dict(name='HTTP legacy-route QA group',owner_id=2,package_id=fixture['package_id'],lookup_type='code',code_format='numeric',code_length=10));legacyGroup=int(json.loads(body)['data']['group']['id']);legacyOk=True
for op,url,config in [(admin,au,ac),(reseller,ru,rc)]:
 status,body,_=request(op,url+'api',dict(action='generate_active_codes',csrf=config['csrf'],group_id=legacyGroup,created_by=2,package_id=fixture['package_id'],num_codes=1,batch_name='HTTP-NATIVE-QA',is_trial=0),{'X-Requested-With':'XMLHttpRequest'});answer=json.loads(body);legacyOk=legacyOk and status==200 and answer.get('result') is True and len(answer.get('codes',[]))==1
check(legacyOk,'Authorized admin and reseller legacy wizard routes generate owned grouped stock with XHR and CSRF')
client=['mariadb','--no-defaults','--socket='+str(work/'mysql.sock'),'-uroot','native_trend_qa','--batch','--raw','--skip-column-names']
def sql(query):return subprocess.run(client+['-e',query],capture_output=True,check=True,timeout=10).stdout
def otherHash():return hashlib.sha256(sql('SELECT a.*,l.* FROM activation_codes a LEFT JOIN `lines` l ON l.id=a.subscriber_id WHERE a.group_id IS NULL OR a.group_id<>'+str(legacyGroup)+' ORDER BY a.id')).digest()
untouched=otherHash();batchOk=True
for op,url,config,action,statusValue,lineValue in [(admin,au,ac,'mass_disable',0,0),(reseller,ru,rc,'mass_enable',1,0)]:
 status,body,_=request(op,url+'api',dict(action='active_codes_batch_action',csrf=config['csrf'],group_id=legacyGroup,batch_name='HTTP-NATIVE-QA',sub_action=action),{'X-Requested-With':'XMLHttpRequest'});answer=json.loads(body);expected=sql('SELECT COUNT(*) FROM activation_codes a JOIN `lines` l ON l.id=a.subscriber_id WHERE a.group_id='+str(legacyGroup)+" AND a.batch_name='HTTP-NATIVE-QA' AND a.status="+str(statusValue)+' AND l.enabled='+str(lineValue)).strip();batchOk=batchOk and status==200 and answer.get('result') is True and expected==b'2' and otherHash()==untouched
check(batchOk,'Legacy batch disable and enable use the stable group ID without changing same-label codes in other groups')
status,body,_=request(reseller,ru+'api?action=active_code_gateway');check(status in (403,404) or not body.strip() or (body.lstrip().startswith(b'{') and json.loads(body).get('result') is False),'Reseller HTTP cannot read or change the native gateway')
status,body,_=request(admin,au+'api?action=active_code_gateway',headers={'X-Requested-With':'XMLHttpRequest'});safe=json.loads(body);check(safe.get('result') is True and fixture['wire_key'].encode() not in body and 'wire_key' not in safe.get('gateway',{}),'Actual gateway status never returns the saved application key')
gatewayFields={'action':'active_code_gateway','enabled':'1','wire_key':fixture['wire_key']}
status,body,_=request(admin,au+'api',gatewayFields,{'X-Requested-With':'XMLHttpRequest'});check(status==403,'Actual gateway save rejects a missing CSRF token')
status,body,_=request(admin,au+'api',dict(gatewayFields,csrf=ac['csrf']),{'X-Requested-With':'XMLHttpRequest'});safe=json.loads(body);check(status==200 and safe.get('result') is True and safe.get('gateway',{}).get('enabled') is True and fixture['wire_key'].encode() not in body,'Actual administrator gateway save is write-only')
status,body,_=request(admin,au+'api',dict(gatewayFields,wire_key='',csrf=ac['csrf']),{'X-Requested-With':'XMLHttpRequest'});check(status==200 and json.loads(body).get('gateway',{}).get('key_configured') is True,'Actual blank gateway key preserves the configured application key')
request(reseller,ru+'api',dict(gatewayFields,enabled='0',csrf=rc['csrf']),{'X-Requested-With':'XMLHttpRequest'});status,body,_=request(admin,au+'api?action=active_code_gateway',headers={'X-Requested-With':'XMLHttpRequest'});check(json.loads(body).get('gateway',{}).get('enabled') is True,'A reseller cannot disable the application gateway through a forged HTTP action')
key=fixture['wire_key'].encode()
def xor(b):return bytes(x^key[i%len(key)] for i,x in enumerate(b))
def wire(req):return base64.b64encode(xor(json.dumps(req,separators=(',',':')).encode())).decode().translate(str.maketrans('+/=','!)('))
claims=dict(code=codes[0]['code'] if 'code' in codes[0] else codes[0]['activation_code'],mac='02:71:72:73:74:75',sn='NATIVE-HTTP-DEVICE')
def call(mode,path='/api/active',method='GET',extra=None):
 frame=wire(dict(claims,mode=mode,**(extra or {})))
 if method=='GET':status,body,headers=request(anon,base+path+'?'+urllib.parse.urlencode({'json':frame}))
 elif method=='FORM':status,body,headers=request(anon,base+path,{'json':frame})
 else:
  req=urllib.request.Request(base+path,json.dumps({'json':frame}).encode(),{'Content-Type':'application/json'});r=anon.open(req,timeout=20);status,body,headers=r.status,r.read(),dict(r.headers)
 check(status==200 and headers.get('Cache-Control')=='no-store' and headers.get('X-Content-Type-Options')=='nosniff','Trend '+method+' response has binary noncached protocol headers')
 return json.loads(xor(body))
pending=call('channel');check(pending.get('status')==101 and pending.get('error_code') in ('STOCK','ACTIVATION_REQUIRED'),'Actual content requests do not redeem unused native stock')
active=call('active');check(active.get('status')=='ACTIVE' and active.get('code_id')==codes[0]['id'],'Actual Trend activation redeems the intended owned native code')
repeat=call('app_active','/api/login','FORM');check(repeat==active,'api/login alias and app_active replay preserve native credentials and expiry')
catalog=call('category',method='JSON',extra={'cat_type':'live'});check(isinstance(catalog,list),'Real PlayerApi native admission returns the authorized catalog projection')
denied=call('active',extra={'sn':'DIFFERENT-DEVICE'});check(denied.get('status')==101 and denied.get('error_code')=='DEVICE_MISMATCH','Actual Trend HTTP rejects a changed first device pair')
bad=wire(dict(claims,mode='active'));status,_,_=request(anon,base+'/api/active?'+urllib.parse.urlencode({'json':bad}),{'json':bad+'x'});check(status==400,'Conflicting query and POST wire envelopes are rejected')
concurrentCode=codes[1].get('code',codes[1].get('activation_code'));codeId=int(codes[1]['id'])
def race(index):
 device='RACE-PAIR-'+str(index%2);frame=wire(dict(claims,mode='active',code=concurrentCode,sn=device));op=urllib.request.build_opener();r=op.open(base+'/api/active?'+urllib.parse.urlencode({'json':frame}),timeout=30);return device,json.loads(xor(r.read()))
with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:outcomes=list(pool.map(race,range(8)))
winners=[(d,r) for d,r in outcomes if r.get('status')=='ACTIVE'];losers=[r for _,r in outcomes if r.get('error_code')=='DEVICE_MISMATCH']
check(len(winners)==4 and len(losers)==4 and len({d for d,_ in winners})==1 and all(r==winners[0][1] for _,r in winners),'Concurrent first claims choose one device pair and replay one unchanged native identity')
winner=winners[0][0].lower();query="SELECT COUNT(*) FROM activation_codes a JOIN `lines` l ON l.id=a.subscriber_id WHERE a.id="+str(codeId)+" AND a.status=2 AND a.mac='027172737475' AND a.device_id='"+winner+"' AND a.activated_at>0 AND a.term_unit='days' AND l.exp_date=a.activated_at+a.term_duration*86400 AND l.enabled=1 AND @@skip_networking=1"
proof=subprocess.run(['mariadb','--no-defaults','--socket='+str(work/'mysql.sock'),'-uroot','native_trend_qa','-Nse',query],capture_output=True,text=True,check=True,timeout=10)
check(proof.stdout.strip()=='1','Concurrent claims commit exactly the frozen countdown and matching owned companion')
# Native JSON/form client routes are distinct from the imported Trend wire
# protocol above. Use dedicated stock only after the original binding proofs.
restStart=checks
beforeRest=hashlib.sha256(sql('SELECT a.*,l.* FROM activation_codes a LEFT JOIN `lines` l ON l.id=a.subscriber_id ORDER BY a.id')).digest()
status,body,_=post(admin,au,ac,'save',dict(name='HTTP native REST trial '+work.name[-12:],owner_id=2,package_id=fixture['package_id'],lookup_type='code',code_format='numeric',code_length=10))
restSaved=json.loads(body);check(status==200 and restSaved.get('result') is True,'Real admin session creates a separate native REST trial group');restGroup=int(restSaved['data']['group']['id'])
status,body,_=post(admin,au,ac,'generate',dict(id=restGroup,num_codes=3,is_trial=1,batch_name='HTTP-REST-TRIAL-QA'))
restGenerated=json.loads(body);restCodes=restGenerated.get('data',{}).get('codes',[])
check(status==200 and restGenerated.get('result') is True and len(restCodes)==3,'Real admin generation issues exactly three dedicated native REST trial codes')
restIds=[int(row['id']) for row in restCodes];restIdList=','.join(map(str,restIds));restCode=str(restCodes[0].get('code',restCodes[0].get('activation_code')))
restJoin=' FROM activation_codes a JOIN `lines` l ON l.id=a.subscriber_id WHERE a.id IN ('+restIdList+')'
def restSnapshot():return hashlib.sha256(sql('SELECT a.*,l.*'+restJoin+' ORDER BY a.id')).digest()
def restOthers():return hashlib.sha256(sql('SELECT a.*,l.* FROM activation_codes a LEFT JOIN `lines` l ON l.id=a.subscriber_id WHERE a.group_id IS NULL OR a.group_id<>'+str(restGroup)+' ORDER BY a.id')).digest()
stock=sql("SELECT COUNT(*)"+restJoin+" AND a.status=1 AND a.activated_at IS NULL AND a.is_trial=1 AND a.term_duration=1 AND a.term_unit='hours' AND a.max_connections=2 AND l.max_connections=2 AND l.exp_date IS NULL AND l.enabled=0 AND a.mac IS NULL AND a.device_id IS NULL").strip()
check(stock==b'3' and restOthers()==beforeRest,'REST stock freezes one hour and two connections without touching earlier fixtures')
restStock=restSnapshot();paths=['/api/active_codes','/api/active_code','/active_codes.php','/active_code.php']
def rest(path,payload=None,method='POST',raw=None,headers=None):
 data=raw if raw is not None else (None if payload is None else json.dumps(payload,separators=(',',':')).encode())
 req=urllib.request.Request(base+path,data,dict({'Content-Type':'application/json'},**(headers or {})),method=method)
 try:r=anon.open(req,timeout=30)
 except urllib.error.HTTPError as e:r=e
 return r.status,r.read(),dict(r.headers)
def restNoCache(headers):return headers.get('Cache-Control')=='no-store' and headers.get('X-Content-Type-Options')=='nosniff'
for index,path in enumerate(paths):
 status,body,headers=rest(path,method='GET');check(status==405 and set(x.strip() for x in headers.get('Allow','').split(','))=={'POST','OPTIONS'},'Native REST alias '+str(index)+' rejects GET with its exact allowed methods')
 status,body,_=rest(path,method='OPTIONS');check(status==200,'Native REST alias '+str(index)+' accepts OPTIONS without activation')
 fields={'action':'check',['code','activation_code','pin','c'][index]:restCode,['mac','mac_address','mac','mac_address'][index]:'02:71:72:73:74:91',['device_id','device','device','device_id'][index]:'NATIVE-REST-DEVICE'}
 status,body,headers=rest(path,fields);answer=json.loads(body)
 check(status==200 and restNoCache(headers) and answer.get('valid') is True and answer.get('code_status')==1 and answer.get('is_activated') is False and answer.get('activated_at') is None and answer.get('exp_date') is None and not answer.get('is_device_locked') and restSnapshot()==restStock,'Native REST alias '+str(index)+' returns noncached stock inspection without starting countdown')
# Rejection must happen before even a valid code can be redeemed. An existing
# admin API key is used when available; no API key or actor is created here.
adminApiKey=sql("SELECT COALESCE(api_key,'') FROM users WHERE id=1").decode().strip() or 'synthetic-invalid-admin-key'
rejections=[dict(api_key=adminApiKey),dict(action='generate_active_codes'),dict(package_id=fixture['package_id']),dict(group_id=restGroup),dict(created_by=1),dict(max_connections=99),dict(exp_date=2147483647),dict(bouquets_selected='[]')]
for index,extra in enumerate(rejections):
 payload=dict(action='auth',code=restCode,mac='02:71:72:73:74:91',device_id='NATIVE-REST-DEVICE');payload.update(extra)
 status,body,_=rest(paths[index%4],payload);answer=json.loads(body)
 check(status==403 and answer.get('error_code')=='CLIENT_ACTION_ONLY' and restSnapshot()==restStock,'Native REST rejects management selector '+str(index)+' before authentication or writes')
for name,value in [('Authorization','Bearer '+adminApiKey),('X-Api-Key',adminApiKey)]:
 status,body,_=rest(paths[0],dict(action='auth',code=restCode),headers={name:value})
 check(status==403 and json.loads(body).get('error_code')=='CLIENT_ACTION_ONLY' and restSnapshot()==restStock,'Native REST rejects '+name+' before management authentication')
for index,(field,value) in enumerate([('action',[]),('code',123),('activation_code',{}),('pin',None),('c',False),('mac',[]),('mac_address',12),('device_id',{}),('device',False),('device_id','x'*101),('device_id','bad\x00device')]):
 payload=dict(action='check',code=restCode);payload[field]=value
 status,body,_=rest(paths[index%4],payload)
 check(status==400 and json.loads(body).get('error_code')=='INVALID_CLIENT_FIELD' and restSnapshot()==restStock,'Native REST rejects invalid client field '+str(index)+' without changing stock')
for index,raw in enumerate([b'{',b'[]',b'null',b'"scalar"']):
 status,body,_=rest(paths[index],raw=raw)
 check(status==400 and json.loads(body).get('error_code')=='INVALID_JSON' and restSnapshot()==restStock,'Native REST rejects malformed or non-object JSON '+str(index))
otherRestCode=str(restCodes[1].get('code',restCodes[1].get('activation_code')))
duplicateFrames=[
 '{"action":"check","action":"auth","code":'+json.dumps(restCode)+',"mac":"02:71:72:73:74:91","device_id":"NATIVE-REST-DEVICE"}',
 '{"action":"check","ac\\u0074ion":"auth","code":'+json.dumps(restCode)+',"mac":"02:71:72:73:74:91","device_id":"NATIVE-REST-DEVICE"}',
 '{"action":"auth","code":'+json.dumps(restCode)+',"code":'+json.dumps(otherRestCode)+',"mac":"02:71:72:73:74:91","device_id":"NATIVE-REST-DEVICE"}']
for index,raw in enumerate(duplicateFrames):
 status,body,headers=rest(paths[index],raw=raw.encode())
 check(status==400 and restNoCache(headers) and json.loads(body).get('error_code')=='AMBIGUOUS_CLIENT_JSON' and restSnapshot()==restStock,'Native REST rejects duplicate JSON selector '+str(index)+' before consuming either code')
escapedCode='\\u'+format(ord(restCode[0]),'04x')+restCode[1:]
raw=('{"ac\\u0074ion":"check","code":"'+escapedCode+'","device_id":"NATIVE-\\u0052EST-DEVICE"}').encode()
status,body,headers=rest(paths[3],raw=raw);answer=json.loads(body)
check(status==200 and restNoCache(headers) and answer.get('status')=='SUCCESS' and answer.get('valid') is True and answer.get('code_status')==1 and restSnapshot()==restStock,'Native REST accepts unique escaped JSON keys and field strings without false duplicate detection')
status,body,_=rest(paths[0],raw=b'x'*16385)
check(status==413 and json.loads(body).get('error_code')=='REQUEST_TOO_LARGE' and restSnapshot()==restStock,'Native REST enforces its 16 KiB limit before parsing or activation')
maintenance=json.loads(sql("SELECT JSON_OBJECT('mode',maintenance_mode,'until',maintenance_until) FROM settings LIMIT 1"))
def refreshFixtureSettings(expected):
 # SQL fixtures bypass the real settings form's cache invalidation. Its cache
 # has a 20-second TTL even when enable_cache=0; exercise the actual invalidator
 # and normal reader in the already guarded, socket-only disposable bootstrap.
 code=r'''
require $argv[1];
\XcVm\Core\Config\SettingsManager::clearCache();
$effective=\XcVm\Core\Config\SettingsRepository::getAll();
$cached=\XcVm\Core\Cache\FileCache::getCache('settings');
echo json_encode(['maintenance_active'=>\XcVm\Core\Config\Maintenance::active($effective),'normal_cache_matches'=>is_array($cached)&&$cached===$effective]);
'''
 result=subprocess.run(['php','-r',code,str(pathlib.Path(__file__).resolve().parent/'native-trend-bootstrap.php')],capture_output=True,timeout=20)
 receipt=json.loads(result.stdout) if result.returncode==0 else {}
 check(result.returncode==0 and receipt.get('maintenance_active') is expected and receipt.get('normal_cache_matches') is True,'Disposable fixture settings invalidation exposes maintenance '+str(expected)+' to the real normal cache reader')
try:
 sql('UPDATE settings SET maintenance_mode=1,maintenance_until=0')
 refreshFixtureSettings(True)
 status,body,_=rest(paths[0],dict(action='auth',code=restCode,mac='02:71:72:73:74:91',device_id='NATIVE-REST-DEVICE'))
 check(status==503 and restSnapshot()==restStock,'Native REST maintenance refuses activation without consuming stock (HTTP '+str(status)+')')
finally:
 sql('UPDATE settings SET maintenance_mode='+('NULL' if maintenance['mode'] is None else str(int(maintenance['mode'])))+',maintenance_until='+('NULL' if maintenance['until'] is None else str(int(maintenance['until']))))
 refreshFixtureSettings(bool(int(maintenance['mode'] or 0)) and (int(maintenance['until'] or 0)<=0 or int(maintenance['until'])>time.time()))
status,body,headers=rest(paths[0],dict(action='auth',code=restCode,mac='02:71:72:73:74:91',device_id='NATIVE-REST-DEVICE'));restActive=json.loads(body);restUser=restActive.get('user_info',{})
check(status==200 and restNoCache(headers) and restActive.get('status')=='SUCCESS' and restUser.get('auth')==1 and restUser.get('is_trial')=='1' and restUser.get('max_connections')=='2' and bool(restUser.get('username')) and bool(restUser.get('password')),'Native REST authenticates trial stock with noncached two-connection credentials')
bound=restSnapshot();credentials=(restUser['username'],restUser['password'],restUser['exp_date'])
trialProof=sql('SELECT COUNT(*) FROM activation_codes a JOIN `lines` l ON l.id=a.subscriber_id WHERE a.id='+str(restIds[0])+" AND a.status=2 AND a.activated_at>0 AND a.is_trial=1 AND a.term_duration=1 AND a.term_unit='hours' AND l.exp_date=a.activated_at+3600 AND l.enabled=1 AND l.max_connections=2 AND a.mac='027172737491' AND a.device_id='native-rest-device'").strip()
check(trialProof==b'1','Native REST first authentication commits exactly 3600 seconds and the supplied device pair')
for index,path in enumerate(paths[1:],1):
 payload={'action':'auth',['activation_code','pin','c'][index-1]:restCode,'mac_address':'02:71:72:73:74:91','device':'NATIVE-REST-DEVICE'}
 raw=urllib.parse.urlencode(payload).encode() if index==1 else None
 status,body,headers=rest(path,None if raw is not None else payload,raw=raw,headers={'Content-Type':'application/x-www-form-urlencoded'} if raw is not None else None);replay=json.loads(body);user=replay.get('user_info',{})
 check(status==200 and restNoCache(headers) and replay.get('status')=='SUCCESS' and (user.get('username'),user.get('password'),user.get('exp_date'))==credentials and restSnapshot()==bound,'Native REST alias '+str(index)+' replays noncached credentials without extending expiry or replacing the companion')
status,body,_=rest(paths[0],dict(action='auth',code=restCode,mac='02:71:72:73:74:92',device_id='OTHER-REST-DEVICE'));denied=json.loads(body)
check(status==200 and denied.get('status')=='ERROR' and denied.get('error_code')=='DEVICE_MISMATCH' and restSnapshot()==bound,'Native REST refuses a different device without changing the first binding')
remaining=sql('SELECT COUNT(*)'+restJoin+' AND a.id<>'+str(restIds[0])+" AND a.status=1 AND a.activated_at IS NULL AND a.mac IS NULL AND a.device_id IS NULL AND l.exp_date IS NULL AND l.enabled=0").strip()
check(remaining==b'2' and restOthers()==beforeRest,'Two other REST trial codes remain stock and all previous codes and companions stay identical')
# Newly public JSON routes must never redeem historical ungrouped aliases.
oldMax=int(sql('SELECT COALESCE(MAX(id),0) FROM activation_codes').strip())
def priorRows():return hashlib.sha256(sql('SELECT a.*,l.* FROM activation_codes a LEFT JOIN `lines` l ON l.id=a.subscriber_id WHERE a.id<='+str(oldMax)+' ORDER BY a.id')).digest()
oldRows=priorRows()
status,body,_=request(admin,au+'api',dict(action='generate_active_codes',csrf=ac['csrf'],created_by=1,package_id=fixture['package_id'],num_codes=1,batch_name='REST-UNGROUPED-REVIEW',is_trial=1),{'X-Requested-With':'XMLHttpRequest'});alias=json.loads(body)
check(status==200 and alias.get('result') is True and len(alias.get('codes',[]))==1,'Isolated legacy wizard creates a separate ungrouped stock fixture')
aliasEntry=alias['codes'][0];aliasId=int(aliasEntry['id']);aliasCode=str(aliasEntry['code'])
def aliasRows():return hashlib.sha256(sql('SELECT a.*,l.* FROM activation_codes a JOIN `lines` l ON l.id=a.subscriber_id WHERE a.id='+str(aliasId))).digest()
aliasBefore=aliasRows()
for action in ['check','auth']:
 status,body,_=rest(paths[0],dict(action=action,code=aliasCode,mac='02:71:72:73:74:95',device_id='MUST-NOT-BIND'))
 answer=json.loads(body)
 check(status==200 and answer.get('status')=='ERROR' and answer.get('error_code')=='INVALID_CODE' and aliasRows()==aliasBefore and priorRows()==oldRows,'Public JSON '+action+' cannot inspect or activate an ungrouped historical alias or change existing subscribers')

# Exercise the real controller exit and inherited shutdown path: successful
# inspection is admitted, not a failed request charged to the flood guard.
shutdownProbe=r'''
namespace XcVm\Core\Auth {final class BruteforceGuard {public static int $calls=0;public static function checkFlood():void{self::$calls++;}}}
namespace XcVm\Domain\Line {final class ActiveCodeService {public static function checkCode(string $code):array{return ['status'=>'SUCCESS','valid'=>true];}}}
namespace {
require $argv[1];
$_SERVER=['REQUEST_METHOD'=>'POST','HORUS_ACTIVE_CODE_CLIENT_ONLY'=>'1'];$_GET=[];$_POST=['action'=>'check','code'=>'NATIVE-QA-READ'];
$rSettings=[];$db=new class {public bool $closed=false;public function close_mysql():void{$this->closed=true;}public function fetchOne(string $sql,mixed ...$args):array{return ['id'=>1];}};
$controller=new \XcVm\Public\Controllers\Api\ActiveCodeApiController();
register_shutdown_function(static function()use($controller):void{$controller->shutdown();fwrite(STDERR,json_encode(['flood_calls'=>\XcVm\Core\Auth\BruteforceGuard::$calls,'closed'=>$GLOBALS['db']->closed])."\n");});
$controller->index();
}
'''
probe=subprocess.run(['php','-r',shutdownProbe,str(work/'xcvm-independent-lab/panel/src/vendor/autoload.php')],capture_output=True,timeout=10)
check(probe.returncode==0 and json.loads(probe.stdout).get('valid') is True and json.loads(probe.stderr)=={'flood_calls':0,'closed':True},'Actual successful check exit and inherited shutdown close the database without counting an authentication failure')
restChecks=checks-restStart
out=dict(fixture,group_id=group,http_codes=codes,http_claims=claims,checks=checks)
path=work/'http-fixture.private.json';path.write_text(json.dumps(out));path.chmod(0o600)
print(json.dumps(dict(native_http_tests_passed=True,checks=checks,native_rest_checks=restChecks,production_contacted=False,credentials_printed=False)))
