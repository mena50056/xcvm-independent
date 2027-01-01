"""Root-owned worker: GitHub release discovery and reversible MAIN code updates.

No database migrations, customer configuration changes, MAIN binaries or remote hooks.
An optional verified LB image is retained for future installs, never executed here.
Only published update assets in the fixed public repository are accepted.
"""
import contextlib
import ast
import hashlib
import json
import os
import pathlib
import re
import shutil
import subprocess
import tarfile
import tempfile
import time
import sys
import urllib.request
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from platforms import release_platforms

ROOT = (pathlib.Path('/opt/horus_xc') if pathlib.Path('/opt/horus_xc').is_dir() else pathlib.Path('/opt/xcvm-independent-lab'))
STATE = pathlib.Path('/var/lib/xcvm-independent-updates')
REPOSITORY = 'mena50056/xcvm-independent'
API = 'https://api.github.com/repos/' + REPOSITORY
MANIFEST = 'xcvm-independent-update.json'
PAYLOAD = 'xcvm-independent-update.tar.gz'
MAX_PACKAGE = 100 * 1024 * 1024
NODE_ASSET = 'xcvm-independent-node-linux-amd64.tar.gz'
NODE_BINARIES = {'panel/src/bin/xc_agent/xc_agent', 'panel/src/bin/xc_fanout/xc_fanout'}
LEGACY_INSTALLER_HELPERS = {'trusted-node.py', 'fetch_release.py', 'install.py', 'configure.py'}
INSTALLER_HELPERS = LEGACY_INSTALLER_HELPERS | {'platforms.py'}
GUI_PREFIXES = ('panel/src/Public/Views/admin/', 'panel/src/Public/Controllers/Admin/',
                'panel/src/Public/Views/reseller/', 'panel/src/Public/Controllers/Reseller/',
                'panel/src/Public/Views/layouts/admin/', 'panel/src/Public/Views/layouts/reseller/')
GUI_FILES = {'panel/src/Public/routes/admin.php', 'panel/src/Public/routes/reseller.php',
             'panel/src/Public/Views/layouts/admin.php'}


def headless(root):
    metadata = pathlib.Path(root) / 'release.json'
    return metadata.is_file() and json.loads(metadata.read_text()).get('management_profile') == 'hosted-full'


def main_file(name):
    return name not in GUI_FILES and not name.startswith(GUI_PREFIXES)


def version(value):
    match = re.fullmatch(r'v(\d+)\.(\d+)\.(\d+)(?:-lab\.(\d+))?', value)
    if not match:
        raise ValueError('Unsupported independent release version')
    a, b, c, lab = match.groups()
    return (int(a), int(b), int(c), 1 if lab is None else 0, int(lab or 0))


def allowed(name):
    path = pathlib.PurePosixPath(name)
    if path.is_absolute() or '..' in path.parts or '\\' in name or str(path) != name:
        return False
    prefixes = ('panel/src/Core/', 'panel/src/Domain/', 'panel/src/Infrastructure/',
                'panel/src/Streaming/', 'panel/src/Cli/', 'panel/src/Ministra/',
                'panel/src/Public/Controllers/', 'panel/src/Public/Views/',
                'panel/src/Public/routes/', 'panel/src/Public/assets/admin/')
    runtime = {'runtime/bootstrap.php', 'runtime/router.php', 'runtime/LocalCore.php',
               'runtime/NetworkExposure.php', 'runtime/cluster-http.php', 'runtime/ui-shared/Branding.php',
               'runtime/ActivationPublicListener.php', 'runtime/activation-relay.php',
               'runtime/catalog-mirror.php', 'runtime/ui-shared/Services.php', 'runtime/ui-main/Services.php'}
    return (name in runtime or name.startswith(prefixes)) and path.suffix.lower() in {
        '.php', '.js', '.css', '.json', '.svg', '.png', '.jpg', '.webp', '.woff', '.woff2', '.ttf', '.ico', '.map'}


