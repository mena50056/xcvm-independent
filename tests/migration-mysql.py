"""Disposable private-socket MariaDB; never connects to a system/customer service."""
import pathlib,tempfile,subprocess,os,pwd,time,json,shutil,sys
ROOT=pathlib.Path(__file__).resolve().parents[1]
master_only=sys.argv[1:]==['--master-only']
if sys.argv[1:] and not master_only:raise RuntimeError('Unknown test selection')
with tempfile.TemporaryDirectory(prefix='horus-migration-mysql-') as temp:
    work=pathlib.Path(temp);work.chmod(0o700);data=work/'data';sock=work/'mysql.sock';user=pwd.getpwuid(os.geteuid()).pw_name
    with (work/'install.log').open('wb') as log:subprocess.run(['mariadb-install-db','--no-defaults','--datadir='+str(data),'--user='+user,'--auth-root-authentication-method=normal','--skip-test-db'],stdout=log,stderr=log,check=True,timeout=60)
    process=subprocess.Popen(['mariadbd','--no-defaults','--datadir='+str(data),'--socket='+str(sock),'--pid-file='+str(work/'mysql.pid'),'--skip-networking','--user='+user,'--innodb-buffer-pool-size=64M','--log-error='+str(work/'mysql.log'),'--skip-log-bin'],stdin=subprocess.DEVNULL,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    client=['mariadb','--no-defaults','--socket='+str(sock),'-u','root']
    try:
        for _ in range(100):
            if process.poll() is not None:raise RuntimeError('Disposable database failed to start')
            if sock.exists() and subprocess.run(client+['-e','SELECT 1'],capture_output=True).returncode==0:break
            time.sleep(.1)
        else:raise RuntimeError('Disposable database readiness timeout')
        for profile in ([] if master_only else ['horus','xcvm','xui','xtream']):
            name='migration_qa_'+profile;subprocess.run(client+['-e','CREATE DATABASE `'+name+'` CHARACTER SET utf8mb4'],check=True,capture_output=True)
            with (ROOT/'panel/src/bin/install/database.sql').open('rb') as schema:subprocess.run(client+[name],stdin=schema,check=True,capture_output=True,timeout=30)
            env=dict(os.environ,HORUS_MIGRATION_TEST_SOCKET=str(sock),HORUS_MIGRATION_TEST_DATABASE=name)
            result=subprocess.run(['php',str(ROOT/'tests/migration-conversion.php'),profile],env=env,text=True,capture_output=True,timeout=60)
            if result.returncode:print(result.stdout+'\n'+result.stderr,flush=True);raise RuntimeError('Conversion test failed: '+profile)
            print('PASS real MariaDB conversion: '+profile,flush=True)
        name='migration_qa_master';subprocess.run(client+['-e','CREATE DATABASE `'+name+'` CHARACTER SET utf8mb4'],check=True,capture_output=True)
        with (ROOT/'panel/src/bin/install/database.sql').open('rb') as schema:subprocess.run(client+[name],stdin=schema,check=True,capture_output=True,timeout=30)
        master_env=dict(os.environ,HORUS_MIGRATION_TEST_SOCKET=str(sock),HORUS_MIGRATION_TEST_DATABASE=name)
        master=subprocess.run(['php',str(ROOT/'tests/migration-master.php')],env=master_env,text=True,capture_output=True,timeout=120)
        if master.returncode:print(master.stdout+'\n'+master.stderr,flush=True);raise RuntimeError('Master conversion test failed')
        print(master.stdout,flush=True)
        episode=subprocess.run(['php',str(ROOT/'tests/migration-episode-evidence.php')],env=master_env,text=True,capture_output=True,timeout=30)
        if episode.returncode:print(episode.stdout+'\n'+episode.stderr,flush=True);raise RuntimeError('Explicit episode evidence test failed')
        print(episode.stdout,flush=True)
        records_name='migration_qa_master_records';subprocess.run(client+['-e','CREATE DATABASE `'+records_name+'` CHARACTER SET utf8mb4'],check=True,capture_output=True)
        with (ROOT/'panel/src/bin/install/database.sql').open('rb') as schema:subprocess.run(client+[records_name],stdin=schema,check=True,capture_output=True,timeout=30)
        records_env=dict(os.environ,HORUS_MIGRATION_TEST_SOCKET=str(sock),HORUS_MIGRATION_TEST_DATABASE=records_name)
        records=subprocess.run(['php',str(ROOT/'tests/migration-master-records.php')],env=records_env,text=True,capture_output=True,timeout=60)
        if records.returncode:print(records.stdout+'\n'+records.stderr,flush=True);raise RuntimeError('Lossless Master source records test failed')
        print(records.stdout,flush=True)
        for pure in ['migration-master-policy.php','migration-master-request.php','master-catalog-admission.php']:
            result=subprocess.run(['php',str(ROOT/'tests'/pure)],text=True,capture_output=True,timeout=60)
            if result.returncode:print(result.stdout+'\n'+result.stderr,flush=True);raise RuntimeError('Master compatibility pure test failed: '+pure)
            print(result.stdout,flush=True)
        activation_name='migration_qa_master_activation';subprocess.run(client+['-e','CREATE DATABASE `'+activation_name+'` CHARACTER SET utf8mb4'],check=True,capture_output=True)
        with (ROOT/'panel/src/bin/install/database.sql').open('rb') as schema:subprocess.run(client+[activation_name],stdin=schema,check=True,capture_output=True,timeout=30)
        activation_env=dict(os.environ,HORUS_MIGRATION_TEST_SOCKET=str(sock),HORUS_MIGRATION_TEST_DATABASE=activation_name)
        for fixture in ['migration-master-activation.php','migration-master-legacy.php']:
            result=subprocess.run(['php',str(ROOT/'tests'/fixture)],env=activation_env,text=True,capture_output=True,timeout=120)
            if result.returncode:print(result.stdout+'\n'+result.stderr,flush=True);raise RuntimeError('Master compatibility MySQL test failed: '+fixture)
            print(result.stdout,flush=True)
        if master_only:sys.exit(0)
        result=subprocess.run(['php',str(ROOT/'tests/migration-center.php')],env=env,text=True,capture_output=True,timeout=60)
        if result.returncode:print(result.stdout+'\n'+result.stderr,flush=True);raise RuntimeError('MAIN-local coordinator test failed')
        print(result.stdout,flush=True)
        subprocess.run([sys.executable,str(ROOT/'tests/migration-http.py')],env=env,check=True,timeout=300)
        print(json.dumps({'all_four_profiles_passed':True,'private_socket_only':True,'production_touched':False}))
    finally:
        process.terminate()
        try:process.wait(timeout=15)
        except subprocess.TimeoutExpired:process.kill();process.wait(timeout=5)
