"""Operator bootstrap from a shared GUI pool to one physical tenant application.

Prepare is separate from activation so MAIN's pinned GUI-root grant can be
reviewed/re-paired by the operator. Neither phase changes account/registry data
or contacts MAIN, LB, Ollama. Future signed updates touch only the tenant root.
"""
import argparse
import fcntl
import hashlib
import http.client
import json
import os
import pathlib
import re
import ssl
import stat
import subprocess
import time
import urllib.parse

import signed_release as signed

TENANTS = pathlib.Path('/opt/horus-ui/tenants')
ETC = pathlib.Path('/etc/horus-ui/tenants')
UNITS = pathlib.Path('/etc/systemd/system')
PANEL = re.compile(r'[A-Z][A-Z0-9_]{0,23}\Z')
SERVICE = re.compile(r'horus-[a-z0-9-]{1,80}\Z')
SAFE_PATH = re.compile(r'/[A-Za-z0-9_@./-]+\Z')


def digest(data):
    return hashlib.sha256(data).hexdigest()


def path(value):
    value = pathlib.Path(value)
    if not SAFE_PATH.fullmatch(str(value)) or '..' in value.parts or str(value) == '/':
        raise ValueError('TENANT_BOOTSTRAP_PATH')
    return value


def mkdir(value, mode=0o755):
    value = path(value)
    if value.exists() or value.is_symlink():
        return signed.protected_path(value, directory=True)
    mkdir(value.parent)
    value.mkdir(mode=mode)
    return signed.protected_path(value, directory=True)