VENDOR_HOSTS = pathlib.Path('/etc/hosts')
VENDOR_DOMAINS = ('xcvm.tech', 'www.xcvm.tech', 'api.xcvm.tech')


def isolate_vendor():
    """Fixed hostnames only: preserve sources, cluster traffic and own GitHub."""
    path = VENDOR_HOSTS
    if path.is_symlink() or not path.is_file():
        raise ValueError('Refusing an unexpected hosts file')
    before = path.read_bytes().decode('utf-8')
    required = ['0.0.0.0 ' + ' '.join(VENDOR_DOMAINS), '::1 ' + ' '.join(VENDOR_DOMAINS)]
    if all(line in before.splitlines() for line in required):
        return False
    STATE.mkdir(parents=True, exist_ok=True)
    backup = STATE / 'hosts.before-vendor-isolation'
    if not backup.exists():
        atomic(backup, path.read_bytes(), 0o600)
    text = before.rstrip('\n') + '\n# XCVM developer isolation\n' + '\n'.join(required) + '\n'
    atomic(path, text.encode(), path.stat().st_mode & 0o777)
    return True


def atomic(path, data, mode=0o644):
    path = pathlib.Path(path)
    fd, name = tempfile.mkstemp(prefix='.' + path.name + '-', dir=path.parent)
    temp = pathlib.Path(name)
    try:
        with os.fdopen(fd, 'wb') as file:
            file.write(data)
        temp.chmod(mode)
        temp.replace(path)
    finally:
        temp.unlink(missing_ok=True)


@contextlib.contextmanager
def panel_user():
    import pwd
    account = pwd.getpwnam('xcvm_lab')
    previous_groups = os.getgroups()
    os.setgroups(os.getgrouplist(account.pw_name, account.pw_gid))
    os.setegid(account.pw_gid)
    os.seteuid(account.pw_uid)
    try:
        yield
    finally:
        os.seteuid(0)
        os.setegid(0)
        os.setgroups(previous_groups)


def save(status):
    atomic(STATE / 'status.json', json.dumps(status, ensure_ascii=False).encode())


def get(url, limit=2 * 1024 * 1024, binary=False):
    # Asset URLs originate in this repository's API response, never the web queue.
    if not url.startswith(API + '/'):
        raise ValueError('Unexpected release API URL')
    req = urllib.request.Request(url, headers={
        'User-Agent': 'XCVM-Independent-Updates',
        'Accept': 'application/octet-stream' if binary else 'application/vnd.github+json',
        'X-GitHub-Api-Version': '2022-11-28'})
    with urllib.request.urlopen(req, timeout=90) as response:
        if not response.geturl().startswith('https://'):
            raise ValueError('Only HTTPS downloads are accepted')
        data = response.read(limit + 1)
    if len(data) > limit:
        raise ValueError('Oversized update download')
    return data


def discover(current):
    releases = json.loads(get(API + '/releases?per_page=100'))
    choices = []
    for release in releases:
        try:
            tag = release['tag_name']
            if release.get('draft') or version(tag) <= version(current):
                continue
            assets = {item['name']: item['url'] for item in release.get('assets', [])}
            if MANIFEST not in assets or PAYLOAD not in assets:
                continue
            choices.append((version(tag), release, assets))
        except (ValueError, KeyError, TypeError):
            continue
    if not choices:
        return None
    for _, release, assets in sorted(choices, key=lambda item: item[0], reverse=True):
        try:
            metadata=json.loads(get(assets[MANIFEST], binary=True))
            validate_manifest(metadata, release['tag_name'], current)
            if metadata.get('node_installer') is not None and NODE_ASSET not in assets:
                continue
        except (ValueError, TypeError, KeyError):
            continue
        return {'version': release['tag_name'], 'assets': assets,
                'url': 'https://github.com/' + REPOSITORY + '/releases/tag/' + release['tag_name'],
                'notes': str(release.get('body') or '')[:12000]}
    return None


