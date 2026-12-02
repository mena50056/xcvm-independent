"""Fresh-server installer. It refuses existing deployments on every host."""
import argparse
import hashlib
import ipaddress
import json
import os
import pathlib
import re
import subprocess
import tarfile
import tempfile
from fetch_release import fetch_release

ROOT = pathlib.Path('/opt/horus_xc')
MIGRATION_ABI='no-debug-non-zts-20230831'
MIGRATION_DIRECTORY='panel/src/bin/php/lib/php/extensions/'+MIGRATION_ABI
MIGRATION_MODULES=('pdo_sqlite.so','zip.so')
MIGRATION_PHP='panel/src/bin/php/bin/php'
MIGRATION_SOURCES={'8.3.36':'dd54693aa334c5c4d72e9aee96b082c2473750a18a6c1d105789c93a3b1692fd'}

def migration_descriptor(value,runtime):
    if not isinstance(value,dict) or value.get('schema')!=1 or value.get('abi')!=MIGRATION_ABI:raise ValueError('Migration PHP ABI metadata required')
    php=value.get('php',{})
    if not isinstance(php,dict) or not isinstance(runtime,dict):raise ValueError('Migration PHP checksum metadata required')
    version=php.get('version')
    if version not in MIGRATION_SOURCES or value.get('source_sha256')!=MIGRATION_SOURCES[version] or php.get('zts') is not False or php.get('debug') is not False:raise ValueError('Verified matching migration PHP source required')
    if not isinstance(php.get('binary_sha256'),str) or not re.fullmatch('[a-f0-9]{64}',php['binary_sha256']) or php['binary_sha256']!=runtime.get(MIGRATION_PHP):raise ValueError('Migration extensions must match the bundled PHP binary')
    modules=value.get('extensions',{})
    if not isinstance(modules,dict) or set(modules)!=set(MIGRATION_MODULES):raise ValueError('Both migration PHP extensions are required')
    for name,digest in modules.items():
        if not isinstance(digest,str) or not re.fullmatch('[a-f0-9]{64}',digest) or runtime.get(MIGRATION_DIRECTORY+'/'+name)!=digest:raise ValueError('Migration extension checksum metadata mismatch')
    return value

def validate_migration_runtime(archive,metadata):
    names=set(archive.getnames());required=metadata.get('role')=='main' and 'panel/src/Domain/Migration/MigrationService.php' in names;value=metadata.get('migration_runtime')
    if not required and value is None:return
    if metadata.get('role')!='main' or value is None:raise ValueError('MAIN backup conversion requires a verified migration runtime')
    migration_descriptor(value,metadata.get('runtime_sha256',{}))
    for name in MIGRATION_MODULES:
        path=MIGRATION_DIRECTORY+'/'+name
        if path not in names or hashlib.sha256(archive.extractfile(path).read()).hexdigest()!=value['extensions'][name]:raise ValueError('Bundled migration extension missing or changed')


