"""Small real MySQL/Redis native bootstrap for the optional reseller service only."""
from __future__ import annotations
import importlib.util,json,os,pathlib,pwd,secrets,shutil,signal,socket,subprocess,time

ROOT=pathlib.Path(__file__).resolve().parents[1]

def main():
    if os.name!='posix':raise RuntimeError('Linux disposable Unix-socket fixture required')
    for command in ['php','mariadb','mariadbd','mariadb-install-db','redis-server']:
        if not shutil.which(command):raise RuntimeError('Missing local dependency: '+command)
    spec=importlib.util.spec_from_file_location('native_copy',ROOT/'tests/native-trend-mysql.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
    os.umask(0o077);work=pathlib.Path('/tmp')/('horus-native-trend-'+secrets.token_hex(6));work.mkdir(mode=0o700);app=work/'xcvm-independent-lab';state=app/'state';state.mkdir(mode=0o700,parents=True);processes=[];handles=[];success=False
    env=dict(os.environ)
    for name in ['HORUS_MASTER_ACTIVATION_CONFIG','MYSQL_PWD','MYSQL_HOST','MYSQL_TCP_PORT']:env.pop(name,None)
    def log(name):
        handle=(work/name).open('xb');handles.append(handle);return handle
    def php(name):
        result=subprocess.run(['php',str(ROOT/'tests'/name)],env=env,capture_output=True,timeout=180)
        (work/(name+'.stdout.private.log')).write_bytes(result.stdout);(work/(name+'.stderr.private.log')).write_bytes(result.stderr)
        expected='seeded' if name=='native-trend-seed.php' else 'imported_reseller_api_passed'
        try:receipt=json.loads(result.stdout.decode().splitlines()[-1])
        except (ValueError,IndexError):receipt={}
        if result.returncode or receipt.get(expected) is not True:raise RuntimeError('Owned fixture failed: '+name+' (diagnostics retained privately)')
        print(json.dumps(receipt),flush=True)
    try:
        print('Copying public source for an isolated reseller test database.',flush=True);module.copy_public(ROOT/'panel/src',app/'panel/src');module.copy_public(ROOT/'runtime',app/'runtime');(app/'deployment').mkdir(mode=0o700);shutil.copyfile(ROOT/'deployment/repository.json',app/'deployment/repository.json');home=app/'panel/src'
        (home/'bin/install').mkdir(mode=0o700,parents=True,exist_ok=True);shutil.copyfile(ROOT/'panel/src/bin/install/database.sql',home/'bin/install/database.sql')
        for relative in ['tmp/crons','tmp/cache/lines','tmp/cache/streams','tmp/cache/series','tmp/logs','tmp/signals','tmp/player','tmp/flood','tmp/sessions','storage','content','backups','config']:(home/relative).mkdir(mode=0o700,parents=True,exist_ok=True)
        (home/'tmp/crontab').write_text('owned-reseller-test\n');user=pwd.getpwuid(os.geteuid()).pw_name;sock=work/'mysql.sock'
        subprocess.run(['mariadb-install-db','--no-defaults','--datadir='+str(work/'data'),'--user='+user,'--auth-root-authentication-method=normal','--skip-test-db'],stdout=log('mysql-install.private.log'),stderr=subprocess.STDOUT,check=True,timeout=90)
        database=subprocess.Popen(['mariadbd','--no-defaults','--datadir='+str(work/'data'),'--socket='+str(sock),'--pid-file='+str(work/'mysql.pid'),'--user='+user,'--skip-networking','--skip-log-bin','--event-scheduler=OFF','--local-infile=0','--innodb-buffer-pool-size=64M','--innodb-log-file-size=16M','--max-connections=16','--log-error='+str(work/'mysql.private.log')],stdin=subprocess.DEVNULL,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True);processes.append(database);client=['mariadb','--no-defaults','--protocol=socket','--socket='+str(sock),'-u','root']
        deadline=time.monotonic()+40
        while time.monotonic()<deadline:
            if database.poll() is not None:raise RuntimeError('Owned database exited')
            if sock.exists() and subprocess.run(client+['-e','SELECT 1'],capture_output=True,timeout=3).returncode==0:break
            time.sleep(.1)
        else:raise RuntimeError('Owned MySQL timeout')
        subprocess.run(client+['-e','CREATE DATABASE native_trend_qa CHARACTER SET utf8mb4'],capture_output=True,check=True)
        with (home/'bin/install/database.sql').open('rb') as source:subprocess.run(client+['native_trend_qa'],stdin=source,capture_output=True,check=True,timeout=90)
        redis=subprocess.Popen(['redis-server','--port','0','--unixsocket',str(work/'redis.sock'),'--unixsocketperm','700','--save','','--appendonly','no'],stdin=subprocess.DEVNULL,stdout=log('redis.private.log'),stderr=subprocess.STDOUT,start_new_session=True);processes.append(redis)
        deadline=time.monotonic()+10
        while not (work/'redis.sock').exists():
            if redis.poll() is not None or time.monotonic()>deadline:raise RuntimeError('Owned Redis timeout')
            time.sleep(.1)
        with socket.socket() as probe:probe.bind(('127.0.0.1',0));port=probe.getsockname()[1]
        env.update(XCVM_LAB_STATE=str(state),HORUS_NATIVE_TREND_WORK=str(work),HORUS_NATIVE_TREND_APP=str(app),HORUS_NATIVE_TREND_SOCKET=str(sock),HORUS_NATIVE_TREND_DATABASE='native_trend_qa',HORUS_NATIVE_TREND_HTTP_PORT=str(port))
        (work/'runtime.private.json').write_text(json.dumps({'work':str(work),'app':str(app),'socket':str(sock),'database':'native_trend_qa','production_contacted':False}))
        php('native-trend-seed.php')
        # Freeze this narrow source immediately before the first service test;
        # the public vendor/bootstrap copy can take longer on a Windows mount.
        shutil.copyfile(ROOT/'panel/src/Domain/User/ImportedResellerApi.php',home/'Domain/User/ImportedResellerApi.php')
        php('imported-reseller-api.php')
        indexer=app/'deployment/reseller_api_index.php';shutil.copyfile(ROOT/'deployment/reseller_api_index.php',indexer)
        index_env=dict(env,HORUS_MASTER_ACTIVATION_CONFIG=str(work/'reseller-api/config.private.json'))
        indexed=subprocess.run(['php',str(indexer),'--batches=1','--batch-size=1','--pause-ms=0'],env=index_env,capture_output=True,timeout=30)
        (work/'index-cli.stdout.private.log').write_bytes(indexed.stdout);(work/'index-cli.stderr.private.log').write_bytes(indexed.stderr)
        try:index_receipt=json.loads(indexed.stdout.decode().splitlines()[-1])
        except (ValueError,IndexError):index_receipt={}
        if indexed.returncode or set(index_receipt)!={'batch','index_complete'} or index_receipt.get('batch')!=1 or index_receipt.get('index_complete') is not True:raise RuntimeError('Owned index CLI smoke failed')
        print(json.dumps({'imported_reseller_index_cli_passed':True,'bounded_batch':1,'sensitive_output':False}),flush=True);success=True
    finally:
        for process in reversed(processes):
            try:os.killpg(process.pid,signal.SIGTERM)
            except ProcessLookupError:pass
            try:process.wait(timeout=15)
            except subprocess.TimeoutExpired:os.killpg(process.pid,signal.SIGKILL);process.wait(timeout=5)
        for handle in handles:handle.close()
        if success:
            if work.parent!=pathlib.Path('/tmp') or work.resolve()!=work or work.is_symlink():raise RuntimeError('Unsafe owned cleanup target')
            shutil.rmtree(work)
        else:print('Owned services stopped; private diagnostics retained at '+str(work),flush=True)

if __name__=='__main__':main()