def validate_manifest(data, tag, current):
    if data.get('schema') != 1 or data.get('repository') != REPOSITORY or data.get('role') != 'main' or data.get('version') != tag:
        raise ValueError('Update identity mismatch')
    if data.get('kind') != 'code-only' or data.get('database_migrations') != []:
        raise ValueError('This updater only supports MAIN code updates without database migrations')
    if current not in data.get('from_versions', []):
        raise ValueError('This release does not support the installed version')
    profile = data.get('management_profile')
    if profile is not None and profile != ('hosted-full' if headless(ROOT) else 'local'):
        raise ValueError('MAIN management profile mismatch')
    files = data.get('files')
    if not isinstance(files, dict) or not files or len(files) > 15000:
        raise ValueError('Invalid update file list')
    for name, digest in files.items():
        if not allowed(name) or not re.fullmatch('[a-f0-9]{64}', digest):
            raise ValueError('Forbidden update file: ' + name)
    if not re.fullmatch('[a-f0-9]{64}', data.get('sha256', '')):
        raise ValueError('Missing payload SHA256')
    installer=data.get('node_installer')
    if installer is not None:
        if not isinstance(installer,dict) or set(installer)!={'asset','sha256'} or installer['asset']!=NODE_ASSET or not re.fullmatch('[a-f0-9]{64}',installer.get('sha256','')):
            raise ValueError('Invalid node installer update')
        if not re.fullmatch('[a-f0-9]{40}',data.get('source_commit','')) or not re.fullmatch('[a-f0-9]{64}',data.get('source_sha256','')):
            raise ValueError('Committed installer provenance required')
    return files


def installer_helpers(metadata, sources):
    """Old 22.04-only images keep their reviewed four-helper contract."""
    release_platforms(metadata)
    needs_platforms = 'supported_platforms' in metadata
    for name in LEGACY_INSTALLER_HELPERS:
        source=sources.get(name)
        if not isinstance(source,bytes) or not source or len(source)>2*1024*1024:
            raise ValueError('Required trusted installer helper is missing')
        try:tree=ast.parse(source,filename=name)
        except (SyntaxError,ValueError):raise ValueError('Invalid trusted installer helper') from None
        needs_platforms = needs_platforms or any(
            isinstance(node,ast.ImportFrom) and node.module=='platforms'
            or isinstance(node,ast.Import) and any(alias.name=='platforms' for alias in node.names)
            for node in ast.walk(tree))
    selected=INSTALLER_HELPERS if needs_platforms else LEGACY_INSTALLER_HELPERS
    if any(name not in sources for name in selected):
        raise ValueError('Required trusted platform installer helper is missing')
    return selected


