"""Real authenticated controllers and Trend wire protocol against the disposable native fixture."""
import base64,concurrent.futures,hashlib,http.cookiejar,json,pathlib,re,subprocess,sys,urllib.error,urllib.parse,urllib.request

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
out=dict(fixture,group_id=group,http_codes=codes,http_claims=claims,checks=checks)
path=work/'http-fixture.private.json';path.write_text(json.dumps(out));path.chmod(0o600)
print(json.dumps(dict(native_http_tests_passed=True,checks=checks,production_contacted=False,credentials_printed=False)))
