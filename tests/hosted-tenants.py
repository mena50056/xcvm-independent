"""Two independent panel workers on one HTTPS IP, using the real central registry."""
import hashlib,hmac,http.cookiejar,http.server,json,os,pathlib,socket,ssl,subprocess,tempfile,threading,time,urllib.error,urllib.request,uuid
ROOT=pathlib.Path(__file__).resolve().parents[1]
def port():
    with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]
def check(ok,label):
    if not ok:raise AssertionError(label)
    print('PASS '+label,flush=True)
with tempfile.TemporaryDirectory(prefix='horus-panels-') as tmp:
    work=pathlib.Path(tmp);cert=work/'server.crt';key=work/'server.key'
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=Horus panels QA','-addext','subjectAltName=IP:127.0.0.1','-keyout',str(key),'-out',str(cert)],check=True,capture_output=True)
    uiport,mainport=port(),port();origin=f'https://127.0.0.1:{uiport}';workers={'SER1':port(),'SER2':port()}
    env=dict(os.environ,REGISTRY_TEST_ROOT=str(work),REGISTRY_TEST_SOURCE=str(ROOT),REGISTRY_TEST_ORIGIN=origin,REGISTRY_TEST_MAIN=f'https://127.0.0.1:{mainport}')
    code='''require getenv('REGISTRY_TEST_SOURCE').'/hosted-ui/server/RegistryStore.php';$w=getenv('REGISTRY_TEST_ROOT');$r=new HorusUiRegistry($w.'/registry');$out=[];foreach(['SER1','SER2'] as $id){$out[$id]=$r->create($id,getenv('REGISTRY_TEST_ORIGIN'),30);$r->pair($id,getenv('REGISTRY_TEST_MAIN'),['key_id'=>substr(hash('sha256',$id),0,24),'secret'=>hash('sha256','secret-'.$id),'operations'=>['session.status']],file_get_contents($w.'/server.crt'));$r->export($id,$w.'/panels');}echo json_encode($out);'''
    logins=json.loads(subprocess.check_output(['php','-r',code],env=env))
    for name in workers:
        config=work/'panels'/name/'config.json';data=json.loads(config.read_text());data['trusted_proxies']=['127.0.0.1'];config.write_text(json.dumps(data));config.chmod(0o600)
    class Main(http.server.BaseHTTPRequestHandler):
        def log_message(self,*args):pass
        def do_POST(self):
            body=self.rfile.read(int(self.headers['Content-Length']));owner=next((n for n in workers if hashlib.sha256(n.encode()).hexdigest()[:24]==self.headers['X-Horus-Key']),None)
            if not owner:self.send_error(401);return
            text='\n'.join(['HORUS-CONNECT-V1','POST','/horus-connect/v1/rpc',self.headers['X-Horus-Key'],self.headers['X-Horus-Time'],self.headers['X-Horus-Nonce'],self.headers['X-Horus-Client'],hashlib.sha256(body).hexdigest()])
            expected=hmac.new(hashlib.sha256(('secret-'+owner).encode()).hexdigest().encode(),text.encode(),hashlib.sha256).hexdigest()
            if not hmac.compare_digest(expected,self.headers['X-Horus-Signature']):self.send_error(401);return
            response=json.dumps({'ok':True,'data':{'owner':owner}}).encode();self.send_response(200);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(response)));self.end_headers();self.wfile.write(response)
    class Front(http.server.BaseHTTPRequestHandler):
        def log_message(self,*args):pass
        def do_GET(self):self.relay()
        def do_POST(self):self.relay()
        def relay(self):
            import http.client
            name=next((n for n in workers if self.path==('/'+n) or self.path.startswith('/'+n+'/')),None)
            if not name:self.send_error(404);return
            connection=http.client.HTTPConnection('127.0.0.1',workers[name],timeout=10);headers={k:v for k,v in self.headers.items() if k.lower() not in ['x-real-ip','x-forwarded-proto']};headers.update({'X-Real-IP':'127.0.0.1','X-Forwarded-Proto':'https'})
            connection.request(self.command,self.path,body=self.rfile.read(int(self.headers.get('Content-Length',0))),headers=headers);r=connection.getresponse();body=r.read();self.send_response(r.status)
            for k,v in r.getheaders():
                if k.lower() not in ['connection','transfer-encoding','content-length']:self.send_header(k,v)
            self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body);connection.close()
    context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);context.load_cert_chain(cert,key);servers=[];processes=[]
    try:
        for name,p in workers.items():
            log=(work/(name+'.log')).open('wb');process=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{p}',str(ROOT/'hosted-ui/server/router.php')],env=dict(os.environ,HORUS_UI_STATE=str(work/'panels'/name),HORUS_UI_BASE_PATH='/'+name),stdout=log,stderr=log);processes.append((process,log))
            for _ in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',p),.2):break
                except OSError:time.sleep(.05)
        for cls,p in [(Main,mainport),(Front,uiport)]:
            server=http.server.ThreadingHTTPServer(('127.0.0.1',p),cls);server.socket=context.wrap_socket(server.socket,server_side=True);threading.Thread(target=server.serve_forever,daemon=True).start();servers.append(server)
        jar=http.cookiejar.CookieJar();client=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=str(cert))),urllib.request.HTTPCookieProcessor(jar))
        def call(name,path,data=None,csrf='',expected=200):
            raw=None if data is None else json.dumps(data).encode();req=urllib.request.Request(origin+'/'+name+path,data=raw,headers={'Content-Type':'application/json','Origin':origin,'X-CSRF-Token':csrf})
            try:
                with client.open(req,timeout=10) as r:status=r.status;result=json.load(r)
            except urllib.error.HTTPError as e:status=e.code;result=json.load(e)
            check(status==expected,name+path+' '+str(expected)+' (received '+str(status)+')');return result.get('data',result)
        csrfA=call('SER1','/api/session')['csrf'];csrfA=call('SER1','/api/login',{'username':'admin','password':logins['SER1']['password']},csrfA)['csrf']
        b=call('SER2','/api/session');check(not b['authenticated'],'Logging into SER1 does not log into SER2');csrfB=b['csrf']
        call('SER2','/api/login',{'username':'admin','password':logins['SER1']['password']},csrfB,401);csrfB=call('SER2','/api/login',{'username':'admin','password':logins['SER2']['password']},csrfB)['csrf']
        request={'operation':'session.status','params':{},'request_id':str(uuid.uuid4())}
        check(call('SER1','/api/rpc',request,csrfA)['owner']=='SER1' and call('SER2','/api/rpc',request,csrfB)['owner']=='SER2','Each path signs requests with its own MAIN integration')
        cookies=list(jar);check(len({c.name for c in cookies})==2 and {c.path for c in cookies}=={'/SER1/','/SER2/'},'Secure session cookies have separate names and paths')
        call('SER2','/api/rpc',request,csrfA,403)
        for name in workers:
            with client.open(origin+'/'+name+'/') as response:html=response.read().decode();check(f'content="/{name}"' in html and f'src="/{name}/assets/app.js' in html and '@@HORUS_BASE@@' not in html,name+' HTML assets use the correct panel prefix')
        call('SER1','/api/logout',{},csrfA);check(call('SER2','/api/session')['authenticated'],'SER1 logout leaves SER2 logged in')
        update="require getenv('REGISTRY_TEST_SOURCE').'/hosted-ui/server/RegistryStore.php';$w=getenv('REGISTRY_TEST_ROOT');$r=new HorusUiRegistry($w.'/registry');$r->subscription('SER2',30,false);$r->export('SER2',$w.'/panels');"
        subprocess.run(['php','-r',update],env=env,check=True)
        config=work/'panels/SER2/config.json';data=json.loads(config.read_text());data['trusted_proxies']=['127.0.0.1'];config.write_text(json.dumps(data));config.chmod(0o600)
        check(not call('SER2','/api/session')['authenticated'],'Central subscription changes revoke only the selected panel')
    finally:
        for process,log in processes:process.terminate();process.wait(timeout=5);log.close()
        for server in servers:server.shutdown();server.server_close()
