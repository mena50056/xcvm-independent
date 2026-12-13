"""Build an allowlisted source checkout and separate MAIN/node release assets."""
import argparse
import hashlib
import gzip
import contextlib
import io
import json
import pathlib
import re
import shutil
import subprocess
import tarfile
from platforms import LEGACY_PLATFORM, SUPPORTED_PLATFORMS

PROJECT = pathlib.Path(__file__).resolve().parents[1]
FORBIDDEN_PARTS = {'private', '.runtime-state', '.test-state', '.tmp', '.git', 'node_modules', '__pycache__', '.cache'}
FORBIDDEN_SUFFIXES = {'.log', '.enc', '.key', '.pem', '.sqlite', '.pyc'}


def add(archive, name, data, executable=False):
    item = tarfile.TarInfo(name)
    item.size = len(data)
    item.mode = 0o755 if executable else 0o644
    item.mtime = 0
    archive.addfile(item, io.BytesIO(data))


@contextlib.contextmanager
def release_archive(path):
    with path.open('wb') as raw:
        with gzip.GzipFile(filename='', mode='wb', compresslevel=3, fileobj=raw, mtime=0) as compressed:
            with tarfile.open(fileobj=compressed, mode='w') as archive:
                yield archive


def copy_source(destination):
    if destination.exists():
        raise ValueError('Build destination already exists; choose a new directory')
    destination.mkdir(parents=True)
    for top in ['runtime', 'deployment', 'panel/src', 'panel/docs', 'native/fanout', 'native/management', 'native/horus-protocol', 'tests', 'panel/tests', 'hosted-ui']:
        for path in sorted((PROJECT / top).rglob('*')):
            rel = path.relative_to(PROJECT)
            parts = rel.parts
            if not path.is_file() or path.is_symlink() or set(parts) & FORBIDDEN_PARTS:
                continue
            if path.suffix.lower() in FORBIDDEN_SUFFIXES:
                continue
            if path.name.endswith(('.phar', '.tar.gz', '.zip', '.sqlite-journal')):
                continue
            if top == 'runtime' and path.name in ('test-source.py', 'hls-producer.py'):
                continue
            if top == 'panel/src':
                child = parts[2:]
                if child[0] in ('config', 'tmp', 'signals', 'content', 'storage', 'backups'):
                    continue
                if child[0] == 'bin' and child != ('bin', 'install', 'database.sql'):
                    continue
                if path.name in ('config.ini', 'php.ini', 'RELEASE_ID'):
                    continue
            target = destination / rel
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(path, target)
    for filename in ['README.md', 'NOTICE.md', '.gitignore']:
        shutil.copyfile(PROJECT / filename, destination / filename)
    shutil.copyfile(PROJECT / 'panel/LICENSE' if (PROJECT / 'panel/LICENSE').is_file() else PROJECT / 'LICENSE', destination / 'LICENSE')
    workflow = destination / '.github/workflows/verify.yml'
    workflow.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(PROJECT / '.github/workflows/verify.yml', workflow)
    return destination


def runtime_files(php_archive, tools_archive):
    files = {}
    for source, prefix in [(php_archive, 'bin/php/'), (tools_archive, 'bin/xc_')]:
        with tarfile.open(source) as archive:
            for member in archive:
                name = member.name.removeprefix('./').removeprefix('panel/src/')
                if not member.isfile() or not name.startswith(prefix):
                    continue
                if prefix == 'bin/php/':
                    extension = pathlib.PurePosixPath(name).name
                    allowed_extension = '/lib/php/extensions/' in name and extension in {
                        'igbinary.so', 'redis.so', 'ssh2.so', 'maxminddb.so', 'opcache.so'}
                    if name != 'bin/php/bin/php' and not allowed_extension:
                        continue
                if prefix == 'bin/xc_' and name not in ('bin/xc_agent/xc_agent', 'bin/xc_fanout/xc_fanout'):
                    continue
                if any(s in name.lower() for s in ('xcvm_core', 'ioncube', 'php.ini', 'php-fpm.conf')):
                    continue
                if '..' in pathlib.PurePosixPath(name).parts or name.startswith('/'):
                    raise ValueError('Unsafe runtime input')
                files['panel/src/' + name] = archive.extractfile(member).read()
    for name in ['panel/src/bin/php/bin/php', 'panel/src/bin/xc_agent/xc_agent', 'panel/src/bin/xc_fanout/xc_fanout']:
        if name not in files:
            raise ValueError('Missing runtime input: ' + name)
    return files