def prepare_installer(candidate, manifest, stage):
    spec=manifest.get('node_installer')
    if spec is None:
        return None
    if NODE_ASSET not in candidate['assets']:
        raise ValueError('Matching node installer asset is missing')
    path=stage/'node-installer.tar.gz'
    path.write_bytes(get(candidate['assets'][NODE_ASSET],64*1024*1024,True))
    if hashlib.sha256(path.read_bytes()).hexdigest()!=spec['sha256']:
        raise ValueError('Node installer checksum mismatch')
    hashes={}; documents={};sources={};total=0
    with tarfile.open(path,'r|gz') as archive:
        for member in archive:
            name=member.name;p=pathlib.PurePosixPath(name);total+=member.size
            if not member.isfile() or p.is_absolute() or '..' in p.parts or '\\' in name or str(p)!=name or name in hashes or len(hashes)>=2048 or member.size<0 or member.size>64*1024*1024 or total>128*1024*1024 or name in NODE_BINARIES and member.size<20:
                raise ValueError('Unsafe node installer archive')
            if name not in NODE_BINARIES|{'release.json','LICENSE','NOTICE.md'} and not name.startswith('deployment/'):
                raise ValueError('Node installer contains non-node application files')
            stream=archive.extractfile(member);checksum=hashlib.sha256();data=bytearray();first=True
            while chunk:=stream.read(1024*1024):
                if first and name in NODE_BINARIES and (chunk[:5]!=b'\x7fELF\x02' or chunk[18:20]!=b'\x3e\x00'):
                    raise ValueError('Linux amd64 node executable required')
                first=False;checksum.update(chunk)
                if name in ('release.json','deployment/native-agent.json') or name in {'deployment/'+helper for helper in INSTALLER_HELPERS}:
                    data.extend(chunk)
                    limit=2*1024*1024 if name in {'deployment/'+helper for helper in INSTALLER_HELPERS} else 32768
                    if len(data)>limit:raise ValueError('Oversized installer metadata or helper')
            hashes[name]=checksum.hexdigest()
            if name in ('release.json','deployment/native-agent.json'):documents[name]=json.loads(data)
            elif name in {'deployment/'+helper for helper in INSTALLER_HELPERS}:sources[name.removeprefix('deployment/')]=bytes(data)
    metadata=documents.get('release.json',{});agent=documents.get('deployment/native-agent.json',{})
    try:release_platforms(metadata)
    except ValueError:raise ValueError('Node installer release mismatch') from None
    if metadata.get('role')!='node' or any(metadata.get(key)!=manifest.get(key) for key in ('repository','version','source_commit','source_sha256')):
        raise ValueError('Node installer release mismatch')
    runtime=metadata.get('runtime_sha256',{})
    if set(runtime)!=NODE_BINARIES or any(hashes.get(name)!=value for name,value in runtime.items()):
        raise ValueError('Node installer runtime mismatch')
    if agent.get('repository')!=REPOSITORY or agent.get('asset')!='xc_agent-linux-amd64.gz' or not re.fullmatch('[a-f0-9]{64}',agent.get('sha256','')) or agent.get('tag')!=manifest['version'] or agent.get('binary_sha256')!=runtime['panel/src/bin/xc_agent/xc_agent']:
        raise ValueError('Node installer agent pin mismatch')
    helpers={}
    for name in installer_helpers(metadata,sources):
        installed=ROOT/'deployment'/name
        if not installed.is_file() or installed.is_symlink() or installed.stat().st_uid!=0 or installed.stat().st_mode&0o022 or hashes.get('deployment/'+name)!=hashlib.sha256(installed.read_bytes()).hexdigest():
            raise ValueError('Update the trusted installer helpers before this release')
        helpers[name]=hashes['deployment/'+name]
    marker=STATE/'installer.json'
    if marker.is_symlink() or marker.exists() and (marker.stat().st_uid!=0 or marker.stat().st_mode&0o022):
        raise ValueError('Protected installer state required')
    key=ROOT/'.runtime-state/main/master.key'
    if key.is_symlink():raise ValueError('MAIN identity link refused')
    with panel_user():identity=key.read_bytes()
    if not identity:raise ValueError('MAIN identity required')
    return {'path':path,'sha256':spec['sha256'],'agent':agent,'helpers':helpers,'main_instance':hashlib.sha256(identity).hexdigest(),'previous':marker.read_bytes() if marker.exists() else None,
            'identity':{key:manifest[key] for key in ('repository','version','source_commit','source_sha256')}}


def publish_installer(prepared):
    store=STATE/'installers'
    if STATE.is_symlink() or STATE.stat().st_uid!=0 or STATE.stat().st_mode&0o022:
        raise ValueError('Protected update directory required')
    store.mkdir(mode=0o755,exist_ok=True)
    if store.is_symlink() or store.stat().st_uid!=0 or store.stat().st_mode&0o022:
        raise ValueError('Protected installer directory required')
    package=store/(prepared['sha256']+'.tar.gz');agent=store/(prepared['sha256']+'.agent.json')
    for path in (package,agent):
        if path.is_symlink():raise ValueError('Installer links are forbidden')
    atomic(package,prepared['path'].read_bytes())
    atomic(agent,json.dumps(prepared['agent'],sort_keys=True).encode())
    for path in (package,agent):
        with path.open('rb') as file:os.fsync(file.fileno())
    descriptor=os.open(store,os.O_RDONLY|os.O_DIRECTORY)
    try:os.fsync(descriptor)
    finally:os.close(descriptor)
    value={'schema':1,'role':'node-installer',**prepared['identity'],'main_instance':prepared['main_instance'],'package':str(package),'sha256':prepared['sha256'],
           'agent_manifest':str(agent),'agent_sha256':hashlib.sha256(agent.read_bytes()).hexdigest(),'helpers':prepared['helpers']}
    atomic(STATE/'installer.json',json.dumps(value,sort_keys=True).encode())
    with (STATE/'installer.json').open('rb') as file:os.fsync(file.fileno())
    descriptor=os.open(STATE,os.O_RDONLY|os.O_DIRECTORY)
    try:os.fsync(descriptor)
    finally:os.close(descriptor)


