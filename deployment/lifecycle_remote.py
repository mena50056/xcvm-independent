"""Fixed customer-MAIN lifecycle actions. Never invoked in a graphical PHP request."""
import argparse, fcntl, hashlib, importlib.util, ipaddress, json, os, pathlib, pwd, re, shutil, signal, subprocess, sys, tarfile, time
# This file is also copied beside its verified platform helper for SSH preflight.
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
from platforms import host as host_platform
ROOT=pathlib.Path('/opt/horus_xc')
REPOSITORY='mena50056/xcvm-independent'

def main_certificate(root=ROOT):
    # Public IP TLS renewal publishes its active chain separately from the
    # initial installation certificate, which remains in use for local identity.
    public=root/'tls/public-server.crt'
    return (public if public.is_file() else root/'tls/server.crt').read_text()

def server_lock(directory,timeout=30):
    lock=(directory/'server.lock').open('a');os.chmod(directory/'server.lock',0o600);deadline=time.monotonic()+timeout
    while True:
        try:fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB);return lock
        except BlockingIOError:
            if time.monotonic()>=deadline:lock.close();raise ValueError('BUSY')
            time.sleep(.1)

def run(argv, **options):
    return subprocess.run(list(map(str,argv)),check=True,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=options.pop('timeout',90),**options).stdout

def atomic(path,data):
    path=pathlib.Path(path);tmp=path.with_name(path.name+'.new');
    with tmp.open('w') as f:os.chmod(tmp,0o600);json.dump(data,f);f.flush();os.fsync(f.fileno())
    tmp.replace(path)
    directory=os.open(path.parent,os.O_RDONLY|os.O_DIRECTORY)
    try:os.fsync(directory)
    finally:os.close(directory)

def php(code, root=ROOT):
    boot="putenv('XCVM_LAB_STATE="+str(root)+"/.runtime-state/main');require '"+str(root)+"/runtime/bootstrap.php';require '"+str(root)+"/panel/src/bootstrap.php';XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);"
    return json.loads(run([root/'panel/src/bin/php/bin/php','-c',root/'php.ini','-r',boot+code],env=dict(os.environ,PHP_INI_SCAN_DIR=''),timeout=120))

def inspect(ip):
    try:platform=host_platform()
    except (OSError,ValueError):raise ValueError('OS_UNSUPPORTED') from None
    if os.geteuid()!=0:raise ValueError('OS_UNSUPPORTED')
    interfaces=json.loads(run(['ip','-j','-4','address']));assigned=[x['local'] for i in interfaces for x in i.get('addr_info',[]) if x.get('family')=='inet']
    if ip not in assigned:raise ValueError('INVALID_SERVER')
    if any(pathlib.Path(p).exists() for p in ['/opt/horus-ui','/etc/horus-ui','/opt/horus_proxy']):raise ValueError('SERVER_ADDRESS_NOT_ALLOWED')
    info={'os':platform['label'],'platform':platform['platform'],'installed':False,'free_bytes':shutil.disk_usage('/opt').free,'summary':'سيرفر جديد'}
    if ROOT.exists() or ROOT.is_symlink():
        if ROOT.is_symlink() or json.loads((ROOT/'installed.json').read_text()).get('role')!='main' or json.loads((ROOT/'installed.json').read_text()).get('repository')!=REPOSITORY:raise ValueError('FRESH_SERVER_REQUIRED')
        data=php("$p=XC_VM::db_connect();echo json_encode(['instance'=>XC_VM::install_id(),'streams'=>(int)$p->query('SELECT COUNT(*) FROM streams')->fetchColumn(),'lines'=>(int)$p->query('SELECT COUNT(*) FROM `lines`')->fetchColumn()]);")
        info.update(data,installed=True,summary=str(data['streams'])+' قناة / محتوى، '+str(data['lines'])+' اشتراك')
        release=json.loads((ROOT/'release.json').read_text());binary=ROOT/'runtime/bin/horus-management'
        info['runtime_ready']=release.get('management_profile')=='hosted-full' and (ROOT/'runtime/ui-main/worker.php').is_file() and binary.is_file() and hashlib.sha256(binary.read_bytes()).hexdigest()==release.get('runtime_sha256',{}).get('runtime/bin/horus-management')
        owner=ROOT/'.runtime-state/main/control-owner.json'
        if owner.is_file():info['owner']=json.loads(owner.read_text())
    else:
        markers=['/home/horus_xc','/home/xc_vm','/opt/xcvm-independent-lab','/home/xui','/home/xtreamcodes','/var/lib/mysql/xcvm_lab_main']
        if any(pathlib.Path(p).exists() or pathlib.Path(p).is_symlink() for p in markers):raise ValueError('FRESH_SERVER_REQUIRED')
        if subprocess.run(['id','xcvm_lab'],capture_output=True).returncode==0 or run(['ss','-H','-lnt','( sport = :80 or sport = :443 or sport = :3306 or sport = :6379 or sport = :18080 )']).strip():raise ValueError('FRESH_SERVER_REQUIRED')
    return info

