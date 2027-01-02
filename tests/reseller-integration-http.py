"""Real named tokens, roles and narrow API routing on owned local PHP/MySQL."""
import base64
import http.client
import http.server
import json
import os
import pathlib
import re
import secrets
import signal
import shutil
import socket
import ssl
import subprocess
import sys
import threading
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]
checks = 0


def check(condition, label):
    global checks
    if not condition: raise RuntimeError('RESELLER_HTTP: ' + label)
    checks += 1
    print('PASS ' + label, flush=True)


class Bridge(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args): pass
    def do_GET(self): self.forward()
    def do_POST(self): self.forward()
    def do_DELETE(self): self.forward()
    def forward(self):
        size = int(self.headers.get('Content-Length', '0'))
        if size > 65536: self.send_error(413); return
        raw = self.rfile.read(size)
        secure = isinstance(self.connection, ssl.SSLSocket)
        headers = {k:v for k,v in self.headers.items() if k.lower() not in ['connection','content-length','x-horus-public-port',
            'x-horus-public-scheme','x-horus-activation-http-entry','x-forwarded-proto','x-real-ip','x-forwarded-for']}
        headers.update({'X-Horus-Public-Port':str(self.server.server_port), 'X-Horus-Public-Scheme':'https' if secure else 'http',
                        'X-Forwarded-Proto':'https' if secure else 'http','X-Real-IP':self.client_address[0]})
        client = http.client.HTTPConnection('127.0.0.1', self.server.php_port, timeout=20)
        try:
            client.request(self.command,self.path,raw if self.command=='POST' else None,headers)
            response=client.getresponse();body=response.read(1048577)
            self.send_response(response.status)
            for key in ['Content-Type','Cache-Control','X-Content-Type-Options','Location']:
                if response.getheader(key):self.send_header(key,response.getheader(key))
            self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body)
        finally: client.close()


