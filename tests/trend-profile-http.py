"""Real LOCAL-compatible projection over owned HTTP, imported admission and MySQL."""
import base64
import http.client
import http.server
import json
import os
import pathlib
import re
import signal
import socket
import subprocess
import sys
import threading
import time
import urllib.parse

ROOT = pathlib.Path(__file__).resolve().parents[1]
checks = 0

def check(condition, label):
    global checks
    if not condition: raise RuntimeError('TREND_PROFILE_HTTP: ' + label)
    checks += 1
    print('PASS ' + label, flush=True)

class Bridge(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args): pass
    def do_GET(self): self.forward()
    def do_POST(self): self.forward()
    def forward(self):
        raw = self.rfile.read(min(32769, int(self.headers.get('Content-Length', '0'))))
        headers = {k:v for k,v in self.headers.items() if k.lower() not in ['connection','content-length','x-horus-public-port','x-horus-public-scheme','x-horus-activation-http-entry','x-forwarded-proto','x-real-ip','x-forwarded-for']}
        headers.update({'X-Horus-Public-Port':str(self.server.server_port),'X-Horus-Public-Scheme':'http','X-Forwarded-Proto':'http','X-Real-IP':self.client_address[0]})
        client = http.client.HTTPConnection('127.0.0.1', self.server.php_port, timeout=35)
        try:
            client.request(self.command, self.path, raw if self.command=='POST' else None, headers)
            response=client.getresponse(); body=response.read(33554433)
            self.send_response(response.status)
            for key in ['Content-Type','Cache-Control','X-Content-Type-Options']:
                if response.getheader(key): self.send_header(key,response.getheader(key))
            self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body)
        finally: client.close()