def units():
    return [p for p in pathlib.Path('/etc/systemd/system').glob('*') if p.is_file() and re.fullmatch(r'(?:xcvm-(?:independent-[a-z0-9-]+|assistant-install|main-ip-tls)|horus-main-management)\.(?:service|timer)',p.name)]

def dedicated():
    databases=set(run(['mariadb','--batch','--skip-column-names','-e','SHOW DATABASES']).decode().split())
    if databases-{'information_schema','mysql','performance_schema','sys','xcvm_lab_main','xcvm_lab_migrate'}:raise ValueError('DEDICATED_SERVER_REQUIRED')
    sites=pathlib.Path('/etc/nginx/sites-enabled')
    if sites.exists() and any(p.name not in ['default','xcvm-independent'] for p in sites.iterdir()):raise ValueError('DEDICATED_SERVER_REQUIRED')

def stage_package(work,expected):
    archive=work/'main.tar.gz'
    if hashlib.sha256(archive.read_bytes()).hexdigest()!=expected:raise ValueError('PACKAGE_UNAVAILABLE')
    stage=work/'stage'
    if stage.exists():return stage
    with tarfile.open(archive) as bundle:
        for member in bundle:
            p=pathlib.PurePosixPath(member.name)
            if p.is_absolute() or '..' in p.parts or not member.isfile():raise ValueError('PACKAGE_UNAVAILABLE')
        metadata=json.load(bundle.extractfile('release.json'))
        if metadata.get('role')!='main' or metadata.get('repository')!=REPOSITORY or metadata.get('management_profile')!='hosted-full':raise ValueError('PACKAGE_UNAVAILABLE')
        stage.mkdir(mode=0o700);bundle.extractall(stage)
    sys.path.insert(0,str(stage/'deployment'))
    from install import validate_runtime
    with tarfile.open(archive) as bundle:validate_runtime(bundle,metadata)
    return stage