def extract_checked(payload, manifest, destination):
    if hashlib.sha256(payload.read_bytes()).hexdigest() != manifest['sha256']:
        raise ValueError('Update payload checksum mismatch')
    seen = set()
    size = 0
    with tarfile.open(payload) as archive:
        for member in archive:
            name = member.name
            if not member.isfile() or name not in manifest['files'] or name in seen or not allowed(name):
                raise ValueError('Unsafe or unexpected archive entry')
            size += member.size
            if size > 300 * 1024 * 1024:
                raise ValueError('Expanded update exceeds limit')
            target = destination / name
            target.parent.mkdir(parents=True, exist_ok=True)
            content = archive.extractfile(member).read()
            if hashlib.sha256(content).hexdigest() != manifest['files'][name]:
                raise ValueError('Update file checksum mismatch')
            target.write_bytes(content)
            seen.add(name)
    if seen != set(manifest['files']):
        raise ValueError('Incomplete update payload')


def target_path(name):
    target = ROOT / name
    if target.is_symlink() or any(p.is_symlink() for p in target.parents if p != ROOT.parent):
        raise ValueError('Refusing update through a symlink')
    if not target.resolve().is_relative_to(ROOT.resolve()):
        raise ValueError('Update target escapes installation')
    return target


def protected_runtime(name):
    if not name.startswith('runtime/'):
        return
    target = target_path(name)
    for directory in (target.parent, *target.parent.parents):
        info = directory.stat()
        if directory.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Runtime update requires root-owned private write paths')
        if directory == ROOT.parent:
            break


@contextlib.contextmanager
def code_writer(name):
    if name.startswith('runtime/'):
        # Only the fixed, validated runtime PHP allowlist reaches this path.
        # Unlike app-owned trees, every ancestor must be protected from the app.
        if not allowed(name):
            raise ValueError('Forbidden runtime update')
        protected_runtime(name)
        yield
    else:
        with panel_user():
            yield


def health():
    management = ROOT / '.runtime-state/main/management.json'
    mode = json.loads(management.read_text()).get('mode') if management.exists() else 'local'
    if mode not in ('local', 'hosted'):
        raise ValueError('Invalid MAIN management mode')
    path = '/.well-known/horus-main' if mode == 'hosted' else '/horus_xc/login'
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    for attempt in range(20):
        try:
            with client.open('http://127.0.0.1:18080' + path, timeout=3) as response:
                if response.status == 200 and (mode == 'local' or json.loads(response.read(4097)) == {
                        'service': 'horus-main', 'management': 'hosted', 'status': 'ok'}):
                    return
        except Exception:
            pass
        time.sleep(1)
    raise RuntimeError('MAIN readiness check failed')


def restart():
    subprocess.run(['systemctl', 'restart', 'xcvm-independent-lab'], check=True, timeout=45)


def stop_web():
    subprocess.run(['systemctl', 'stop', 'xcvm-independent-lab'], check=True, timeout=45)