def main():
    work=pathlib.Path(sys.argv[1])
    if not re.fullmatch(r'/tmp/horus-native-trend-[a-f0-9]{12}',str(work)) or work.resolve()!=work: raise RuntimeError('OWNED_NATIVE_WORK_REQUIRED')
    manifest=json.loads((work/'runtime.private.json').read_text())
    if manifest.get('work')!=str(work) or manifest.get('production_contacted') is not False or not manifest.get('runtime_live'): raise RuntimeError('OWNED_LIVE_FIXTURE_REQUIRED')
    directory=work/'trend-profile'
    def seed(command, data=None):
        result=subprocess.run(['php',str(ROOT/'tests/trend-profile-seed.php'),command],input=json.dumps(data or {},separators=(',',':')).encode(),env=os.environ,capture_output=True,timeout=45)
        work.joinpath('trend-profile-'+command+'.stdout.private.log').write_bytes(result.stdout)
        work.joinpath('trend-profile-'+command+'.stderr.private.log').write_bytes(result.stderr)
        try: output=json.loads(result.stdout.splitlines()[-1])
        except (ValueError,IndexError): output={}
        if result.returncode or not output.get('trend_profile_seed_ok'): raise RuntimeError('OWNED_PROFILE_SEED_FAILED:'+command)
        return output
    server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Bridge);server.daemon_threads=True
    seed('seed',{'http_port':server.server_port});fixture=json.loads((directory/'fixture.private.json').read_text())
    env=dict(os.environ);env.pop('PHP_CLI_SERVER_WORKERS',None);env['HORUS_MASTER_ACTIVATION_CONFIG']=str(directory/'config.private.json')
    with socket.socket() as probe: probe.bind(('127.0.0.1',0));php_port=probe.getsockname()[1]
    server.php_port=php_port
    log=(directory/'php.private.log').open('wb')
    process=subprocess.Popen(['php','-d','display_errors=0','-d','log_errors=1','-d','error_log='+str(directory/'errors.private.log'),'-S','127.0.0.1:'+str(php_port),str(ROOT/'tests/native-trend-router.php')],env=env,stdin=subprocess.DEVNULL,stdout=log,stderr=subprocess.STDOUT,start_new_session=True)
    started=False
    try:
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',php_port),.2): break
            except OSError:
                if process.poll() is not None: raise RuntimeError('OWNED_PROFILE_PHP_EXITED')
                time.sleep(.05)
        else: raise RuntimeError('OWNED_PROFILE_PHP_TIMEOUT')
        threading.Thread(target=server.serve_forever,daemon=True).start();started=True
        def raw_request(body=None,path='/api/active',method='POST',content_type='application/json'):
            client=http.client.HTTPConnection('127.0.0.1',server.server_port,timeout=40)
            headers={'Host':'127.0.0.1:'+str(server.server_port),'User-Agent':'OwnedTrendProfileQA','Content-Type':content_type}
            client.request(method,path,body,headers);response=client.getresponse();raw=response.read(33554433);status=response.status;headers=dict(response.getheaders());client.close();return status,raw,headers
        def call(params=None,path='/api/active',form=False,query=False):
            frame=seed('wire',{'params':params or {}})['frame']
            if query: status,raw,headers=raw_request(path=path+'?'+urllib.parse.urlencode({'json':frame}),method='GET')
            else:
                body=urllib.parse.urlencode({'json':frame}) if form else json.dumps({'json':frame},separators=(',',':'))
                status,raw,headers=raw_request(body,path,content_type='application/x-www-form-urlencoded' if form else 'application/json')
            if status!=200: raise RuntimeError('OWNED_PROFILE_HTTP_STATUS:'+str(status))
            decoded=seed('decode',{'body_base64':base64.b64encode(raw).decode()})['decoded']
            return decoded,raw,headers
        before=seed('snapshot');first,raw,headers=call()
        check(first.get('status')=='ACTIVE' and first.get('code_id')==42 and isinstance(first['code_id'],int),'Actual HTTP creates imported activation with numeric LOCAL code_id')
        check(list(first)==['status','message','expire','user_agent','code_id','user','password'] and first['message']=='The Code is active','Actual first activation preserves LOCAL field order and first-use message')
        check(headers.get('Cache-Control')=='no-store' and headers.get('Content-Type')=='application/octet-stream' and b'"status"' not in raw,'Actual endpoint emits unchanged binary wire response with no-store headers')
        repeat,_,_=call();check(repeat.get('message')=='Welcome to Trend Active Code' and list(repeat)==['status','message','user_agent','code_id','user','password','expire'],'Actual repeat activation uses LOCAL welcome shape')
        activated=seed('snapshot')
        check(call(form=True)[0]==repeat and call(query=True)[0]==repeat,'Actual URL-encoded form and GET query preserve the same activation response')
        registered=call(path='/owned/profile/active')[0];check(registered==repeat,'Registered imported HTTP route preserves trusted LOCAL-compatible activation profile')
        for mode in ['channel','movie','series']:
            cat_type='live' if mode=='channel' else mode
            categories=call({'mode':'category','cat_type':cat_type})[0]
            check(isinstance(categories,list) and [r['id'] for r in categories]==[str(fixture['categories'][mode]),str(fixture['sparse'][mode])] and list(categories[0])==['id','name','order','parent'],mode+' real category list follows current bouquet rights and LOCAL shape')
            params={'mode':mode,'cat_id':fixture['categories'][mode],'from':2,'lenght':1}
            if mode=='movie': params['id']=2147483647
            rows,wire,_=call(params)
            check(isinstance(rows,list) and len(rows)==5000,mode+' actual PlayerApi and MySQL return 5000 rows ignoring lenght')
            check(rows[0]['id']==fixture['ids'][mode][2] and rows[-1]['id']==fixture['ids'][mode][5001],mode+' category page follows admitted source order and applies from once')
            expected_keys={'channel':['id','name','category_id','logo','order','url'],'movie':['id','name','category_id','logo','genre','date','rate'],'series':['id','name','category_id','logo','genre','date','rate','actors','trailerLink','description']}[mode]
            check(list(rows[0])==expected_keys,mode+' real metadata uses exact LOCAL row shape')
            if mode=='channel': check('provider.example.invalid' not in rows[0]['url'] and '/live/' in rows[0]['url'] and rows[0]['order']==1,'Actual live URL retains MAIN playback credentials instead of provider source')
            if mode=='movie': check(rows[0]['genre'] is None and rows[0]['date']==0,'Movie list preserves LOCAL null genre and zero date even when metadata exists')
            tail=call({'mode':mode,'cat_id':fixture['categories'][mode],'from':5003,'lenght':9999})[0]
            check(isinstance(tail,list) and [r['id'] for r in tail]==fixture['ids'][mode][5003:],mode+' actual tail page is not truncated to the ordinary 500-row API limit')
            sparse=call({'mode':mode,'cat_id':fixture['sparse'][mode],'from':2,'lenght':1})[0]
            check(isinstance(sparse,list) and [r['id'] for r in sparse]==[fixture['ids'][mode][i] for i in [5003,5005,5007]],mode+' filters sparse category before applying offset')
        movie=call({'mode':'movie','id':str(fixture['ids']['movie'][0])})[0]
        check(movie.get('id')==str(fixture['ids']['movie'][0]) and '/movie/' in movie.get('url','') and 'provider.example.invalid' not in movie.get('url',''),'Actual movie detail retains selector type and safe MAIN playback URL')
        registered_rows=call({'mode':'channel','cat_id':fixture['sparse']['channel'],'from':2,'lenght':1},path='/owned/profile/active')[0]
        check([r['id'] for r in registered_rows]==[fixture['ids']['channel'][i] for i in [5003,5005,5007]],'Registered HTTP dispatcher carries trusted profile through actual PlayerApi sparse paging')
        for body in ['{}','{"json":null}']:
            status,raw,headers=raw_request(body);check(status==200 and raw==b'{"error":"Invalid JSON format"}','Actual missing-envelope JSON preserves plaintext LOCAL HTTP200 error')
        seed('toggle',{'enabled':False})
        denied=call({'mode':'channel','cat_id':fixture['categories']['channel']})[0]
        check(isinstance(denied,dict) and denied.get('status')==101,'Current SQL disabled line is refused before catalog delivery despite previous successful activation')
        seed('toggle',{'enabled':True})
        check(call()[0]==repeat,'Restoring only the owned line flag preserves the original account expiry and device binding')
        after=seed('snapshot')
        check(activated['line']==after['line'],'Real SQL account, expiry, device and connection settings are unchanged after catalog and refusal tests')
        check(before['source_sha']==after['source_sha'] and before['contracts_sha']==after['contracts_sha'],'Actual activation and catalog projection never alter imported source evidence or contracts')
        check(after['line']['max_connections']==2 and after['line']['claimed_mac']=='027500000001' and after['line']['claimed_serial']=='owned-trend-profile','Actual imported connection limit and claimed device remain unchanged')
        print(json.dumps({'trend_profile_http_passed':True,'checks':checks,'real_mysql':True,'real_http':True,'registered_route':True,'production_contacted':False}),flush=True)
    finally:
        if started: server.shutdown()
        server.server_close()
        try: os.killpg(process.pid,signal.SIGTERM)
        except ProcessLookupError: pass
        try: process.wait(timeout=10)
        except subprocess.TimeoutExpired: os.killpg(process.pid,signal.SIGKILL);process.wait(timeout=5)
        log.close()

if __name__=='__main__': main()