def backup_and_clear(work,expected_instance):
    info=inspect(json.loads((work/'options.json').read_text())['ip'])
    if not info['installed'] or info.get('instance')!=expected_instance:raise ValueError('CURRENT_MAIN_REQUIRED')
    dedicated();backup=work/'backup';backup.mkdir(mode=0o700,exist_ok=True)
    if not (backup/'prepared.json').exists():
        for db in ['xcvm_lab_main','xcvm_lab_migrate']:
            dest=backup/(db+'.sql')
            with dest.open('xb') as output:
                subprocess.run(['mariadb-dump','--single-transaction','--quick','--skip-lock-tables','--hex-blob','--default-character-set=utf8mb4',db],stdout=output,stderr=subprocess.PIPE,check=True,timeout=600);output.flush();os.fsync(output.fileno())
            if dest.stat().st_size==0:raise ValueError('BACKUP_FAILED')
        user=pwd.getpwnam('xcvm_lab')
        ddl=run(['mariadb','--batch','--skip-column-names','-e',"SHOW CREATE USER 'xcvm_lab'@'localhost'"]).decode().strip().split('\t')[-1]
        grants=run(['mariadb','--batch','--skip-column-names','-e',"SHOW GRANTS FOR 'xcvm_lab'@'localhost'"]).decode().splitlines()
        # Refuse to reset an account that also manages unrelated databases.
        if any(not ('`xcvm_lab_main`.' in g or '`xcvm_lab_migrate`.' in g or 'GRANT USAGE ON *.*' in g) for g in grants):raise ValueError('DEDICATED_SERVER_REQUIRED')
        names=[str(p) for p in units()];snapshot={'uid':user.pw_uid,'gid':user.pw_gid,'user_sql':ddl,'grants':grants,'units':names,'hashes':{p.name:hashlib.sha256(p.read_bytes()).hexdigest() for p in backup.glob('*.sql')}}
        for name in names:
            source=pathlib.Path(name);target=backup/'system'/source.relative_to('/');target.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(source,target)
        for name in ['/etc/nginx/sites-available/xcvm-independent','/etc/nginx/horus-management.conf']:
            source=pathlib.Path(name)
            if source.is_file():target=backup/'system'/source.relative_to('/');target.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(source,target)
        redis=pathlib.Path('/var/lib/redis/dump.rdb')
        run(['redis-cli','SAVE'])
        if redis.is_file():shutil.copy2(redis,backup/'redis.rdb')
        atomic(backup/'prepared.json',snapshot)
    snapshot=json.loads((backup/'prepared.json').read_text())
    for link in ['/home/horus_xc','/home/xc_vm']:
        path=pathlib.Path(link)
        if (path.exists() or path.is_symlink()) and (not path.is_symlink() or path.resolve() not in [ROOT,ROOT/'panel/src']):raise ValueError('DEDICATED_SERVER_REQUIRED')
    for name,digest in snapshot['hashes'].items():
        if hashlib.sha256((backup/name).read_bytes()).hexdigest()!=digest:raise ValueError('BACKUP_FAILED')
    if not (backup/'old-root').exists():
        # Resolve chained legacy aliases while their targets still exist.
        aliases=[pathlib.Path(p) for p in ['/home/horus_xc','/home/xc_vm'] if pathlib.Path(p).is_symlink()]
        atomic(backup/'mutation-started.json',{'at':time.time()})
        for name in snapshot['units']:subprocess.run(['systemctl','stop',pathlib.Path(name).name],capture_output=True,timeout=90)
        run(['systemctl','stop','nginx','redis-server'],timeout=90)
        # Refresh the data snapshot after application writers have stopped. The
        # initial verified snapshot already exists before any service is stopped.
        for db in ['xcvm_lab_main','xcvm_lab_migrate']:
            dest=backup/(db+'.sql');temp=backup/(db+'.sql.final')
            with temp.open('wb') as output:
                subprocess.run(['mariadb-dump','--single-transaction','--quick','--skip-lock-tables','--hex-blob','--default-character-set=utf8mb4',db],stdout=output,stderr=subprocess.PIPE,check=True,timeout=600);output.flush();os.fsync(output.fileno())
            if temp.stat().st_size==0:raise ValueError('BACKUP_FAILED')
            temp.replace(dest)
        snapshot['hashes']={p.name:hashlib.sha256(p.read_bytes()).hexdigest() for p in backup.glob('*.sql')};atomic(backup/'prepared.json',snapshot)
        if ROOT.resolve()!=pathlib.Path('/opt/horus_xc') or ROOT.is_symlink():raise ValueError('CURRENT_MAIN_REQUIRED')
        ROOT.rename(backup/'old-root')
        run(['mariadb','-e',"DROP DATABASE IF EXISTS xcvm_lab_main; DROP DATABASE IF EXISTS xcvm_lab_migrate; DROP USER IF EXISTS 'xcvm_lab'@'localhost';"])
        run(['systemctl','stop','mariadb'],timeout=90)
        for p in aliases:p.unlink()
        for name in snapshot['units']:pathlib.Path(name).unlink(missing_ok=True)
        run(['userdel','xcvm_lab']);subprocess.run(['groupdel','xcvm_lab'],capture_output=True)
        # Only the dedicated MAIN's Redis database is cleared, after its snapshot.
        run(['systemctl','start','redis-server']);run(['redis-cli','FLUSHDB']);run(['redis-cli','SAVE']);run(['systemctl','stop','redis-server'])
        run(['systemctl','daemon-reload'])
    return backup