def signed_update_gate(candidate, current, role='main'):
    """An enrolled target never falls back to the legacy unsigned apply path.

    Only the independently installed root policy chooses trust. The local
    maintenance executor owns sequence reservations/recovery; this second gate
    rechecks signatures, pinned validity, current-version compatibility and the
    exact local bytes consumed by the older component updater.
    """
    marker = STATE / 'signed-mode.json'
    if not marker.exists() and not marker.is_symlink():
        return None
    import signed_release as signed
    policy = signed.strict_json(signed._read(signed.protected_path(marker), signed.MAX_MANIFEST))
    if set(policy) != {'schema', 'config'} or type(policy['schema']) is not int or policy['schema'] != 1 or not isinstance(policy['config'], str):
        raise ValueError('Invalid root signed-mode policy')
    config_path = signed.protected_path(policy['config'])
    config = signed.strict_json(signed._read(config_path, signed.MAX_MANIFEST))
    if type(config.get('schema')) is not int or config.get('schema') != 1 or config.get('role') != role or config.get('root') != str(ROOT) or config.get('update_state') != str(STATE) or not isinstance(config.get('trust'), str) or not isinstance(config.get('catalog'), str):
        raise ValueError('Signed-mode target configuration mismatch')
    trust = signed.protected_path(config['trust'])
    attestation = candidate.get('signed_release')
    if not isinstance(attestation, dict) or set(attestation) != {'manifest', 'signature', 'trust', 'release_id'} or attestation.get('trust') != str(trust):
        raise ValueError('Signed-mode update requires a verified local release attestation')
    if any(not isinstance(attestation.get(key), str) for key in ['manifest', 'signature', 'release_id']):
        raise ValueError('Invalid signed-mode release attestation')
    manifest = signed.protected_path(attestation['manifest'])
    signature = signed.protected_path(attestation['signature'])
    catalog = signed.protected_path(config['catalog'], directory=True)
    if manifest.name != signed.MANIFEST or signature != manifest.parent / signed.SIGNATURE or manifest.parent != catalog / attestation['release_id']:
        raise ValueError('Signed-mode release envelope path mismatch')
    document = signed.verify_release(manifest, signature, trust)
    if signed.release_id(document) != attestation['release_id'] or candidate.get('version') != document['version']:
        raise ValueError('Signed-mode release identity mismatch')
    # Replaying another job is refused by the executor's persistent high-water
    # sequence. Using zero here permits that executor to resume the same reserved
    # transaction without introducing an alternate trust/bypass switch.
    signed.assert_compatible(document, role, current, previous_sequence=0)
    roles = ('main_manifest', 'main_payload', 'node_installer') if role == 'main' else ('node_manifest', 'node_payload') if role == 'node' else ()
    if not roles:
        raise ValueError('Unsupported signed-mode component updater')
    expected = {document['artifacts'][name]['file']: name for name in roles}
    assets = candidate.get('assets')
    if not isinstance(assets, dict) or set(assets) != set(expected):
        raise ValueError('Signed-mode component asset roles mismatch')
    for filename, name in expected.items():
        path = manifest.parent / filename
        if assets[filename] != str(path):
            raise ValueError('Signed-mode updater only accepts its verified local artifact paths')
        signed.verify_artifact(document, name, path)
    return document