def build(source, output, php_archive, tools_archive, version, native_agent=None, migration_extensions=None, native_agent_gzip=None):
    configuration = json.loads((source / 'deployment/repository.json').read_text())
    repository = configuration['repository']
    if configuration.get('release', version) != version:
        raise ValueError('Fresh release version must match deployment/repository.json')
    output.mkdir(parents=True, exist_ok=True)
    runtime = runtime_files(php_archive, tools_archive)
    if native_agent is not None:
        runtime['panel/src/bin/xc_agent/xc_agent'] = pathlib.Path(native_agent).read_bytes()
    native_manifest = json.loads((source / 'deployment/native-agent.json').read_text())
    if hashlib.sha256(runtime['panel/src/bin/xc_agent/xc_agent']).hexdigest() != native_manifest['binary_sha256']:
        raise ValueError('The bundled agent must match the tested native-agent manifest')

    required_extensions = {'igbinary.so', 'redis.so', 'ssh2.so', 'maxminddb.so', 'opcache.so'}
    if not required_extensions <= {pathlib.PurePosixPath(name).name for name in runtime}:
        raise ValueError('PHP runtime is missing a required Horus extension')
    migration=None
    if (source/'panel/src/Domain/Migration/MigrationService.php').is_file():
        if migration_extensions is None:raise ValueError('MAIN backup conversion requires a verified migration runtime bundle')
        from migration_runtime import load_bundle
        extra,migration=load_bundle(migration_extensions,runtime['panel/src/bin/php/bin/php']);runtime.update(extra)
    try:
        revision = subprocess.check_output(['git', '-C', str(PROJECT), 'rev-parse', 'HEAD'], stderr=subprocess.DEVNULL, text=True).strip()
        if subprocess.check_output(['git', '-C', str(PROJECT), 'status', '--porcelain'], text=True).strip():
            revision = None
    except subprocess.CalledProcessError:
        revision = None
    node_package = None
    source_hash = hashlib.sha256()
    for file in sorted(source.rglob('*')):
        if file.is_file():
            source_hash.update(file.relative_to(source).as_posix().encode() + b'\0' + hashlib.sha256(file.read_bytes()).digest())
    for role in ['node', 'main']:
        filename = f'xcvm-independent-{role}-linux-amd64.tar.gz'
        target = output / filename
        with release_archive(target) as archive:
            binaries = {name: hashlib.sha256(data).hexdigest() for name, data in runtime.items() if role == 'main' or '/bin/php/' not in name}
            metadata = {'schema': 2, 'role': role, 'version': version, 'repository': repository, 'platform': LEGACY_PLATFORM, 'supported_platforms': list(SUPPORTED_PLATFORMS), 'experimental': True, 'source_commit': revision, 'source_sha256': source_hash.hexdigest(), 'runtime_sha256': binaries}
            if role == 'main':
                metadata['node_package'] = node_package
                if migration is not None:metadata['migration_runtime']=migration
            add(archive, 'release.json', json.dumps(metadata, sort_keys=True).encode())
            for file in sorted(source.rglob('*')):
                if not file.is_file():
                    continue
                rel = file.relative_to(source).as_posix()
                if not rel.startswith(('runtime/', 'deployment/', 'panel/src/')) and rel not in ('LICENSE', 'NOTICE.md'):
                    continue
                if role == 'node' and rel.startswith(('panel/', 'runtime/')):
                    continue
                add(archive, rel, file.read_bytes(), file.suffix == '.sh')
            for name, data in runtime.items():
                if role == 'node' and '/bin/php/' in name:
                    continue
                add(archive, name, data, '/bin/' in name or name.endswith(('.so', '.sh')))
            if role == 'main':
                add(archive, node_package['path'], (output / node_package['asset']).read_bytes())
        h=hashlib.sha256()
        with target.open('rb') as stream:
            while chunk := stream.read(1024*1024):
                h.update(chunk)
        digest=h.hexdigest()
        if role == 'node':
            node_package = {'path': 'deployment/node-package.tar.gz', 'asset': filename, 'version': version, 'sha256': digest}
    # Bootstrap utilities are usable without fetching any vendor installer.
    # Ship the exact native agent alongside the embedded copy for verified fallback.
    buffer = io.BytesIO()
    with gzip.GzipFile(filename='', mode='wb', fileobj=buffer, compresslevel=9, mtime=0) as compressed:
        compressed.write(runtime['panel/src/bin/xc_agent/xc_agent'])
    agent_bytes = buffer.getvalue()
    if native_agent_gzip is not None:
        agent_bytes=pathlib.Path(native_agent_gzip).read_bytes()
        if gzip.decompress(agent_bytes)!=runtime['panel/src/bin/xc_agent/xc_agent']:
            raise ValueError('Compressed native agent binary mismatch')
    if native_manifest.get('sha256') and hashlib.sha256(agent_bytes).hexdigest() != native_manifest['sha256']:
        raise ValueError('Compressed native agent must match native-agent.json')
    (output / 'xc_agent-linux-amd64.gz').write_bytes(agent_bytes)
    for name in ['install.py', 'fetch_release.py', 'platforms.py', 'bootstrap-main-ip.sh']:
        shutil.copyfile(source / 'deployment' / name, output / name)
    files = sorted(path for path in output.iterdir() if path.is_file() and path.name != 'SHA256SUMS')
    (output / 'SHA256SUMS').write_text(''.join(hashlib.sha256(path.read_bytes()).hexdigest() + '  ' + path.name + '\n' for path in files))


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--source-output', type=pathlib.Path, required=True)
    p.add_argument('--release-output', type=pathlib.Path, required=True)
    p.add_argument('--php-runtime', type=pathlib.Path, required=True)
    p.add_argument('--go-runtime', type=pathlib.Path, required=True)
    p.add_argument('--native-agent', type=pathlib.Path, help='Use the tested agent binary pinned in native-agent.json')
    p.add_argument('--migration-extensions', type=pathlib.Path, help='Verified MAIN PHP SQLite/ZIP bundle directory')
    p.add_argument('--native-agent-gzip', type=pathlib.Path, help='Exact pinned agent gzip, avoiding host zlib differences')
    p.add_argument('--version', required=True)
    a = p.parse_args()
    if not re.fullmatch(r'v[0-9][A-Za-z0-9_.-]*', a.version):
        raise SystemExit('Invalid version')
    source = copy_source(a.source_output.resolve())
    build(source, a.release_output.resolve(), a.php_runtime, a.go_runtime, a.version, a.native_agent, a.migration_extensions, a.native_agent_gzip)
    print('Sanitized checkout and release assets built')


if __name__ == '__main__':
    main()