def rollback(work):
    backup=work/'backup';snapshot=json.loads((backup/'prepared.json').read_text());old=backup/'old-root'
    for name,digest in snapshot['hashes'].items():
        if hashlib.sha256((backup/name).read_bytes()).hexdigest()!=digest:raise ValueError('ROLLBACK_FAILED')
    if not old.exists() and (backup/'restoring.json').exists() and ROOT.is_dir() and not ROOT.is_symlink():ROOT.rename(old)
    if not old.exists() and ROOT.is_dir() and not ROOT.is_symlink():
        # Stopping services failed before the root or database was replaced.
        run(['systemctl','start','mariadb','redis-server','nginx'],timeout=90)
        for name in snapshot['units']:run(['systemctl','start',pathlib.Path(name).name],timeout=90)
        if inspect(json.loads((work/'options.json').read_text())['ip']).get('instance')!=json.loads((work/'options.json').read_text())['instance']:raise ValueError('ROLLBACK_FAILED')
        return
    if not old.is_dir() or old.is_symlink():raise ValueError('ROLLBACK_FAILED')
    for p in units():subprocess.run(['systemctl','stop',p.name],capture_output=True,timeout=90)
    subprocess.run(['systemctl','stop','nginx','redis-server'],capture_output=True,timeout=90)
    if ROOT.exists():
        if ROOT.is_symlink():raise ValueError('ROLLBACK_FAILED')
        failed=work/('failed-install-'+str(time.time_ns()));ROOT.rename(failed)
    if subprocess.run(['id','xcvm_lab'],capture_output=True).returncode==0:run(['userdel','xcvm_lab'])
    subprocess.run(['groupdel','xcvm_lab'],capture_output=True)
    run(['groupadd','-g',str(snapshot['gid']),'xcvm_lab']);run(['useradd','--system','-u',str(snapshot['uid']),'-g','xcvm_lab','--home-dir',str(ROOT),'--shell','/usr/sbin/nologin','xcvm_lab'])
    atomic(backup/'restoring.json',{'at':time.time()});old.rename(ROOT)
    sys.path.insert(0,str(ROOT/'deployment'));from ensure_horus_home import ensure_home
    # A partial fresh installer may have recreated these same managed aliases.
    ensure_home();run(['systemctl','start','mariadb'])
    statements="DROP USER IF EXISTS 'xcvm_lab'@'localhost'; "+snapshot['user_sql']+'; '+ '; '.join(snapshot['grants'])+';'
    run(['mariadb'],input=statements.encode())
    for db in ['xcvm_lab_main','xcvm_lab_migrate']:
        run(['mariadb','-e','DROP DATABASE IF EXISTS `'+db+'`; CREATE DATABASE `'+db+'` CHARACTER SET utf8mb4;'])
        with (backup/(db+'.sql')).open('rb') as sql:run(['mariadb','--binary-mode',db],stdin=sql,timeout=600)
    for p in (backup/'system').rglob('*'):
        if p.is_file():target=pathlib.Path('/')/p.relative_to(backup/'system');target.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(p,target)
    if (backup/'redis.rdb').is_file():shutil.copy2(backup/'redis.rdb','/var/lib/redis/dump.rdb');shutil.chown('/var/lib/redis/dump.rdb',user='redis',group='redis')
    run(['systemctl','daemon-reload']);run(['systemctl','start','redis-server','nginx'])
    for name in snapshot['units']:run(['systemctl','start',pathlib.Path(name).name],timeout=90)
    info=inspect(json.loads((work/'options.json').read_text())['ip'])
    if info.get('instance')!=json.loads((work/'options.json').read_text())['instance']:raise ValueError('ROLLBACK_FAILED')