@contextlib.contextmanager
def pause_catalog():
    """Pause resumable imports while software is replaced; business rows stay intact."""
    if not (ROOT / 'runtime/catalog-mirror.php').is_file():
        yield
        return
    marker = STATE / 'catalog-mirror.pause'
    if marker.is_symlink():
        raise ValueError('Unexpected catalog maintenance marker')
    token = os.environ.get('_XCVM_CATALOG_PAUSE_TOKEN')
    if token and marker.is_file() and marker.stat().st_size < 128 and marker.read_text() == token:
        yield
        return
    STATE.mkdir(parents=True, exist_ok=True)
    token = str(os.getpid()) + ':' + str(time.time_ns())
    previous_token = os.environ.get('_XCVM_CATALOG_PAUSE_TOKEN')
    temporary = marker.with_name(marker.name + '.' + token.replace(':', '.'))
    descriptor = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o644)
    with os.fdopen(descriptor, 'w') as stream:
        stream.write(token)
        stream.flush()
        os.fsync(stream.fileno())
    temporary.replace(marker)
    os.environ['_XCVM_CATALOG_PAUSE_TOKEN'] = token
    timer = 'xcvm-catalog-mirror.timer'
    service = 'xcvm-catalog-mirror.service'
    def state(unit):
        result = subprocess.run(['systemctl', 'is-active', unit], capture_output=True, text=True, timeout=15)
        return result.stdout.strip()
    resume = False
    try:
        resume = state(timer) in {'active', 'activating'}
        if resume:
            subprocess.run(['systemctl', 'stop', timer], check=True, timeout=30)
        if state(service) in {'active', 'activating'}:
            subprocess.run(['systemctl', 'stop', service], check=True, timeout=90)
        yield
    finally:
        marker.unlink(missing_ok=True)
        if previous_token is None:
            os.environ.pop('_XCVM_CATALOG_PAUSE_TOKEN', None)
        else:
            os.environ['_XCVM_CATALOG_PAUSE_TOKEN'] = previous_token
        if resume and (ROOT / 'runtime/catalog-mirror.php').is_file():
            subprocess.run(['systemctl', 'start', timer], check=True, timeout=30)


def apply_update(candidate, current):
    with pause_catalog():
        return _apply_update(candidate, current)


def _apply_update(candidate, current):
    signed_update_gate(candidate, current)
    if version(candidate['version']) <= version(current):
        raise ValueError('MAIN update must be newer than installed')
    manifest = json.loads(get(candidate['assets'][MANIFEST], binary=True))
    files = validate_manifest(manifest, candidate['version'], current)
    # A legacy code update may contain GUI pages; a headless MAIN keeps them absent.
    if headless(ROOT):
        files = {name: digest for name, digest in files.items() if main_file(name)}
        if not files:
            raise ValueError('No MAIN business files in update')
    backup = STATE / 'backups' / (str(time.time_ns()) + '-' + current)
    backup.mkdir(parents=True, mode=0o700)
    old = {}
    with tempfile.TemporaryDirectory(prefix='xcvm-update-', dir=STATE) as temp:
        stage = pathlib.Path(temp)
        payload = stage / 'payload.tar.gz'
        payload.write_bytes(get(candidate['assets'][PAYLOAD], MAX_PACKAGE, True))
        extract_checked(payload, manifest, stage / 'files')
        installer=prepare_installer(candidate,manifest,stage)
        installer_published=False
        changed = {}
        for name, expected in files.items():
            target = target_path(name)
            protected_runtime(name)
            if target.is_file() and hashlib.sha256(target.read_bytes()).hexdigest() == expected:
                continue
            changed[name] = expected
            if name.endswith('.php'):
                # PHP is installation-owned: never execute it with root privileges.
                # Send verified bytes over stdin: staging stays root-private even
                # when the maintenance worker uses umask 077 or a private STATE.
                subprocess.run(['runuser', '-u', 'xcvm_lab', '--', str(ROOT / 'panel/src/bin/php/bin/php'), '-n', '-l'],
                               input=(stage / 'files' / name).read_bytes(), check=True, stdout=subprocess.DEVNULL, timeout=30)
            old[name] = target.exists()
            if target.exists():
                saved = backup / name
                saved.parent.mkdir(parents=True, exist_ok=True)
                # App-owned source can be renamed concurrently by its account.
                # Read it with that account's permissions so a raced link cannot
                # smuggle a root-only file into a later application rollback.
                with code_writer(name):
                    info=target.stat();previous=target.read_bytes()
                saved.write_bytes(previous)
                saved.chmod(info.st_mode&0o777)
        files = changed
        bridge=bool(files and headless(ROOT) and subprocess.run(['systemctl','is-active','--quiet','horus-main-management'],capture_output=True).returncode==0)
        (backup / 'restore.json').write_text(json.dumps({'version': current, 'files': old}))
        try:
            # Avoid serving a mixture of old and new application files.
            if files:
                if bridge:subprocess.run(['systemctl','stop','horus-main-management'],check=True,timeout=90)
                stop_web()
            for name in files:
                content = (stage / 'files' / name).read_bytes()
                with code_writer(name):
                    target = target_path(name)
                    target.parent.mkdir(parents=True, exist_ok=True)
                    atomic(target, content)
            if files:
                restart()
                if bridge:subprocess.run(['systemctl','start','horus-main-management'],check=True,timeout=90)
            health()
            if manifest.get('vendor_isolation') is True:
                isolate_vendor()
            if installer is not None:
                installer_published=True;publish_installer(installer)
            atomic(STATE / 'version.json', json.dumps({'version': candidate['version']}).encode())
        except Exception:
            if installer_published:
                if installer['previous'] is None:(STATE/'installer.json').unlink(missing_ok=True)
                else:atomic(STATE/'installer.json',installer['previous'])
            if files:
                if bridge:subprocess.run(['systemctl','stop','horus-main-management'],check=True,timeout=90)
                stop_web()
            for name, existed in old.items():
                content = (backup / name).read_bytes() if existed else None
                mode = (backup / name).stat().st_mode & 0o777 if existed else 0o644
                with code_writer(name):
                    target = target_path(name)
                    if existed:
                        atomic(target, content, mode)
                    else:
                        target.unlink(missing_ok=True)
            if files:
                restart()
                if bridge:subprocess.run(['systemctl','start','horus-main-management'],check=True,timeout=90)
            health()
            raise
    return str(backup)