def atomic(target, data, mode=0o644):
    target = path(target)
    signed.protected_path(target.parent, directory=True)
    if target.exists() or target.is_symlink():
        signed.protected_path(target)
    temporary = target.with_name('.' + target.name + '-' + str(time.time_ns()))
    try:
        with temporary.open('xb') as stream:
            temporary.chmod(mode)
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        temporary.replace(target)
        fd = os.open(target.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:os.fsync(fd)
        finally:os.close(fd)
    finally:temporary.unlink(missing_ok=True)


def _one(text, name):
    values = re.findall(r'^\s*' + re.escape(name) + r'\s*=\s*(.*?)\s*$', text, re.M)
    if len(values) != 1:
        raise ValueError('TENANT_POOL_CONFIGURATION')
    return values[0]


def isolate_assets(panel, pool, fragment):
    """Keep public-file reads out of the tenant's slow MAIN-bound queue.

    This uses the same authenticated router, user, private state and PHP sandbox,
    rather than publishing an alias to the application. It is also usable for an
    existing isolated tenant: both changes remain in the already-backed-up pool
    and nginx fragment, with no extra deployment artifact or service.
    """
    if not isinstance(panel, str) or not PANEL.fullmatch(panel):
        raise ValueError('TENANT_BOOTSTRAP_PANEL')
    user = 'horusui_' + panel.lower()
    sections = list(re.finditer(r'^\s*\[([^]\n]+)\]\s*$', pool, re.M))
    if [m[1] for m in sections] not in [[user], [user, user + '_assets']]:
        raise ValueError('TENANT_ASSET_POOL_CONFIGURATION')
    original_pool = (pool[:sections[1].start()] if len(sections) == 2 else pool).rstrip() + '\n'
    if _one(original_pool, 'user') != user or _one(original_pool, 'group') != user or _one(original_pool, 'env[HORUS_UI_BASE_PATH]') != '/' + panel or _one(original_pool, 'pm') != 'ondemand':
        raise ValueError('TENANT_ASSET_POOL_CONFIGURATION')
    if path(_one(original_pool, 'env[HORUS_UI_STATE]')).name != panel:
        raise ValueError('TENANT_ASSET_POOL_CONFIGURATION')
    socket = path(_one(original_pool, 'listen'))
    asset_socket = socket.with_name(socket.stem + '-assets' + socket.suffix)
    if len(str(asset_socket).encode()) > 100 or asset_socket == socket:
        raise ValueError('TENANT_ASSET_SOCKET')
    asset_pool = original_pool.replace('[' + user + ']', '[' + user + '_assets]', 1)
    for name, value in [('listen', str(asset_socket)), ('pm.max_children', '2'), ('pm.process_idle_timeout', '10s')]:
        asset_pool, count = re.subn(r'^(\s*' + re.escape(name) + r'\s*=\s*).+$', lambda m: m[1] + value, asset_pool, flags=re.M)
        if count != 1:
            raise ValueError('TENANT_ASSET_POOL_CONFIGURATION')
    expected_pool = original_pool + '\n' + asset_pool
    if len(sections) == 2 and pool != expected_pool:
        raise ValueError('TENANT_ASSET_POOL_CHANGED')
    start, end = '# BEGIN tenant isolated assets\n', '# END tenant isolated assets\n'
    if start in fragment or end in fragment:
        if not fragment.startswith(start) or fragment.count(start) != 1 or fragment.count(end) != 1:
            raise ValueError('TENANT_ASSET_NGINX_CONFIGURATION')
        original_fragment = fragment.split(end, 1)[1]
    else:
        original_fragment = fragment
    blocks = []
    for suffix in ['', '/control']:
        prefix = '/' + panel + suffix + '/'
        bodies = re.findall(r'location\s+\^~\s+' + re.escape(prefix) + r'\s*\{([^{}]*)\}', original_fragment)
        if len(bodies) != 1 or re.findall(r'fastcgi_pass\s+unix:([^;]+);', bodies[0]) != [str(socket)]:
            raise ValueError('TENANT_ASSET_NGINX_CONFIGURATION')
        if len(re.findall(r'fastcgi_param\s+SCRIPT_FILENAME\s+[^;]+/hosted-ui/full/router\.php\s*;', bodies[0])) != 1:
            raise ValueError('TENANT_ASSET_NGINX_CONFIGURATION')
        body, changed = re.subn(r'(fastcgi_pass\s+unix:)' + re.escape(str(socket)) + r'(\s*;)', lambda m: m[1] + str(asset_socket) + m[2], bodies[0])
        if changed != 1:
            raise ValueError('TENANT_ASSET_NGINX_CONFIGURATION')
        # Root and operator-control assets intentionally retain their different
        # SCRIPT_FILENAME roots across future native GUI release switches.
        blocks.append('location ^~ ' + prefix + 'assets/ {' + body + '}\n')
    expected_fragment = start + ''.join(blocks) + end + original_fragment
    if start in fragment and fragment != expected_fragment:
        raise ValueError('TENANT_ASSET_NGINX_CHANGED')
    return {'pool': expected_pool, 'fragment': expected_fragment, 'asset_socket': str(asset_socket)}


def _source(source):
    source = signed.protected_path(path(source), directory=True)
    manifest = signed.protected_path(source / 'full-ui-source.json')
    document = json.loads(manifest.read_bytes())
    files = document.get('source_sha256')
    if not isinstance(files, dict) or not 1 <= len(files) <= 15000:
        raise ValueError('TENANT_SOURCE_MANIFEST')
    total = 0
    for name, expected in files.items():
        relative = pathlib.PurePosixPath(name)
        if not isinstance(name, str) or relative.is_absolute() or '..' in relative.parts or '\\' in name or str(relative) != name or not isinstance(expected, str) or not re.fullmatch('[a-f0-9]{64}', expected):
            raise ValueError('TENANT_SOURCE_MANIFEST')
        candidate = signed.protected_path(source / name)
        total += candidate.stat().st_size
        if total > 400 * 1024 * 1024 or digest(candidate.read_bytes()) != expected:
            raise ValueError('TENANT_SOURCE_CHECKSUM')
    for required in ['hosted-ui/full/router.php', 'generated-proxies/map.php']:
        if required not in files:
            raise ValueError('TENANT_SOURCE_MANIFEST')
    return source, document, manifest.read_bytes()


def render(panel, source, pool, fragment, fpm_binary, php_ini, *, shared_service='horus-ui-fpm', state_root='/var/lib/horus-ui/panels', control_root=None):
    if not isinstance(panel, str) or not PANEL.fullmatch(panel) or not SERVICE.fullmatch(shared_service):
        raise ValueError('TENANT_BOOTSTRAP_PANEL')
    source, fpm_binary, php_ini, state_root = map(path, [source, fpm_binary, php_ini, state_root])
    control_root=path(control_root) if control_root is not None else source
    target = TENANTS / panel / 'app'
    user = 'horusui_' + panel.lower()
    if re.findall(r'^\s*\[([^]]+)\]\s*$', pool, re.M) != [user] or _one(pool, 'user') != user or _one(pool, 'group') != user:
        raise ValueError('TENANT_POOL_CONFIGURATION')
    socket = path(_one(pool, 'listen'))
    if _one(pool, 'env[HORUS_UI_BASE_PATH]') != '/' + panel or _one(pool, 'env[HORUS_UI_STATE]') != str(state_root / panel):
        raise ValueError('TENANT_POOL_CONFIGURATION')
    basedir = _one(pool, 'php_admin_value[open_basedir]').split(':')
    if basedir.count(str(source)) != 1 or str(state_root / panel) not in basedir:
        raise ValueError('TENANT_POOL_CONFIGURATION')
    new_basedir = ':'.join(str(target) if v == str(source) else v for v in basedir)
    if str(control_root) not in new_basedir.split(':'):new_basedir+=':'+str(control_root)
    new_pool, changed = re.subn(r'^(\s*php_admin_value\[open_basedir\]\s*=\s*).+$', lambda m: m[1] + new_basedir, pool, flags=re.M)
    if changed != 1:
        raise ValueError('TENANT_POOL_CONFIGURATION')
    script = str(source / 'hosted-ui/full/router.php')
    new_fragment, changed = re.subn(r'(fastcgi_param\s+SCRIPT_FILENAME\s+)' + re.escape(script) + r'(\s*;)', lambda m: m[1] + str(target / 'hosted-ui/full/router.php') + m[2], fragment)
    locations = re.findall(r'\blocation\s+(?:(?:=|\^~|~\*?)\s+)?(\S+)', fragment)
    if changed != 1 or not locations or any(v not in ['/' + panel, '/' + panel + '/'] for v in locations) or re.findall(r'fastcgi_pass\s+unix:([^;]+);', fragment) != [str(socket)]:
        raise ValueError('TENANT_NGINX_CONFIGURATION')
    bodies=re.findall(r'location\s+\^~\s+'+re.escape('/'+panel+'/')+r'\s*\{([^{}]*)\}',fragment)
    if len(bodies)!=1:raise ValueError('TENANT_NGINX_CONFIGURATION')
    control_body,changed=re.subn(r'(fastcgi_param\s+SCRIPT_FILENAME\s+)'+re.escape(script)+r'(\s*;)',lambda m:m[1]+str(control_root/'hosted-ui/full/router.php')+m[2],bodies[0])
    if changed!=1:raise ValueError('TENANT_NGINX_CONFIGURATION')
    # The operator-owned client center stays outside per-tenant native GUI
    # release switches. Both routes retain this tenant's exact pool/state.
    new_fragment=('location = /'+panel+'/control { return 308 /'+panel+'/control/; }\n'
                  'location ^~ /'+panel+'/control/ {'+control_body+'}\n'+new_fragment)
    assets = isolate_assets(panel, new_pool, new_fragment)
    new_pool, new_fragment = assets['pool'], assets['fragment']
    service = 'horus-ui-tenant-' + panel.lower()
    etc = ETC / panel
    master = '[global]\npid = /run/' + service + '/fpm.pid\nerror_log = /var/log/' + service + '.log\ndaemonize = no\ninclude = ' + str(etc / 'pool.conf') + '\n'
    unit = ('[Unit]\nDescription=Horus tenant ' + panel + ' graphical workers\nAfter=network.target\n'
            '[Service]\nType=simple\nRuntimeDirectory=' + service + '\nRuntimeDirectoryMode=0755\n'
            'Environment=PHP_INI_SCAN_DIR=\nExecStart=' + str(fpm_binary) + ' -c ' + str(php_ini) + ' --nodaemonize --fpm-config ' + str(etc / 'fpm.conf') + '\n'
            'ExecReload=/bin/kill -USR2 $MAINPID\nRestart=on-failure\nRestartSec=2\nNice=5\n'
            'NoNewPrivileges=true\nPrivateTmp=true\nProtectHome=true\n[Install]\nWantedBy=multi-user.target\n')
    token = digest(shared_service.encode())[:12]
    idle = ('[horus_idle_' + token + ']\nuser = www-data\ngroup = www-data\nlisten = /run/horus-ui/idle-' + token + '.sock\n'
            'listen.owner = root\nlisten.group = root\nlisten.mode = 0600\npm = ondemand\npm.max_children = 1\npm.process_idle_timeout = 10s\n'
            'clear_env = yes\nsecurity.limit_extensions = .php\nphp_admin_value[open_basedir] = /var/empty/horus-idle\n')
    return {'panel': panel, 'source': str(source), 'control_root':str(control_root), 'target': str(target), 'service': service, 'shared_service': shared_service,
            'socket': str(socket), 'pool': new_pool, 'fragment': new_fragment, 'master': master, 'unit': unit,
            'idle': idle, 'idle_name': 'zz-horus-idle-' + token + '.conf', 'fpm_binary': str(fpm_binary), 'php_ini': str(php_ini)}


def _preparation_identity(panel,source,manifest,control_manifest,generated,legacy_pool,legacy_master,nginx_fragment,health_url,health_ca):
    return {'schema':1,'panel':panel,'source':str(source),'target':generated['target'],'source_manifest_sha256':digest(manifest),
            'control_manifest_sha256':digest(control_manifest),'configuration_sha256':digest(signed.canonical(generated)),
            'legacy_pool_sha256':digest(legacy_pool.read_bytes()),'legacy_master_sha256':digest(legacy_master.read_bytes()),
            'nginx_fragment_sha256':digest(nginx_fragment.read_bytes()),'health_url':health_url,'health_ca':str(health_ca) if health_ca else None}


def prepare(panel, source, work, *, legacy_pool, legacy_master, nginx_fragment, fpm_binary, php_ini,
            shared_service='horus-ui-fpm', state_root='/var/lib/horus-ui/panels', health_url=None, health_ca=None, control_root=None):
    if os.geteuid() != 0:
        raise ValueError('ROOT_TENANT_BOOTSTRAP_REQUIRED')
    source, document, manifest = _source(source)
    control_root,_,control_manifest=_source(control_root) if control_root is not None and path(control_root)!=source else (source,document,manifest)
    legacy_pool, legacy_master, nginx_fragment, fpm_binary, php_ini = [signed.protected_path(path(v)) for v in [legacy_pool, legacy_master, nginx_fragment, fpm_binary, php_ini]]
    generated = render(panel, source, legacy_pool.read_text(), nginx_fragment.read_text(), fpm_binary, php_ini, shared_service=shared_service, state_root=state_root,control_root=control_root)
    parsed = urllib.parse.urlsplit(health_url or '')
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment or parsed.path not in ['/' + panel + '/login','/'+panel+'/control/api/session']:
        raise ValueError('TENANT_HEALTH_URL_REQUIRED')
    if health_ca:signed.protected_path(path(health_ca))
    target, work = path(generated['target']), path(work)
    identity=_preparation_identity(panel,source,manifest,control_manifest,generated,legacy_pool,legacy_master,nginx_fragment,health_url,health_ca)
    if target.exists() or target.is_symlink() or work.exists() or work.is_symlink():
        signed.protected_path(work,directory=True)
        saved=work/'preparing.json'
        if not saved.is_file() or json.loads(signed._read(signed.protected_path(saved),65536))!=identity:
            raise ValueError('TENANT_BOOTSTRAP_ALREADY_PREPARED')
        if (work/'plan.json').exists():_validate_plan(work/'plan.json');return work/'plan.json'
        signed.protected_path(target,directory=True)
        allowed=dict(document['source_sha256']);allowed['full-ui-source.json']=digest(manifest)
        if (source/'deployed-source.json').exists():allowed['deployed-source.json']=digest(signed._read(signed.protected_path(source/'deployed-source.json'),65536))
        for existing in target.rglob('*'):
            if existing.is_symlink():raise ValueError('TENANT_PARTIAL_SOURCE_CHANGED')
            if existing.is_file():
                name=existing.relative_to(target).as_posix();signed.protected_path(existing)
                if name not in allowed or digest(existing.read_bytes())!=allowed[name]:raise ValueError('TENANT_PARTIAL_SOURCE_CHANGED')
    else:
        mkdir(target.parent);mkdir(work.parent);work.mkdir(mode=0o700);(work/'before').mkdir(mode=0o700);(work/'after').mkdir(mode=0o700)
        atomic(work/'preparing.json',json.dumps(identity,sort_keys=True).encode(),0o600)
        target.mkdir(mode=0o755)
    for name, expected in document['source_sha256'].items():
        dest=target/name;mkdir(dest.parent);data=(source/name).read_bytes()
        if digest(data)!=expected:raise ValueError('TENANT_SOURCE_CHANGED')
        if dest.exists():continue
        atomic(dest,data)
    atomic(target/'full-ui-source.json',manifest)
    if (source/'deployed-source.json').exists():atomic(target/'deployed-source.json',signed._read(signed.protected_path(source/'deployed-source.json'),65536))
    etc=mkdir(ETC/panel);mkdir(UNITS);drop=mkdir(UNITS/(shared_service+'.service.d'))
    roles = {'legacy_pool': legacy_pool, 'fragment': nginx_fragment, 'pool': etc/'pool.conf', 'master': etc/'fpm.conf',
             'unit': UNITS/(generated['service']+'.service'), 'preserve': drop/'90-horus-tenant-sockets.conf'}
    # Review the fixed fallback in every plan. Another prepared tenant may
    # retire the last other shared pool before this plan is activated.
    roles['idle']=legacy_pool.parent/generated['idle_name']
    contents={'fragment':generated['fragment'],'pool':generated['pool'],'master':generated['master'],'unit':generated['unit'],
              'preserve':'[Service]\nRuntimeDirectoryPreserve=yes\n','idle':generated['idle']}
    files={}
    for name,dest in roles.items():
        if dest.exists() or dest.is_symlink():
            signed.protected_path(dest);before=dest.read_bytes();mode=dest.stat().st_mode&0o777;atomic(work/'before'/name,before,0o600)
            if name in ['pool','master','unit'] or name in ['preserve','idle'] and before!=contents[name].encode():raise ValueError('TENANT_CONFIG_ALREADY_EXISTS')
        else:before=None;mode=0o644
        after=contents[name].encode() if name in contents else None
        if after is not None:atomic(work/'after'/name,after,0o600)
        files[name]={'path':str(dest),'before':digest(before) if before is not None else None,'after':digest(after) if after is not None else None,'mode':mode}
    plan={'schema':1,'state':'prepared',**{k:v for k,v in generated.items() if k not in ['pool','fragment','master','unit','idle']},
          'files':files,'work':str(work),'legacy_master':str(legacy_master),'source_manifest_sha256':digest(manifest),'control_manifest_sha256':digest(control_manifest),
          'health_url':health_url,'health_ca':str(health_ca) if health_ca else None,'source_files':len(document['source_sha256']),
          'retired_pool':str(legacy_pool.with_name(legacy_pool.name+'.horus-retired-'+work.name))}
    atomic(work/'plan.json',json.dumps(plan,sort_keys=True).encode(),0o600)
    return work/'plan.json'


def healthy_response(plan,status,headers,body):
    if status!=200 or len(body)>65536:return False
    endpoint=urllib.parse.urlsplit(plan['health_url']).path
    if endpoint=='/'+plan['panel']+'/control/api/session':
        if headers.get('Content-Type','').split(';')[0].strip().lower()!='application/json':return False
        try:document=signed.strict_json(body)
        except ValueError:return False
        return document.get('ok') is True and isinstance(document.get('data'),dict) and document['data'].get('panel')==plan['panel']
    return endpoint=='/'+plan['panel']+'/login' and headers.get('X-Horus-UI-Renderer')=='local-php'


class Backend:
    def run(self,*arguments):
        return subprocess.run(list(map(str,arguments)),capture_output=True,text=True,check=True,timeout=45)

    def active(self,service):
        return subprocess.run(['systemctl','is-active','--quiet',service],capture_output=True,timeout=10).returncode==0

    def socket_released(self,socket):
        end=time.monotonic()+30
        while time.monotonic()<end:
            records=[l.split() for l in pathlib.Path('/proc/net/unix').read_text().splitlines()[1:]]
            if not any(len(r)>7 and r[7]==str(socket) for r in records):
                p=path(socket);signed.protected_path(p.parent,directory=True)
                if p.exists() or p.is_symlink():
                    if not stat.S_ISSOCK(p.lstat().st_mode):raise ValueError('TENANT_SOCKET_TYPE')
                    p.unlink()
                return
            time.sleep(.2)
        raise ValueError('TENANT_SOCKET_BUSY')

    def health(self,plan):
        parsed=urllib.parse.urlsplit(plan['health_url']);context=ssl.create_default_context()
        if plan.get('health_ca'):context.load_verify_locations(cafile=str(signed.protected_path(plan['health_ca'])))
        end=time.monotonic()+25
        while time.monotonic()<end:
            try:
                connection=http.client.HTTPSConnection(parsed.hostname,parsed.port or 443,context=context,timeout=3)
                connection.request('GET',parsed.path);response=connection.getresponse();body=response.read(65537);good=healthy_response(plan,response.status,{'Content-Type':response.getheader('Content-Type',''),'X-Horus-UI-Renderer':response.getheader('X-Horus-UI-Renderer','')},body);connection.close()
                if good:return
            except (OSError,TimeoutError):pass
            time.sleep(.5)
        raise ValueError('TENANT_HEALTH_FAILED')


def _validate_plan(plan_path):
    plan_path=signed.protected_path(path(plan_path));plan=json.loads(signed._read(plan_path,65536))
    if plan.get('schema')!=1 or not PANEL.fullmatch(plan.get('panel','')) or plan.get('service')!='horus-ui-tenant-'+plan['panel'].lower() or not SERVICE.fullmatch(plan.get('shared_service','')) or plan.get('work')!=str(plan_path.parent) or plan.get('target')!=str(TENANTS/plan['panel']/'app'):
        raise ValueError('TENANT_BOOTSTRAP_PLAN')
    expected={'pool':ETC/plan['panel']/'pool.conf','master':ETC/plan['panel']/'fpm.conf','unit':UNITS/(plan['service']+'.service'),
              'preserve':UNITS/(plan['shared_service']+'.service.d/90-horus-tenant-sockets.conf')}
    if not {'legacy_pool','fragment',*expected}<=set(plan['files']) or set(plan['files'])-{'legacy_pool','fragment','pool','master','unit','preserve','idle'}:
        raise ValueError('TENANT_BOOTSTRAP_PLAN')
    for key,value in expected.items():
        if plan['files'][key]['path']!=str(value):raise ValueError('TENANT_BOOTSTRAP_PLAN')
    for name,record in plan['files'].items():
        signed.protected_path(path(record['path']).parent,directory=True)
        for kind in ['before','after']:
            if record[kind] is not None and digest(signed._read(signed.protected_path(plan_path.parent/kind/name),1024*1024))!=record[kind]:raise ValueError('TENANT_BOOTSTRAP_PLAN_CHECKSUM')
    _,document,manifest=_source(plan['target'])
    if digest(manifest)!=plan['source_manifest_sha256']:raise ValueError('TENANT_SOURCE_CHANGED')
    _,_,control_manifest=_source(plan['control_root'])
    if digest(control_manifest)!=plan['control_manifest_sha256']:raise ValueError('TENANT_CONTROL_SOURCE_CHANGED')
    return plan


def activate(plan_path, backend=None):
    if os.geteuid()!=0:raise ValueError('ROOT_TENANT_BOOTSTRAP_REQUIRED')
    plan=_validate_plan(plan_path);backend=backend or Backend();work=path(plan['work']);files=plan['files'];retired=path(plan['retired_pool']);legacy=path(files['legacy_pool']['path'])
    if retired!=legacy.with_name(legacy.name+'.horus-retired-'+work.name):raise ValueError('TENANT_BOOTSTRAP_PLAN')
    lock=ETC/'bootstrap.lock'
    if lock.exists() or lock.is_symlink():signed.protected_path(lock)
    with lock.open('a') as handle:
        lock.chmod(0o600);fcntl.flock(handle,fcntl.LOCK_EX|fcntl.LOCK_NB)
        def save(state):
            plan['state']=state;atomic(path(plan_path),json.dumps(plan,sort_keys=True).encode(),0o600)
        def rollback():
            if backend.active(plan['service']):
                backend.run('systemctl','stop',plan['service']);backend.socket_released(plan['socket'])
            if path(files['unit']['path']).exists():backend.run('systemctl','disable',plan['service'])
            for name,record in files.items():
                dest=path(record['path'])
                if record['before'] is not None:atomic(dest,(work/'before'/name).read_bytes(),record['mode'])
                elif dest.exists():signed.protected_path(dest);dest.unlink()
            backend.run('systemctl','daemon-reload');backend.run(plan['fpm_binary'],'-c',plan['php_ini'],'-t','--fpm-config',plan['legacy_master'])
            backend.run('nginx','-t');backend.run('systemctl','reload',plan['shared_service']);backend.run('nginx','-s','reload')
        if plan['state']=='succeeded':backend.health(plan);return {'panel':plan['panel'],'state':'succeeded','idempotent':True,'source_files':plan['source_files']}
        if plan['state']=='activating':
            try:rollback();save('failed');return {'panel':plan['panel'],'state':'failed','rollback':True}
            except Exception:save('needs_attention');raise
        if plan['state'] not in ['prepared','failed']:raise ValueError('TENANT_BOOTSTRAP_PLAN')
        if not backend.active(plan['shared_service']) or backend.active(plan['service']):raise ValueError('TENANT_SERVICE_STATE')
        for name,record in files.items():
            dest=path(record['path']);exists=dest.exists() or dest.is_symlink()
            if exists:signed.protected_path(dest)
            actual=digest(dest.read_bytes()) if exists else None
            if actual!=record['before']:
                if name in ['preserve','idle'] and record['before'] is None and actual==record['after']:
                    # A preceding tenant bootstrap may install this same fixed
                    # shared prerequisite. Adopt its exact protected bytes into
                    # our baseline so a later rollback cannot remove it.
                    atomic(work/'before'/name,dest.read_bytes(),0o600);record['before']=actual;record['mode']=dest.stat().st_mode&0o777
                else:raise ValueError('TENANT_CONFIG_CHANGED')
        if retired.exists() or retired.is_symlink():
            if digest(signed._read(signed.protected_path(retired),1024*1024))!=files['legacy_pool']['before']:raise ValueError('TENANT_RETIRED_POOL_CHANGED')
            retired.unlink()
        other_pools=[p for p in legacy.parent.glob('*.conf') if p!=legacy and ('idle' not in files or p!=path(files['idle']['path']))]
        if not other_pools and 'idle' not in files:raise ValueError('TENANT_SHARED_POOLS_CHANGED')
        plan['idle_activated']=not other_pools
        save('activating')
        try:
            for name,record in files.items():
                if name=='idle' and other_pools and record['before'] is None:continue
                if record['after'] is not None:atomic(record['path'],(work/'after'/name).read_bytes())
            backend.run(plan['fpm_binary'],'-c',plan['php_ini'],'-t','--fpm-config',files['master']['path']);backend.run('nginx','-t')
            legacy.rename(retired)
            backend.run(plan['fpm_binary'],'-c',plan['php_ini'],'-t','--fpm-config',plan['legacy_master'])
            backend.run('systemctl','daemon-reload');backend.run('systemctl','reload',plan['shared_service']);backend.socket_released(plan['socket'])
            backend.run('systemctl','start',plan['service']);backend.run('nginx','-s','reload');backend.health(plan)
            if not backend.active(plan['service']):raise ValueError('TENANT_HEALTH_FAILED')
            backend.run('systemctl','enable',plan['service']);save('succeeded')
            return {'panel':plan['panel'],'state':'succeeded','source_files':plan['source_files'],'service':plan['service'],'socket_preserved':True,'shared_FPM_gracefully_reloaded':True,'retired_pool':str(retired),'plan':str(plan_path)}
        except Exception:
            try:rollback();save('failed')
            except Exception:save('needs_attention');raise
            return {'panel':plan['panel'],'state':'failed','rollback':True,'plan':str(plan_path)}


def main():
    parser=argparse.ArgumentParser(description=__doc__);commands=parser.add_subparsers(dest='command',required=True)
    prepare_args=commands.add_parser('prepare')
    for name in ['panel','source','work','legacy-pool','legacy-master','nginx-fragment','fpm-binary','php-ini','health-url']:prepare_args.add_argument('--'+name,required=True)
    prepare_args.add_argument('--shared-service',default='horus-ui-fpm');prepare_args.add_argument('--state-root',default='/var/lib/horus-ui/panels');prepare_args.add_argument('--health-ca');prepare_args.add_argument('--control-root')
    activate_args=commands.add_parser('activate');activate_args.add_argument('--plan',required=True)
    args=parser.parse_args()
    if args.command=='prepare':
        values=vars(args).copy();values.pop('command');plan=prepare(**values);print(json.dumps({'state':'prepared','plan':str(plan),'MAIN_root_grant_review_required_before_activation':True}))
    else:print(json.dumps(activate(args.plan)))


if __name__=='__main__':main()