def cleanup_fresh(work):
    """Quarantine only this job's partial, previously empty MAIN installation."""
    if not (work/'install-begun.json').exists() or not ROOT.exists():return
    expected=json.loads((work/'stage/release.json').read_text())
    if ROOT.is_symlink() or not (ROOT/'release.json').is_file():raise ValueError('RECOVERY_REQUIRED')
    actual=json.loads((ROOT/'release.json').read_text())
    if actual.get('repository')!=REPOSITORY or actual.get('role')!='main' or actual.get('source_sha256')!=expected.get('source_sha256'):raise ValueError('RECOVERY_REQUIRED')
    for p in units():subprocess.run(['systemctl','stop',p.name],capture_output=True,timeout=90)
    subprocess.run(['systemctl','stop','nginx','redis-server'],capture_output=True,timeout=90)
    if shutil.which('mariadb') and pathlib.Path('/var/lib/mysql/mysql').is_dir():
        run(['systemctl','start','mariadb']);dedicated();run(['mariadb','-e',"DROP DATABASE IF EXISTS xcvm_lab_main; DROP DATABASE IF EXISTS xcvm_lab_migrate; DROP USER IF EXISTS 'xcvm_lab'@'localhost';"]);run(['systemctl','stop','mariadb'])
    aliases=[]
    for name in ['/home/horus_xc','/home/xc_vm']:
        link=pathlib.Path(name)
        if link.is_symlink() and link.resolve() in [ROOT,ROOT/'panel/src']:aliases.append(link)
        elif link.exists() or link.is_symlink():raise ValueError('RECOVERY_REQUIRED')
    for link in aliases:link.unlink()
    for p in units():p.unlink()
    site=pathlib.Path('/etc/nginx/sites-available/xcvm-independent');enabled=pathlib.Path('/etc/nginx/sites-enabled/xcvm-independent')
    if enabled.is_symlink() and enabled.resolve()==site:enabled.unlink()
    if site.is_file():
        if str(ROOT) not in site.read_text():raise ValueError('RECOVERY_REQUIRED')
        site.rename(work/'failed-nginx-site.conf')
    management_conf=pathlib.Path('/etc/nginx/horus-management.conf')
    if management_conf.is_file():management_conf.rename(work/'failed-management.conf')
    ROOT.rename(work/('failed-fresh-'+str(time.time_ns())))
    if subprocess.run(['id','xcvm_lab'],capture_output=True).returncode==0:run(['userdel','xcvm_lab'])
    subprocess.run(['groupdel','xcvm_lab'],capture_output=True)
    if shutil.which('redis-cli') and pathlib.Path('/etc/redis/redis.conf').is_file():
        run(['systemctl','start','redis-server']);run(['redis-cli','FLUSHDB']);run(['redis-cli','SAVE']);run(['systemctl','stop','redis-server'])
    run(['systemctl','daemon-reload'])

def repair_package_manager():
    # A power loss during a previous fresh job can leave dpkg unpacked. Repair
    # that state before retrying on the otherwise empty dedicated server.
    if run(['dpkg','--audit']).strip():
        environment=dict(os.environ,DEBIAN_FRONTEND='noninteractive',NEEDRESTART_MODE='l',APT_LISTCHANGES_FRONTEND='none')
        result=subprocess.run(['dpkg','--configure','-a'],capture_output=True,timeout=600,env=environment)
        if result.returncode:run(['apt-get','-f','install','-y'],timeout=600,env=environment)
        run(['dpkg','--configure','-a'],timeout=600,env=environment)

def clean_artifacts(work):
    """Retain MAIN backups/logs; discard only verified terminal-job build files."""
    status=json.loads((work/'status.json').read_text())
    if status.get('state') not in ['failed','succeeded'] or status.get('needs_attention'):return
    if status['state']=='succeeded' and not (work/'activated.json').exists():return
    stage=work/'stage';options=json.loads((work/'options.json').read_text())
    if stage.exists():
        if stage.is_symlink() or stage.resolve()!=work.resolve()/'stage':raise ValueError('RECOVERY_REQUIRED')
        meta=json.loads((stage/'release.json').read_text())
        if meta.get('role')!='main' or meta.get('repository')!=REPOSITORY:raise ValueError('PACKAGE_UNAVAILABLE')
        shutil.rmtree(stage)
    archive=work/'main.tar.gz'
    if archive.exists():
        if archive.is_symlink() or hashlib.sha256(archive.read_bytes()).hexdigest()!=options['package_sha256']:raise ValueError('PACKAGE_UNAVAILABLE')
        archive.unlink()
    for name in ['test.key','test.crt']:
        p=work/name
        if p.is_file() and not p.is_symlink():p.unlink()