def tick():
    installed = json.loads((ROOT / 'installed.json').read_text())
    if installed.get('repository') != REPOSITORY or installed.get('role') != 'main':
        raise ValueError('Only an independent MAIN installation is supported')
    current = json.loads((STATE / 'version.json').read_text())['version'] if (STATE / 'version.json').exists() else installed['version']
    version(current)
    status = json.loads((STATE / 'status.json').read_text()) if (STATE / 'status.json').exists() else {}
    request = STATE / 'requests/request.json'
    action = None
    if request.exists() and not request.is_symlink():
        try:
            if request.stat().st_size > 1024:
                raise ValueError('Oversized update request')
            action = json.loads(request.read_text())
        finally:
            request.unlink(missing_ok=True)
    now = int(time.time())
    if not action and now - status.get('checked_at', 0) < 3600:
        return
    try:
        import node_update
        atomic(STATE / 'node-releases.json', json.dumps({'state': 'ready', 'checked_at': now, 'releases': node_update.catalog()}).encode())
    except Exception as error:
        atomic(STATE / 'node-releases.json', json.dumps({'state': 'error', 'checked_at': now, 'releases': [], 'error': str(error)[:800]}).encode())
    status.update(current=current, state='checking', error='', checked_at=now)
    save(status)
    try:
        candidate = discover(current)
        if candidate:
            manifest = json.loads(get(candidate['assets'][MANIFEST], binary=True))
            validate_manifest(manifest, candidate['version'], current)
        status.update(latest=candidate['version'] if candidate else None,
                      url=candidate['url'] if candidate else None, notes=candidate['notes'] if candidate else '',
                      state='available' if candidate else 'current')
        if action and action.get('action') == 'apply':
            if not candidate or action.get('version') != candidate['version']:
                raise ValueError('Release changed; review the latest version before updating')
            status['state'] = 'updating'
            save(status)
            status['backup'] = apply_update(candidate, current)
            status.update(current=candidate['version'], latest=None, state='updated', updated_at=int(time.time()))
    except Exception as error:
        status.update(state='error', error=str(error)[:800])
    save(status)


def main():
    import fcntl
    if os.geteuid() != 0:
        raise SystemExit('Run the installed worker as root')
    if sys.argv[1:] == ['isolate-vendor']:
        isolate_vendor()
        return
    with (STATE / 'worker.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return
        tick()


if __name__ == '__main__':
    main()