def main():
    work=pathlib.Path(sys.argv[1])
    if not re.fullmatch(r'/tmp/horus-native-trend-[a-f0-9]{12}',str(work)) or work.resolve()!=work:
        raise RuntimeError('OWNED_NATIVE_WORK_REQUIRED')
    manifest=json.loads((work/'runtime.private.json').read_text())
    if manifest.get('work')!=str(work) or manifest.get('production_contacted') is not False or not manifest.get('runtime_live'):
        raise RuntimeError('OWNED_LIVE_FIXTURE_REQUIRED')
    directory=work/'reseller-api'
    def seed(command, data=None):
        result=subprocess.run(['php',str(ROOT/'tests/reseller-integration-seed.php'),command],input=json.dumps(data or {}).encode(),env=os.environ,capture_output=True,timeout=30)
        (work/('reseller-'+command+'.stdout.private.log')).write_bytes(result.stdout)
        (work/('reseller-'+command+'.stderr.private.log')).write_bytes(result.stderr)
        try: output=json.loads(result.stdout.splitlines()[-1])
        except (ValueError,IndexError): output={}
        if result.returncode or not output.get('reseller_seed_ok'):raise RuntimeError('OWNED_RESELLER_SEED_FAILED:'+command)
        return output
    seed('seed');fixture=json.loads((directory/'auth.fixture.private.json').read_text())
    imported_seed=subprocess.run(['php',str(ROOT/'tests/imported-reseller-seed.php')],env=os.environ,capture_output=True,timeout=30)
    (directory/'imported-seed.stdout.private.log').write_bytes(imported_seed.stdout)
    (directory/'imported-seed.stderr.private.log').write_bytes(imported_seed.stderr)
    if imported_seed.returncode or not json.loads(imported_seed.stdout.splitlines()[-1]).get('imported_reseller_seeded'):
        raise RuntimeError('OWNED_IMPORTED_SEED_FAILED')
    imported=json.loads((directory/'fixture.private.json').read_text());before=seed('snapshot')
    env=dict(os.environ);env.pop('PHP_CLI_SERVER_WORKERS',None)
    env['HORUS_MASTER_ACTIVATION_CONFIG']=str(directory/'config.private.json')
    with socket.socket() as probe:probe.bind(('127.0.0.1',0));php_port=probe.getsockname()[1]
    log=(directory/'php.private.log').open('wb')
    process=subprocess.Popen(['php','-d','display_errors=0','-d','log_errors=1','-d','error_log='+str(directory/'errors.private.log'),
        '-S','127.0.0.1:'+str(php_port),str(ROOT/'tests/native-trend-router.php')],env=env,stdin=subprocess.DEVNULL,stdout=log,stderr=subprocess.STDOUT,start_new_session=True)
    servers=[]
    try:
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',php_port),.2):break
            except OSError:
                if process.poll() is not None:raise RuntimeError('OWNED_API_PHP_EXITED')
                time.sleep(.05)
        else:raise RuntimeError('OWNED_API_PHP_TIMEOUT')
        ca=work/'activation-e2e/ca.crt';cert=work/'activation-e2e/server.crt';key=work/'activation-e2e/server.key'
        for secure in [True,False]:
            server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Bridge);server.php_port=php_port;server.daemon_threads=True
            if secure:
                context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);context.load_cert_chain(cert,key)
                server.socket=context.wrap_socket(server.socket,server_side=True)
            threading.Thread(target=server.serve_forever,daemon=True).start();servers.append(server)
        def request(action='me',token='full',method='GET',body=None,path=None,headers=None,secure=True):
            port=servers[0 if secure else 1].server_port
            client=(http.client.HTTPSConnection('127.0.0.1',port,context=ssl.create_default_context(cafile=str(ca)),timeout=20)
                    if secure else http.client.HTTPConnection('127.0.0.1',port,timeout=20))
            values={'Host':'127.0.0.1:'+str(port),'User-Agent':'OwnedResellerApiQA'}
            if token is not None:values['Authorization']='Bearer '+fixture['tokens'].get(token,token)
            if body is not None:values['Content-Type']='application/json'
            values.update(headers or {})
            raw=json.dumps(body,separators=(',',':')).encode() if isinstance(body,dict) else body
            target=path or '/api/reseller/v1'+('?action='+action if method=='GET' else '')
            client.request(method,target,raw,values);response=client.getresponse();payload=response.read(1048577)
            try:data=json.loads(payload)
            except ValueError:data={}
            output=response.status,data,payload,dict(response.getheaders());client.close();return output
        status,data,raw,headers=request()
        check(status==200 and data.get('ok') is True and data['data']['id']==700001 and data['data']['credits']==before['actor_credits'],'Actual TLS API authenticates the named reseller token and returns exact decimal credits')
        check(headers.get('Cache-Control')=='no-store' and b'api_key' not in raw and b'password' not in raw and fixture['tokens']['full'].encode() not in raw,'Actual API response contains no token or account secrets')
        for token in [None,'xct_'+'0'*40,'admin','disabled','expired','wrong_ip']:
            check(request(token=token)[0]==401,'API rejects missing invalid wrong-role disabled expired or wrong-IP token')
        check(request(token=None,headers={'Cookie':'PHPSESSID=owned-cookie'})[0]==401,'Browser session does not replace bearer authentication')
        for token in ['read','lines']:
            check(request(token=token)[0]==200,'Read and line-scoped tokens can inspect their own account')
        status,data,_,_=request(token='other');check(status==200 and data['data']['id']==700002,'Another token resolves its own actor rather than caller-selected ownership')
        check(request(path='/api/reseller/v1?action=me&owner_id=700002')[0]==400,'A caller cannot select another owner')
        check(request(method='POST',body={'action':'issue_codes','package_id':fixture['package_id']},token='read',headers={'Idempotency-Key':'owned-http-request-0001'})[0]==403,'Read-only token cannot reach stock issuance')
        check(request(action='issue_codes')[0]==405,'GET cannot issue stock')
        check(request(method='POST',body=b'{"action":"me","action":"issue_codes"}')[0]==400,'Actual HTTP duplicate JSON action refused')
        check(request(method='POST',body={'action':'me','api_key':fixture['tokens']['full']})[0]==400,'Actual HTTP body credentials cannot override the bearer')
        check(request(path='/api/reseller/v1?action=me&api_key='+fixture['tokens']['full'])[0]==400,'Actual HTTP query credentials cannot override the bearer')
        check(request(method='POST',body=b'action=me',headers={'Content-Type':'application/x-www-form-urlencoded'})[0]==415,'Modern API rejects form payloads')
        check(request(method='POST',body=b'x'*32769)[0]==413,'Actual API enforces its body cap')
        check(request(secure=False,headers={'X-Forwarded-Proto':'https','X-Horus-Public-Scheme':'https'})[0]==403,'Actual plain client cannot spoof a TLS listener')
        check(request(path='/api/reseller/v1/unknown')[0] in [302,404],'Unknown neighboring URL never reaches integration actions')
        status,data,_,_=request(action='capabilities');check(status==200 and data['data']['backend']=='imported_trend_v1' and data['data']['renew'] is False,'API advertises imported stock and honest unavailable operations')
        status,data,_,_=request(action='capabilities',token='read');check(status==200 and data['data']['issue_codes'] is False,'Read-only token capabilities hide issuance')
        status,data,_,_=request(action='packages');check(status==200 and any(p['id']==fixture['package_id'] for p in data['data']),'API lists only server-approved package DTOs')
        package=next(p for p in data['data'] if p['id']==fixture['package_id'])
        status,data,_,_=request(path='/api/reseller/v1?action=codes&search='+imported['codes']['owned']['code']);check(status==200 and [r['code'] for r in data['data']['items']]==[imported['codes']['owned']['code']],'Imported list uses verified native ownership rather than raw legacy owner')
        status,data,_,_=request(path='/api/reseller/v1?action=codes&search='+imported['codes']['other']['code']);check(status==200 and data['data']['items']==[],'Reseller cannot search another reseller stock')
        status,data,_,_=request(action='codes',token='other');check(status==200 and [r['code'] for r in data['data']['items']]==[imported['codes']['other']['code']],'Other reseller sees only its own imported stock')
        issued_body={'action':'issue_codes','package_id':fixture['package_id'],'quantity':2}
        idem={'Idempotency-Key':'owned-http-purchase-'+secrets.token_hex(8)}
        status,data,_,_=request(method='POST',body=issued_body,headers=idem);issued=data.get('data',{})
        check(status==200 and len(issued.get('codes',[]))==2 and issued['quantity']==2 and issued['replayed'] is False,'Actual HTTP issue creates two canonical imported stock records')
        check(issued['total_cost']==format(float(package['official_cost'])*2,'.4f') and issued['balance']==format(float(before['actor_credits'])-float(issued['total_cost']),'.4f'),'Actual issue charges exactly the approved package price')
        status,data,_,_=request(method='POST',body=issued_body,headers=idem);replayed=data.get('data',{})
        check(status==200 and replayed['replayed'] is True and replayed['codes']==issued['codes'] and replayed['balance']==issued['balance'],'Retry reuses the same receipt and never charges or creates twice')
        check(request(method='POST',body=dict(issued_body,quantity=3),headers=idem)[0]==409,'Reusing idempotency key for different input is refused')
        check(request(method='POST',body=dict(issued_body,package_id=2147483647),headers={'Idempotency-Key':'owned-http-forbidden-0001'})[0]==403,'Unapproved package never creates stock')
        check(request(method='POST',body=dict(issued_body,owner_id=700002),headers={'Idempotency-Key':'owned-http-owner-0001'})[0]==400,'Issuance cannot target a caller-selected owner')
        code=issued['codes'][0]['code'];frame=seed('wire_request',{'code':code})['frame']
        status,_,binary,_=request(method='POST',body={'json':frame},token=None,path='/api/active')
        (directory/'legacy-response.private.bin').write_bytes(binary)
        inspection=seed('inspect_response',{'body_base64':base64.b64encode(binary).decode()})
        safe=inspection.get('decoded') or {}
        check(status==200 and safe.get('status')=='ACTIVE','Issued code reaches old Trend activation [HTTP '+str(status)+', status '+str(safe.get('status'))+', error '+str(safe.get('error_code') or inspection.get('plain_error'))+']')
        expected=seed('expected_active',{'code':code})
        check(status==200 and binary==base64.b64decode(expected['binary_base64']) and expected['max_connections']==package['max_connections'],'An API-issued code activates through the unchanged old Trend client endpoint and connection limit')
        status,_,repeat,_=request(method='POST',body={'json':frame},token=None,path='/api/active')
        check(status==200 and repeat==binary,'Old Trend replay preserves the same account and expiry')
        after=seed('snapshot');check(all(before[key]==after[key] for key in ['users','codes','lines','other_credits']),'Read and refusal tests preserve all existing business records and balances')
        check(all(before[table]==after[table] for table in ['horus_migration_code_records','horus_migration_code_bindings','horus_master_activation_contracts']),'All pre-existing imported evidence and contracts stay byte-for-byte unchanged')
        indexer=pathlib.Path(manifest['app'])/'deployment/reseller_api_index.php'
        shutil.copyfile(ROOT/'deployment/reseller_api_index.php',indexer)
        result=subprocess.run(['php',str(indexer),'--batches=1','--batch-size=1','--pause-ms=0'],env=env,capture_output=True,timeout=20)
        (directory/'indexer.stdout.private.log').write_bytes(result.stdout);(directory/'indexer.stderr.private.log').write_bytes(result.stderr)
        check(result.returncode==0 and json.loads(result.stdout)=={'batch':1,'index_complete':True},'Actual bounded MAIN index CLI boots and reports only safe progress')
        print(json.dumps({'reseller_integration_http_passed':True,'checks':checks,'real_mysql':True,'real_tls':True,'production_contacted':False}),flush=True)
    finally:
        for server in servers:server.shutdown();server.server_close()
        try:os.killpg(process.pid,signal.SIGTERM)
        except ProcessLookupError:pass
        try:process.wait(timeout=10)
        except subprocess.TimeoutExpired:os.killpg(process.pid,signal.SIGKILL);process.wait(timeout=5)
        log.close()


if __name__=='__main__':main()