def management(options,work):
    sys.path.insert(0,str(ROOT/'deployment'));from setup_main_management import configuration
    c=configuration(str(ROOT),str(ROOT/'.runtime-state/main'),str(ROOT/'panel/src/bin/php/bin/php'),options['peer'],'xcvm_lab')
    for path,body in [('/etc/systemd/system/horus-main-management.service',c['service_unit']),('/etc/nginx/horus-management.conf',c['nginx_location'])]:pathlib.Path(path).write_text(body);pathlib.Path(path).chmod(0o644)
    nginx=pathlib.Path('/etc/nginx/sites-available/xcvm-independent');text=nginx.read_text()
    # Replace only the known MAIN PHP hop; public listener metadata must be
    # overwritten here rather than accepted from a viewer-supplied header.
    old_hop='proxy_set_header Host $host; proxy_set_header X-Forwarded-Proto https; proxy_set_header X-Real-IP $remote_addr;'
    new_hop='proxy_set_header Host $http_host; proxy_set_header X-Forwarded-Proto https; proxy_set_header X-Horus-Public-Port $server_port; proxy_set_header X-Horus-Public-Scheme $scheme; proxy_set_header X-Real-IP $remote_addr;'
    if old_hop in text:
        if text.count(old_hop)!=1:raise ValueError('MAIN_HEALTH_FAILED')
        text=text.replace(old_hop,new_hop);nginx.write_text(text)
    if 'include /etc/nginx/horus-management.conf;' not in text:
        marker='location / { proxy_pass http://127.0.0.1:18080;'
        if text.count(marker)!=1:raise ValueError('MAIN_HEALTH_FAILED')
        text=text.replace(marker,'include /etc/nginx/horus-management.conf;\n'+marker);nginx.write_text(text)
    run(['nginx','-t']);run(['systemctl','daemon-reload']);run(['systemctl','enable','--now','horus-main-management']);run(['systemctl','restart','horus-main-management']);run(['systemctl','reload','nginx'])
    grant=work/'grant.json'
    if not grant.exists():
        code_id=php("echo json_encode(XC_VM::db_connect()->query('SELECT id FROM access_codes WHERE enabled=1 AND type=0 ORDER BY id LIMIT 1')->fetchColumn());")
        if not code_id:raise ValueError('MAIN_HEALTH_FAILED')
        run([ROOT/'panel/src/bin/php/bin/php','-c',ROOT/'php.ini',ROOT/'deployment/manage_ui_runtime.php','--command','grant','--state',ROOT/'.runtime-state/main','--origin',options['origin'],'--peer',options['peer'],'--ui-root',options['ui_root'],'--base-path',options['base_path'],'--main-code-id',str(code_id),'--out',grant],env=dict(os.environ,PHP_INI_SCAN_DIR=''))
    return json.loads(grant.read_text())

def recover(work,error='INSTALLER_FAILED'):
    options=json.loads((work/'options.json').read_text());state=work/'status.json';restored=False;mutated=False
    if (work/'backup/mutation-started.json').exists():
        mutated=True
        try:atomic(state,{'state':'running','phase':'rolling_back'});rollback(work);restored=True
        except BaseException:pass
    elif options.get('action')=='install' and (work/'install-begun.json').exists():
        mutated=True
        try:cleanup_fresh(work);restored=True
        except BaseException:pass
    codes={'OS_UNSUPPORTED','FRESH_SERVER_REQUIRED','CURRENT_MAIN_REQUIRED','CURRENT_MAIN_VERSION_REQUIRED','DEDICATED_SERVER_REQUIRED','BACKUP_FAILED','PACKAGE_UNAVAILABLE','MAIN_HEALTH_FAILED'}
    codes.update(['BUSY','SERVER_ALREADY_ASSIGNED']);code=str(error) if str(error) in codes else 'INSTALLER_FAILED'
    atomic(state,{'state':'failed','phase':'failed','error':code,'rollback':restored,'needs_attention':mutated and not restored})
    if not mutated or restored:
        try:clean_artifacts(work)
        except Exception:pass

