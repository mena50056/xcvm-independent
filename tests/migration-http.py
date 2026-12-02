"""TLS gateway -> signed framed MAIN service -> real disposable MySQL/background worker."""
import pathlib,tempfile,subprocess,json,os,threading,socket,ssl,http.server,http.client,http.cookiejar,urllib.request,urllib.error,secrets,time,hashlib,hmac,struct,base64
ROOT=pathlib.Path(__file__).resolve().parents[1]
def port():
    with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]
def check(v,label):
    if not v:raise AssertionError(label)
    print('PASS '+label,flush=True)
def save(p,data):p.write_text(json.dumps(data));p.chmod(0o600)
def run():
 with tempfile.TemporaryDirectory(prefix='horus-migration-http-') as temp:
    root=pathlib.Path(temp);root.chmod(0o700);state=root/'ui';state.mkdir(mode=0o700);(root/'backups').mkdir(mode=0o700)
    if not os.environ.get('HORUS_MIGRATION_TEST_SOCKET'):raise RuntimeError('DISPOSABLE_DATABASE_REQUIRED')
    env=dict(os.environ,HORUS_MIGRATION_HTTP_STATE=str(root));cert=root/'ui.crt';key=root/'ui.key'
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,capture_output=True)
    phpport,uiport,mainport=port(),port(),port();origin='https://127.0.0.1:'+str(uiport);main='https://127.0.0.1:'+str(mainport);kid=secrets.token_hex(12);secret=secrets.token_hex(32);password=secrets.token_urlsafe(24);calls=[];mode=['normal']
    hashed=subprocess.check_output(['php','-r','echo password_hash(trim(fgets(STDIN)),PASSWORD_DEFAULT);'],input=(password+'\n').encode()).decode()
    save(state/'config.json',{'origin':origin,'base_path':'','trusted_proxies':['127.0.0.1']});save(state/'accounts.json',{'alice':{'enabled':True,'expires':int(time.time())+3600,'password_hash':hashed,'session_version':secrets.token_hex(16),'main_url':main,'key_id':kid,'secret':secret}})
    save(state/'runtime.json',{'origin':origin,'base_path':'','main_url':main,'key_id':kid,'secret':secret,'ca_file':str(cert),'main_code_id':1})
    public=subprocess.check_output(['php','-r','echo base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair()));']).decode();save(state/'control.json',{'panel':'HTTPQA','worker_public':public,'request_key':secrets.token_hex(32)})
    class Main(http.server.BaseHTTPRequestHandler):
        protocol_version='HTTP/1.1'
        def log_message(self,*args):pass
        def do_GET(self):
            fields=['HORUS-UI-CORE-V1','GET','/horus-connect/v2/runtime',kid,self.headers.get('X-Horus-Time',''),self.headers.get('X-Horus-Nonce',''),self.headers.get('X-Horus-Client',''),self.headers.get('X-Horus-Session',''),origin]
            sig=hmac.new(secret.encode(),'\n'.join(fields).encode(),hashlib.sha256).hexdigest()
            if self.headers.get('X-Horus-Key')!=kid or not hmac.compare_digest(sig,self.headers.get('X-Horus-Signature','')):self.send_error(403);return
            self.send_response(101);self.send_header('Upgrade','horus-ui-core-v1');self.send_header('Connection','Upgrade');self.end_headers();self.close_connection=True
            try:
                while True:
                    header=self.rfile.read(4)
                    if len(header)!=4:return
                    length=struct.unpack('>I',header)[0]
                    if length>1048576:raise ValueError('frame too large')
                    request=json.loads(self.rfile.read(length));params=request['params'];assert request['operation']=='service.call' and params['class']=='XcVm\\Domain\\Migration\\MigrationService' and params['method']=='request'
                    args=params['args'];calls.append((args[0],args[1]));expected=hashlib.sha256((origin+'||'+kid).encode()).hexdigest();assert args[0]==expected
                    if mode[0]=='missing':reply={'id':request['id'],'ok':False,'error':{'type':'runtime','message':'BACKEND_CLASS_DENIED'}}
                    else:
                        p=subprocess.run(['php',str(ROOT/'tests/migration-bridge.php')],input=json.dumps(args),env=env,text=True,capture_output=True,timeout=25)
                        if p.returncode:raise RuntimeError('Private migration bridge failed')
                        value=json.loads(p.stdout)
                        if mode[0]=='malformed_status' and args[1]=='status':value={'ok':True,'result':{}}
                        reply={'id':request['id'],'ok':value['ok']}
                        if value['ok']:reply['value']={'result':value['result'],'out':[]}
                        else:reply['error']={'type':'runtime','message':value['error']}
                    raw=json.dumps(reply).encode();self.connection.sendall(struct.pack('>I',len(raw))+raw)
            except (OSError,ValueError):pass
    class Front(http.server.BaseHTTPRequestHandler):
        def log_message(self,*args):pass
        def do_GET(self):self.relay()
        def do_POST(self):self.relay()
        def relay(self):
            c=http.client.HTTPConnection('127.0.0.1',phpport,timeout=40);headers={k:v for k,v in self.headers.items() if k.lower() not in ['x-real-ip','x-forwarded-proto']};headers['X-Forwarded-Proto']='https';headers['X-Real-IP']='127.0.0.1';c.request(self.command,self.path,body=self.rfile.read(int(self.headers.get('Content-Length',0))),headers=headers);response=c.getresponse();self.send_response(response.status)
            for k,v in response.getheaders():
                if k.lower() not in ['content-length','connection','transfer-encoding']:self.send_header(k,v)
            self.end_headers();self.wfile.write(response.read());c.close()
    tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.load_cert_chain(cert,key);servers=[]
    for cls,p in [(Main,mainport),(Front,uiport)]:
        s=http.server.ThreadingHTTPServer(('127.0.0.1',p),cls);s.daemon_threads=True;s.socket=tls.wrap_socket(s.socket,server_side=True);threading.Thread(target=s.serve_forever,daemon=True).start();servers.append(s)
    with (root/'php.log').open('wb') as log:
        process=subprocess.Popen(['php','-d','display_errors=0','-S','127.0.0.1:'+str(phpport),str(ROOT/'hosted-ui/full/router.php')],env=dict(env,HORUS_UI_STATE=str(state)),stdout=log,stderr=log)
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',phpport),.2):break
                except OSError:time.sleep(.1)
            client=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=str(cert))),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            def call(path,data=None,csrf='',status=200,site=origin):
                request=urllib.request.Request(origin+'/control/api/'+path,data=None if data is None else json.dumps(data).encode(),headers={'Origin':site,'Content-Type':'application/json','X-CSRF-Token':csrf})
                try:r=client.open(request,timeout=35);code=r.status;body=json.load(r)
                except urllib.error.HTTPError as e:code=e.code;body=json.load(e)
                if code!=status:raise AssertionError(path+' expected '+str(status)+' got '+str(code)+' '+str(body.get('error')))
                return body.get('data',body)
            csrf=call('session')['csrf'];endpoint='control/migration'
            call(endpoint,{'operation':'features'},csrf,status=401);csrf=call('login',{'username':'alice','password':password},csrf)['csrf']
            before=len(calls);call(endpoint,{'operation':'features'},'bad',403);call(endpoint,{'operation':'features'},csrf,403,'https://evil.invalid');check(len(calls)==before,'CSRF/origin failures never contact MAIN')
            mode[0]='missing';check(call(endpoint,{'operation':'features'},csrf,409)['error']=='MIGRATION_UPDATE_REQUIRED','Older MAIN shows explicit update-required');mode[0]='normal'
            feature=call(endpoint,{'operation':'features','scope':'browser-cannot-choose'},csrf);check(feature['chunk_bytes']==524288 and feature['policy']=='additive-new-ids','Gateway unwraps the native result/out envelope with server-owned scope')
            sql="CREATE TABLE streams_categories(id INT,category_name TEXT,category_type TEXT,parent_id INT);INSERT INTO streams_categories VALUES(9881,'HTTP category','live',0);CREATE TABLE streams(id INT,type INT,stream_display_name TEXT,stream_source TEXT,category_id TEXT);INSERT INTO streams VALUES(9882,1,'HTTP channel','[\"https://example.invalid/http\"]','[9881]');"
            def migration(op,data=None,**kwargs):return call(endpoint,{'operation':op,'data':data or {},**kwargs},csrf)
            job=migration('create',{'name':'http-source.sql','size':len(sql)});jid=job['id'];blob=sql.encode();migration('chunk',{'id':jid,'offset':0,'bytes':base64.b64encode(blob).decode(),'sha256':hashlib.sha256(blob).hexdigest()});migration('seal',{'id':jid})
            def until(wanted):
                for _ in range(100):
                    j=migration('status',{'id':jid})
                    if j['state']==wanted:return j
                    if j['state']=='failed':raise AssertionError('Worker failed: '+str(j.get('error')))
                    time.sleep(.1)
                raise AssertionError('Worker timeout')
            migration('analyze',{'id':jid,'encoding':'utf8'});job=until('review');check(job['analysis']['inventory'][0]['name']=='streams','Background inspection returns bounded metadata')
            migration('plan',{'id':jid,'profile':'horus'});job=until('planned');check(job['plan']['can_apply'],'HTTP preview validates the original Horus schema')
            apply={'id':jid,'hash':job['plan']['hash'],'confirmation':'IMPORT '+jid};before=len(calls);call(endpoint,{'operation':'apply','data':apply,'account_password':'wrong'},csrf,403);check(len(calls)==before,'Apply requires the current setup password before MAIN is contacted')
            call(endpoint,{'operation':'apply','data':dict(apply,confirmation='wrong'),'account_password':password},csrf,409)
            mode[0]='malformed_status';bad=call('control/request',{'operation':'prepare','data':{'action':'install','ip':'8.8.8.8','ssh_password':'synthetic-test-only'}},csrf,409);check(bad['error']=='MIGRATION_INVALID_RESPONSE' and not list(state.glob('control-request-*.json')),'Malformed MAIN status cannot release the destructive setup barrier');mode[0]='normal'
            migration('apply',apply,account_password=password);job=until('succeeded');check(job['result']['inserted']['streams']==1,'Signed gateway/background worker commits an actual MySQL import')
            backups=list((root/'backups').glob('*.sql'));check(len(backups)==1 and backups[0].stat().st_size>0 and pathlib.Path(str(backups[0])+'.sha256.json').exists(),'Pre-import checkpoint is a real MAIN-local SQL dump with checksum')
            ui_files=[p for p in state.rglob('*') if p.is_file()];check(not any(sql.encode() in p.read_bytes() or b'example.invalid/http' in p.read_bytes() for p in ui_files),'GUI state contains no uploaded SQL or source row data')
            call(endpoint,{'operation':'remove','data':{'id':jid,'confirmation':'DELETE '+jid},'account_password':'wrong'},csrf,403)
            migration('remove',{'id':jid,'confirmation':'DELETE '+jid},account_password=password);check(migration('list')['jobs']==[] and backups[0].exists(),'Confirmed cleanup leaves the safety backup on MAIN')
            driver=os.environ.get('HORUS_MIGRATION_BROWSER_DRIVER')
            if driver:
                query="echo (int)(new PDO('mysql:unix_socket='.getenv('HORUS_MIGRATION_TEST_SOCKET').';dbname='.getenv('HORUS_MIGRATION_TEST_DATABASE'),'root',''))->query(\"SELECT id FROM streams_categories WHERE category_name='HTTP category' LIMIT 1\")->fetchColumn();"
                existing=int(subprocess.check_output(['php','-r',query],env=env,text=True));assert existing>0
                bootstrap=root/'browser.json';save(bootstrap,{'origin':origin,'username':'alice','password':password,'certificate':cert.read_text(),'existing_category_id':existing});subprocess.run(json.loads(driver)+[str(bootstrap)],check=True,timeout=240)
            check(call('control/request',{'operation':'prepare','data':{'action':'install','ip':'8.8.8.8','ssh_password':'synthetic-test-only'}},csrf).get('request_id') is not None,'Completed import releases the MAIN setup barrier')
            blocked=call(endpoint,{'operation':'create','data':{'name':'blocked.sql','size':1}},csrf,409);check(blocked['error']=='MIGRATION_SETUP_BUSY','Pending MAIN lifecycle requests block competing imports')
            for file in state.glob('control-request-*.json'):file.unlink()
            native=backups[0].read_bytes();job=migration('create',{'name':'native-full.sql','size':len(native)});jid=job['id']
            for offset in range(0,len(native),524288):
                piece=native[offset:offset+524288];migration('chunk',{'id':jid,'offset':offset,'bytes':base64.b64encode(piece).decode(),'sha256':hashlib.sha256(piece).hexdigest()})
            migration('seal',{'id':jid});migration('analyze',{'id':jid,'encoding':'utf8'});job=until('review');check(len(job['analysis']['inventory'])>50,'Actual full Horus schema dump is readable, including excluded infrastructure tables');migration('remove',{'id':jid,'confirmation':'DELETE '+jid},account_password=password)
        finally:
            process.terminate();process.wait(timeout=5)
            for s in servers:s.shutdown();s.server_close()
if __name__=='__main__':run()