def check_fresh_host(root=ROOT, role='main', address=None):
    """Read-only host checks, shared by CLI and authenticated LB installation."""
    if os.geteuid() != 0:
        raise ValueError('Run as root on a fresh server')
    release = dict(line.split('=', 1) for line in pathlib.Path('/etc/os-release').read_text().splitlines() if '=' in line)
    if release.get('ID', '').strip('"') != 'ubuntu' or release.get('VERSION_ID', '').strip('"') != '22.04' or os.uname().machine != 'x86_64':
        raise ValueError('Ubuntu 22.04 amd64 is required')
    markers = [root, '/home/horus_xc', '/home/xc_vm', '/opt/xcvm-independent-lab', '/home/xtreamcodes', '/home/xui', '/opt/xui', '/home/streamcreed', '/var/lib/mysql/xc_vm', '/var/lib/mysql/xcvm_lab_main', '/var/lib/mysql/xcvm_lab_migrate', '/var/lib/mysql/xtream_iptvpro', '/var/lib/mysql/xui', '/etc/systemd/system/xcvm-independent-lab.service', '/etc/systemd/system/xcvm-independent-agent.service', '/etc/systemd/system/xc_vm.service', '/etc/systemd/system/xui.service', '/etc/init.d/xc_vm', '/etc/init.d/xtreamcodes']
    for name in markers:
        path = pathlib.Path(name)
        if path.exists() or path.is_symlink():
            raise ValueError('Existing panel detected: ' + str(path))
    for account in ['xcvm_lab', 'xc_vm']:
        if subprocess.run(['id', account], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0:
            raise ValueError('Existing panel service account detected')
    ports = [80, 443, 8080, 18080] + ([3306, 6379] if role == 'main' else [])
    expression = '( ' + ' or '.join('sport = :' + str(port) for port in ports) + ' )'
    if subprocess.check_output(['ss', '-H', '-lnt', expression], text=True).strip():
        raise ValueError('Required service ports are occupied; existing services will not be changed')
    if address:
        interfaces = json.loads(subprocess.check_output(['ip', '-j', '-4', 'address'], text=True))
        if address not in [item['local'] for interface in interfaces for item in interface.get('addr_info', []) if item.get('family') == 'inet']:
            raise ValueError('Requested server IP is not assigned to this host')


def validate_tls(cert, key, host):
    for name in [cert, key]:
        if not pathlib.Path(name).is_file():
            raise ValueError('TLS certificate/key file is missing')
    def run(args):
        return subprocess.run(['openssl', *map(str, args)], check=True, capture_output=True, timeout=10).stdout
    run(['x509', '-in', cert, '-noout', '-checkend', '86400'])
    try:
        ipaddress.ip_address(host)
        identity = '-verify_ip'
    except ValueError:
        identity = '-verify_hostname'
    run(['verify', '-CAfile', cert, '-partial_chain', '-purpose', 'sslserver', identity, host, cert])
    if run(['x509', '-in', cert, '-pubkey', '-noout']) != run(['pkey', '-in', key, '-pubout']):
        raise ValueError('TLS certificate and private key do not match')


def local_package(path, checksum_file):
    path = pathlib.Path(path)
    if not path.is_file() or path.is_symlink():
        raise ValueError('A regular local package is required')
    entries = {}
    for line in pathlib.Path(checksum_file).read_text().splitlines():
        digest, name = line.split(None, 1)
        name = name.lstrip('* ')
        if not re.fullmatch('[a-f0-9]{64}', digest) or name in entries:
            raise ValueError('Invalid local checksum manifest')
        entries[name] = digest
    if entries.get(path.name) != hashlib.sha256(path.read_bytes()).hexdigest():
        raise ValueError('Local package checksum mismatch')
    return path


def validate_runtime(archive, metadata):
    hosted = metadata.get('role') == 'main' and metadata.get('management_profile') == 'hosted-full'
    if hosted and 'runtime/bin/horus-management' not in metadata.get('runtime_sha256', {}):
        raise ValueError('Hosted MAIN management binary checksum is required')
    for name, expected in metadata.get('runtime_sha256', {}).items():
        permitted = name.startswith('panel/src/bin/') or (hosted and name == 'runtime/bin/horus-management')
        if not permitted or not re.fullmatch('[a-f0-9]{64}', expected):
            raise ValueError('Invalid runtime checksum metadata')
        if hashlib.sha256(archive.extractfile(name).read()).hexdigest() != expected:
            raise ValueError('Bundled runtime checksum mismatch: ' + name)
    validate_migration_runtime(archive,metadata)


def validate_archive(archive):
    names = set()
    for member in archive.getmembers():
        p = pathlib.PurePosixPath(member.name)
        if p.is_absolute() or '..' in p.parts or '\\' in member.name:
            raise ValueError('Unsafe archive path')
        if not member.isfile() or member.name in names:
            raise ValueError('Only unique regular files are accepted')
        if p.parts[0] not in ('runtime', 'deployment', 'panel', 'LICENSE', 'NOTICE.md', 'release.json'):
            raise ValueError('Unexpected archive member')
        if 'xcvm_core.so' in member.name or 'ioncube' in member.name.lower():
            raise ValueError('Original extension is forbidden')
        names.add(member.name)


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--role', choices=['main', 'node'], required=True)
    p.add_argument('--repository', default='mena50056/xcvm-independent')
    p.add_argument('--tag', required=True)
    p.add_argument('--token-file', help='Optional: private repositories only')
    p.add_argument('--server-ip', required=True)
    p.add_argument('--admin-user', default='admin')
    p.add_argument('--ui-origin', help='Required by an optional hosted-full MAIN archive')
    p.add_argument('--hostname')
    p.add_argument('--enrollment-file')
    p.add_argument('--tls-cert')
    p.add_argument('--tls-key')
    p.add_argument('--main-ca-file', help='Optional extra trust for a private MAIN certificate')
    p.add_argument('--http-port', type=int, default=80)
    p.add_argument('--https-port', type=int, default=443)
    p.add_argument('--package-file', help='Use an already transferred, checksum-verified release bundle')
    p.add_argument('--checksum-file')
    p.add_argument('--plan', action='store_true')
    p.add_argument('--allow-original-test-host', action='store_true', help='Legacy compatibility option; no longer required')
    a = p.parse_args()
    if bool(a.tls_cert) != bool(a.tls_key):
        raise SystemExit('Supply both --tls-cert and --tls-key')
    if bool(a.package_file) != bool(a.checksum_file):
        raise SystemExit('Supply both --package-file and --checksum-file')
    if not 1 <= a.http_port <= 65535 or not 1 <= a.https_port <= 65535 or a.http_port == a.https_port:
        raise SystemExit('Invalid or conflicting HTTP/HTTPS ports')
    if a.role == 'main' and (a.http_port, a.https_port) != (80, 443):
        raise SystemExit('MAIN uses public HTTP 80 and HTTPS 443')
    address = ipaddress.ip_address(a.server_ip)
    if address.version != 4:
        raise SystemExit('This experimental installer currently supports IPv4')
    if a.hostname and (not re.fullmatch(r'(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', a.hostname) or a.hostname==str(address)):
        raise SystemExit('Invalid DNS hostname')
    if a.role == 'main' and not a.tls_cert:
        if a.hostname:
            raise SystemExit('A DNS hostname requires --tls-cert and --tls-key')
        if not address.is_global:
            raise SystemExit('Public IP TLS needs a public IPv4; provide --tls-cert and --tls-key for a private network')
    if a.role == 'node' and not a.tls_cert and address.is_global and a.http_port != 80:
        raise SystemExit('Native node public IP TLS renewal requires HTTP port 80')
    if not a.plan:
        if os.geteuid() != 0:
            raise SystemExit('Run as root on a fresh server')
    if pathlib.Path('/home/horus_xc').exists() or pathlib.Path('/home/horus_xc').is_symlink() or pathlib.Path('/opt/xcvm-independent-lab').exists() or pathlib.Path('/opt/xcvm-independent-lab').is_symlink() or ROOT.exists() or ROOT.is_symlink() or pathlib.Path('/home/xc_vm').exists() or pathlib.Path('/home/xc_vm').is_symlink():
        raise SystemExit('Existing panel detected; reinstall/upgrade is deliberately refused')
    if a.role == 'node' and not a.enrollment_file:
        raise SystemExit('A private node enrollment JSON from MAIN is required')
    print(json.dumps({'repository': a.repository, 'tag': a.tag, 'role': a.role,
                      'root': str(ROOT), 'server_ip': str(address), 'existing_server': 'refused'}))
    if a.plan:
        return
    check_fresh_host(ROOT, a.role, str(address))
    if a.tls_cert:
        validate_tls(a.tls_cert, a.tls_key, a.hostname or str(address))
    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix='xcvm-release-') as temp:
        package = local_package(a.package_file, a.checksum_file) if a.package_file else fetch_release(a.repository, a.tag, a.role, a.token_file, temp)
        with tarfile.open(package) as archive:
            validate_archive(archive)
            metadata = json.load(archive.extractfile('release.json'))
            if metadata['role'] != a.role or metadata['version'] != a.tag or metadata['repository'] != a.repository:
                raise ValueError('Release metadata mismatch')
            validate_runtime(archive, metadata)
            if metadata.get('management_profile')=='hosted-full':
                from ui_mode import ui_origin
                a.ui_origin=ui_origin(a.ui_origin)
            ROOT.mkdir(mode=0o755)
            # Members were all validated as regular files; never extract links/devices.
            for member in archive.getmembers():
                target = ROOT / member.name
                target.parent.mkdir(parents=True, exist_ok=True)
                with archive.extractfile(member) as src, target.open('xb') as dst:
                    while chunk := src.read(1024 * 1024):
                        dst.write(chunk)
                target.chmod(member.mode & 0o755)
    # Only the validated bundle's setup is run. Credentials stay in a private file.
    options = ROOT / '.install-options.json'
    options.write_text(json.dumps(vars(a)))
    options.chmod(0o600)
    try:
        subprocess.run(['bash', str(ROOT / 'deployment/setup.sh'), a.role], check=True)
    finally:
        options.unlink(missing_ok=True)


if __name__ == '__main__':
    main()