def execute(work):
    options=json.loads((work/'options.json').read_text());state=work/'status.json'
    if (work/'result.json').exists():return
    try:
        info=inspect(options['ip']);action=options['action'];stage=None if action=='connect' else stage_package(work,options['package_sha256'])
        owner=info.get('owner')
        if owner and (owner.get('panel')!=options['panel'] or owner.get('origin')!=options['origin']):raise ValueError('SERVER_ALREADY_ASSIGNED')
        if action=='install' and info['installed']:raise ValueError('FRESH_SERVER_REQUIRED')
        if action in ['connect','reinstall'] and (not info['installed'] or info.get('instance')!=options.get('instance')):raise ValueError('CURRENT_MAIN_REQUIRED')
        if action=='connect' and not info.get('runtime_ready'):raise ValueError('CURRENT_MAIN_VERSION_REQUIRED')
        backup=None
        if action=='reinstall':atomic(state,{'state':'running','phase':'backing_up'});backup=backup_and_clear(work,options['instance'])
        if action!='connect':
            atomic(state,{'state':'running','phase':'installing'})
            if action=='install':repair_package_manager()
            checksum=work/'SHA256SUMS';checksum.write_text(options['package_sha256']+'  main.tar.gz\n');meta=json.loads((stage/'release.json').read_text())
            command=['python3',str(stage/'deployment/install.py'),'--role','main','--repository',REPOSITORY,'--tag',meta['version'],'--server-ip',options['ip'],'--package-file',str(work/'main.tar.gz'),'--checksum-file',str(checksum),'--ui-origin',options['origin']]
            if options.get('test_tls'):
                command+=['--tls-cert',str(work/'test.crt'),'--tls-key',str(work/'test.key')]
            atomic(work/'install-begun.json',{'at':time.time(),'action':action})
            with (work/'install.log').open('ab') as log:subprocess.run(command,stdout=log,stderr=log,check=True,timeout=3600)
        atomic(state,{'state':'running','phase':'verifying'});grant=management(options,work)
        info=inspect(options['ip']);result={'instance':info['instance'],'main_url':'https://'+options['ip'],'grant':grant,'ca_pem':main_certificate(),'backup':None}
        if action!='connect':result['credentials']=json.loads((ROOT/'.runtime-state/main/admin-login.json').read_text())
        if backup:
            source=backup/'xcvm_lab_main.sql';dest=ROOT/'panel/src/backups'/('pre_reinstall_'+options['job']+'.sql')
            with source.open('rb') as original,dest.open('xb') as output:shutil.copyfileobj(original,output);output.flush();os.fsync(output.fileno())
            dest.chmod(0o600);shutil.chown(dest,user='xcvm_lab',group='xcvm_lab');meta={'bytes':dest.stat().st_size,'sha256':hashlib.sha256(dest.read_bytes()).hexdigest(),'time':int(time.time())};m=pathlib.Path(str(dest)+'.sha256.json');atomic(m,meta);shutil.chown(m,user='xcvm_lab',group='xcvm_lab');result['backup']=str(dest)
        atomic(work/'result.json',result);atomic(state,{'state':'succeeded','phase':'verifying'})
    except BaseException as error:
        recover(work,error);raise SystemExit(1)

def main():
    parser=argparse.ArgumentParser();parser.add_argument('--inspect');parser.add_argument('--work',type=pathlib.Path);parser.add_argument('--activate',action='store_true');parser.add_argument('--recover',action='store_true');parser.add_argument('--clean',action='store_true');args=parser.parse_args();os.umask(0o077)
    if args.inspect:
        try:ipaddress.IPv4Address(args.inspect);result=inspect(args.inspect)
        except Exception as error:result={'error':str(error) if str(error) in ['OS_UNSUPPORTED','INVALID_SERVER','SERVER_ADDRESS_NOT_ALLOWED','FRESH_SERVER_REQUIRED'] else 'INSTALLER_FAILED'}
        print(json.dumps(result,ensure_ascii=False));return
    work=args.work
    if os.geteuid()!=0 or work is None or not re.fullmatch(r'/root/horus-bootstrap/[a-f0-9]{32}',str(work)) or work.is_symlink() or work.stat().st_uid!=0 or work.stat().st_mode&0o077:raise SystemExit('PRIVATE_JOB_DIRECTORY_REQUIRED')
    try:lock=server_lock(work.parent)
    except ValueError:
        if not any([args.activate,args.recover,args.clean]):atomic(work/'status.json',{'state':'failed','phase':'failed','error':'BUSY'})
        raise SystemExit(1)
    with lock:
        if args.recover:
            if not (work/'result.json').exists():recover(work)
            return
        if args.clean:clean_artifacts(work);return
        if args.activate:
            options=json.loads((work/'options.json').read_text());run([ROOT/'panel/src/bin/php/bin/php','-c',ROOT/'php.ini',ROOT/'deployment/manage_ui_mode.php','--state',ROOT/'.runtime-state/main','--mode','hosted','--ui-origin',options['origin']],env=dict(os.environ,PHP_INI_SCAN_DIR=''));atomic(ROOT/'.runtime-state/main/control-owner.json',{'panel':options['panel'],'origin':options['origin'],'instance':json.loads((work/'result.json').read_text())['instance']});atomic(work/'activated.json',{'at':time.time()});
            try:clean_artifacts(work)
            except Exception:pass
            return
        def interrupted(signum,frame):raise InterruptedError('INSTALLER_FAILED')
        signal.signal(signal.SIGTERM,interrupted);execute(work)

if __name__=='__main__':main()
