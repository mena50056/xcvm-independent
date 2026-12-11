"""Real HTTPS/session/gateway boundaries using two isolated fake MAIN instances."""
import contextlib, hashlib, hmac, http.client, http.cookiejar, http.server, json, os, pathlib, secrets, socket, ssl, subprocess, tempfile, threading, time, urllib.error, urllib.request, uuid
ROOT=pathlib.Path(__file__).resolve().parents[1]
subprocess.run(['php','-r','if (!extension_loaded("curl")) {fwrite(STDERR,"The hosted UI requires PHP curl.\\n");exit(1);}'],check=True)
def port():
    with socket.socket() as sock: sock.bind(('127.0.0.1',0));return sock.getsockname()[1]
def save(path,data): path.write_text(json.dumps(data));path.chmod(0o600)
def check(condition,label):
    if not condition: raise AssertionError(label)
    print('PASS '+label,flush=True)
with tempfile.TemporaryDirectory(prefix='horus-hosted-') as tmp:
    work=pathlib.Path(tmp);state=work/'state';state.mkdir(mode=0o700);cert=work/'cert.crt';key=work/'cert.key'
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=Horus Test','-addext','subjectAltName=IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,capture_output=True)
    phpport,uiport=port(),port();origin=f'https://127.0.0.1:{uiport}';base=os.environ.get('HORUS_TEST_PANEL_PATH','');panel=base.lstrip('/') or 'SER1';mainport=port();password=secrets.token_urlsafe(24)
    hashed=subprocess.check_output(['php','-r','echo password_hash(trim(fgets(STDIN)),PASSWORD_DEFAULT);'],input=(password+'\n').encode()).decode()
    keys={'alice':(secrets.token_hex(12),secrets.token_hex(32)),'bob':(secrets.token_hex(12),secrets.token_hex(32))};calls=[]
    class Main(http.server.BaseHTTPRequestHandler):
        def log_message(self,*args): pass
        def do_POST(self):
            body=self.rfile.read(int(self.headers['Content-Length']));kid=self.headers['X-Horus-Key'];owner=next((n for n,(i,k) in keys.items() if i==kid),None)
            fields=['HORUS-CONNECT-V1','POST','/horus-connect/v1/rpc',kid,self.headers['X-Horus-Time'],self.headers['X-Horus-Nonce'],self.headers['X-Horus-Client'],hashlib.sha256(body).hexdigest()]
            valid=owner and hmac.compare_digest(hmac.new(keys[owner][1].encode(),'\n'.join(fields).encode(),hashlib.sha256).hexdigest(),self.headers['X-Horus-Signature'])
            if not valid:self.send_error(401);return
            body=json.dumps({'ok':True,'data':{'owner':owner,'client_ip':self.headers['X-Horus-Client']}}).encode()
            calls.append(owner);self.send_response(200);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body)
    class Front(http.server.BaseHTTPRequestHandler):
        def log_message(self,*args): pass
        def do_GET(self):self.relay()
        def do_POST(self):self.relay()
        def relay(self):
            connection=http.client.HTTPConnection('127.0.0.1',phpport,timeout=10);headers={k:v for k,v in self.headers.items() if k.lower() not in ['x-real-ip','x-forwarded-proto']};headers['X-Real-IP']='127.0.0.1';headers['X-Forwarded-Proto']='https';body=self.rfile.read(int(self.headers.get('Content-Length',0)))
            connection.request(self.command,self.path,body=body,headers=headers);response=connection.getresponse();self.send_response(response.status)
            for k,v in response.getheaders():
                if k.lower() not in ['connection','transfer-encoding','content-length']:self.send_header(k,v)
            self.end_headers();self.wfile.write(response.read());connection.close()
    context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);context.load_cert_chain(cert,key)
    servers=[]
    for cls,p in [(Main,mainport),(Front,uiport)]:
        server=http.server.ThreadingHTTPServer(('127.0.0.1',p),cls);server.socket=context.wrap_socket(server.socket,server_side=True);threading.Thread(target=server.serve_forever,daemon=True).start();servers.append(server)
    accounts={name:{'enabled':True,'expires':int(time.time())+3600,'password_hash':hashed,'session_version':secrets.token_hex(16),'key_id':kid,'secret':secret,'main_url':f'https://127.0.0.1:{mainport}','ca_file':str(cert),'operations':['session.status']} for name,(kid,secret) in keys.items()}
    save(state/'config.json',{'origin':origin,'base_path':base,'trusted_proxies':['127.0.0.1']});save(state/'accounts.json',accounts)
    worker_key=subprocess.check_output(['php','-r','echo base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair()));']).decode()
    save(state/'control.json',{'panel':panel,'worker_public':worker_key,'request_key':secrets.token_hex(32)})
    with (work/'php.log').open('wb') as log:
        process=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{phpport}',str(ROOT/'hosted-ui/server/router.php')],env=dict(os.environ,HORUS_UI_STATE=str(state),HORUS_UI_BASE_PATH=base),stdout=log,stderr=log)
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',phpport),.2): break
                except OSError: time.sleep(.05)
            def client():return urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=str(cert))),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            if base:
                with client().open(origin+base+'/streams') as response:initial_html=response.read().decode()
                check('<title>'+panel+' — إدارة البث</title>' in initial_html and 'HORUS' not in initial_html and 'حورس' not in initial_html,'Tenant name and neutral mark are rendered before gateway JavaScript')
            def call(client,path,data=None,csrf='',expected=200,origin_header=origin):
                body=None if data is None else json.dumps(data).encode();headers={'Content-Type':'application/json','X-CSRF-Token':csrf,'Origin':origin_header,'X-Real-IP':'203.0.113.99'}
                try:
                    response=client.open(urllib.request.Request(origin+base+path,data=body,headers=headers),timeout=10);status=response.status;result=json.load(response)
                except urllib.error.HTTPError as e:status=e.code;result=json.load(e)
                if status!=expected: print((work/'php.log').read_text()[-3000:],flush=True)
                check(status==expected,path+' expected '+str(expected)+', received '+str(status)+((' '+str(result.get('error'))) if status!=expected else ''));return result.get('data',result)
            alice=client();csrf=call(alice,'/api/session')['csrf'];request={'operation':'session.status','params':{},'request_id':str(uuid.uuid4())}
            call(alice,'/api/control/status',expected=401)
            call(alice,'/api/guide',expected=401)
            call(alice,'/api/rpc',request,csrf,401);call(alice,'/api/login',{'username':'alice','password':password},'wrong',403)
            call(alice,'/api/login',{'username':'alice','password':password},csrf,403,'https://evil.example')
            csrf=call(alice,'/api/login',{'username':'alice','password':password},csrf)['csrf'];result=call(alice,'/api/rpc',request,csrf)
            check(result=={'owner':'alice','client_ip':'127.0.0.1'},'Tenant mapping and signed IP ignore spoofed browser headers')
            check(call(alice,'/api/control/status')['ready'] is True,'Canonical paired-account status works without a setup job')
            guide=call(alice,'/api/guide?scope=manager')
            check(guide['scope']=='client' and guide['pages'] and all(p['id'].startswith('client:') for p in guide['pages']),'Guide server ignores requested scope and exposes only client topics')
            check(all('sources' not in p and all(r.startswith('client:') for r in p['related']) for p in guide['pages']),'Guide excludes technical sources and cross-role related topics')
            prepare={'operation':'prepare','data':{'ip':'8.8.4.4','action':'install','ssh_password':secrets.token_urlsafe(32)}}
            call(alice,'/api/control/request',prepare,'bad-csrf',403)
            queued=call(alice,'/api/control/request',prepare,csrf);envelope=(state/('control-request-'+queued['request_id']+'.json')).read_text()
            check(prepare['data']['ssh_password'] not in envelope and 'sealed' in json.loads(envelope),'SSH credentials enter only a sealed queue')
            native={'url':accounts['alice']['main_url']+'/horus_xc/login','username':'native-admin','password':secrets.token_urlsafe(24)}
            sealed=subprocess.check_output(['php','-r','$d=json_decode(stream_get_contents(STDIN),true);echo base64_encode(sodium_crypto_box_seal(json_encode($d["credentials"]),sodium_crypto_box_publickey(file_get_contents($d["key"]))));'],input=json.dumps({'credentials':native,'key':str(state/'control-client.key')}).encode()).decode()
            save(state/'control-status.json',{'job':{'id':queued['request_id'],'state':'succeeded'},'credentials_sealed':sealed})
            status=call(alice,'/api/control/status')
            check(status['credentials']==dict(native,url=origin+base+'/login') and status['main_url']==accounts['alice']['main_url'],'Decrypted administrator credentials use the configured GUI login while preserving MAIN routing and credentials')
            (state/'control-status.json').unlink()
            confirm={'operation':'confirm','data':{'id':queued['request_id']},'account_password':'wrong'}
            call(alice,'/api/control/request',confirm,csrf,403);confirm['account_password']=password;call(alice,'/api/control/request',confirm,csrf)
            accounts['alice']['ca_file']=str(work/'missing-ca.crt');save(state/'accounts.json',accounts);call(alice,'/api/rpc',request,csrf,502);accounts['alice']['ca_file']=str(cert);save(state/'accounts.json',accounts)
            bob=client();bcsrf=call(bob,'/api/session')['csrf'];bcsrf=call(bob,'/api/login',{'username':'bob','password':password},bcsrf)['csrf'];check(call(bob,'/api/rpc',request,bcsrf)['owner']=='bob','Second hosted account has its own MAIN credential')
            before=len(calls);call(alice,'/api/rpc',dict(request,operation='streams.control'),csrf,403);check(len(calls)==before,'Forbidden operations never reach MAIN')
            # Account changes use their own confirmed route and a session-scoped receipt.
            parallel=client();pc=call(parallel,'/api/session')['csrf'];pc=call(parallel,'/api/login',{'username':'alice','password':password},pc)['csrf']
            new_password=secrets.token_urlsafe(24);change={'account_password':password,'new_password':new_password}
            call(alice,'/api/control/password',change,'bad',403)
            call(alice,'/api/control/password',dict(change,account_password='wrong'),csrf,403)
            call(alice,'/api/control/password',dict(change,new_password='short'),csrf,400)
            call(alice,'/api/control/request',{'operation':'account_password','data':{'password_hash':'not-a-hash'}},csrf,400)
            queue_before=set(state.glob('control-request-*.json'));call(alice,'/api/control/password',change,csrf)
            queued_file=(set(state.glob('control-request-*.json'))-queue_before).pop();queued_id=queued_file.name[len('control-request-'):-len('.json')]
            check(new_password not in queued_file.read_text() and password not in queued_file.read_text(),'Password changes submit only sealed task data')
            check(call(alice,'/api/control/password-status')['state']=='pending','Only the initiating session can follow its password task')
            check(call(bob,'/api/control/password-status')['state']=='idle','Another account cannot access the pending password result')
            call(alice,'/api/control/password',change,csrf,409)
            previous=accounts['alice']['session_version'];accounts['alice']['session_version']=secrets.token_hex(16);accounts['alice']['password_hash']=subprocess.check_output(['php','-r','echo password_hash(trim(fgets(STDIN)),PASSWORD_DEFAULT);'],input=(new_password+'\n').encode()).decode();save(state/'accounts.json',accounts)
            save(state/('account-result-'+queued_id+'.json'),{'id':queued_id,'panel':panel,'actor':'alice','previous_version':previous,'version':accounts['alice']['session_version'],'state':'succeeded'})
            call(parallel,'/api/control/status',expected=401)
            pending_session=call(alice,'/api/session');check(not pending_session['authenticated'] and pending_session['password_change_pending'],'A rotated account retains only its bounded completion check')
            check(call(alice,'/api/control/password-status')['state']=='succeeded','The initiating session receives success then signs out')
            session=call(alice,'/api/session');check(not session['authenticated'] and not session['password_change_pending'],'Completion clears the initiating account session')
            csrf=session['csrf'];call(alice,'/api/login',{'username':'alice','password':password},csrf,401);csrf=call(alice,'/api/login',{'username':'alice','password':new_password},csrf)['csrf']
            check(call(alice,'/api/control/status')['username']=='alice' and len(calls)==before,'The new setup password works without contacting MAIN')
            accounts['alice']['expires']=int(time.time())-1;save(state/'accounts.json',accounts);call(alice,'/api/rpc',request,csrf,401)
            call(alice,'/api/control/request',prepare,csrf,401)
            call(alice,'/api/guide',expected=401)
            check(call(bob,'/api/rpc',request,bcsrf)['owner']=='bob','Expiring one account does not affect another tenant')
            accounts['bob']['session_version']=secrets.token_hex(16);save(state/'accounts.json',accounts);call(bob,'/api/rpc',request,bcsrf,401)
            call(bob,'/api/guide',expected=401)
            bcsrf=call(bob,'/api/login',{'username':'bob','password':password},bcsrf)['csrf'];call(bob,'/api/logout',{},bcsrf);call(bob,'/api/session');call(bob,'/api/rpc',request,bcsrf,403)
            anonymous=client();acsrf=call(anonymous,'/api/session')['csrf']
            # The limiter includes earlier successful attempts on the same IP.
            status=401
            for _ in range(12):
                data=json.dumps({'username':'missing','password':'bad'}).encode();req=urllib.request.Request(origin+base+'/api/login',data=data,headers={'Content-Type':'application/json','Origin':origin,'X-CSRF-Token':acsrf})
                try:anonymous.open(req)
                except urllib.error.HTTPError as e:status=e.code
                if status==429:break
            check(status==429,'Repeated login failures are rate limited')
            with urllib.request.urlopen(urllib.request.Request(f'http://127.0.0.1:{phpport}'+base+'/api/session')) as response: raise AssertionError('HTTP accepted')
        except urllib.error.HTTPError as e:
            check(e.code==400,'Direct insecure gateway access is rejected')
        finally:
            process.terminate();process.wait(timeout=5)
            for server in servers:server.shutdown();server.server_close()
