"""Build and verify one private MAIN/LB/GUI candidate; never publish or deploy it."""
import argparse
import hashlib
import json
import pathlib
import re
import subprocess
import sys
import tarfile

import build
import build_full_ui
from build_lifecycle_catalog import catalog
from install import validate_archive, validate_runtime
import update_worker
import node_update

IDENTITY = ('repository', 'version', 'source_commit', 'source_sha256')
MANIFEST = 'horus-suite.json'


def digest(path):
    result = hashlib.sha256()
    with pathlib.Path(path).open('rb') as stream:
        while chunk := stream.read(1024 * 1024):
            result.update(chunk)
    return result.hexdigest()


def release(path):
    with tarfile.open(path) as archive:
        validate_archive(archive)
        value = json.load(archive.extractfile('release.json'))
        validate_runtime(archive, value)
    return value


def member_hashes(path):
    """Read gzip members once; seeking backwards repeatedly inflates whole archives."""
    result = {}
    with tarfile.open(path, 'r|gz') as archive:
        for member in archive:
            name = pathlib.PurePosixPath(member.name)
            if not member.isfile() or name.is_absolute() or '..' in name.parts or '\\' in member.name or member.name in result:
                raise ValueError('Unsafe suite archive member')
            checksum = hashlib.sha256()
            stream = archive.extractfile(member)
            while chunk := stream.read(1024 * 1024):
                checksum.update(chunk)
            result[member.name] = checksum.hexdigest()
    return result


def verify(directory):
    directory = pathlib.Path(directory).resolve()
    document = json.loads((directory / MANIFEST).read_text())
    if document.get('schema') != 1 or not re.fullmatch('[a-f0-9]{40}', document.get('source_commit', '')):
        raise ValueError('A committed suite identity is required')
    components = document['components']
    required = {'main', 'node', 'hosted_main', 'gui', 'catalog', 'main_update', 'main_payload', 'node_update', 'node_payload'}
    if set(components) != required:
        raise ValueError('Incomplete suite components')
    paths = {}
    for name, record in components.items():
        relative = pathlib.PurePosixPath(record['file'])
        path = directory / relative
        if relative.is_absolute() or '..' in relative.parts or '\\' in record['file'] or path.is_symlink() or not path.is_file() or not path.resolve().is_relative_to(directory):
            raise ValueError('Invalid suite component path')
        if digest(path) != record['sha256']:
            raise ValueError('Suite checksum mismatch: ' + name)
        paths[name] = path
    metadata = {name: release(paths[name]) for name in ('main', 'node', 'hosted_main')}
    for name, value in metadata.items():
        if any(value.get(key) != document.get(key) for key in IDENTITY):
            raise ValueError('Suite identity mismatch: ' + name)
        if value['role'] != ('node' if name == 'node' else 'main'):
            raise ValueError('Suite role mismatch')
    if metadata['hosted_main'].get('management_profile') != 'hosted-full':
        raise ValueError('Headless MAIN required')
    with tarfile.open(paths['hosted_main']) as archive:
        if any(not update_worker.main_file(name) for name in archive.getnames()):
            raise ValueError('Headless MAIN contains graphical controllers or templates')
        embedded = metadata['hosted_main']['node_package']
        stream = archive.extractfile(embedded['path'])
        checksum = hashlib.sha256()
        while chunk := stream.read(1024 * 1024):
            checksum.update(chunk)
        checksum = checksum.hexdigest()
        if checksum != embedded['sha256'] or checksum != digest(paths['node']) or embedded['version'] != document['version']:
            raise ValueError('Embedded LB does not match the suite')
    config = json.loads(paths['catalog'].read_text())
    if config['version'] != document['version'] or config['source_commit'] != document['source_commit'] or config['sha256'] != digest(paths['hosted_main']) or pathlib.Path(config['package']).resolve() != paths['hosted_main']:
        raise ValueError('Catalog does not identify the hosted MAIN')
    gui_hashes, main_hashes = member_hashes(paths['gui']), member_hashes(paths['main'])
    with tarfile.open(paths['gui']) as gui:
        value = json.load(gui.extractfile('full-ui-source.json'))
        if value.get('release') != {key: document[key] for key in IDENTITY}:
            raise ValueError('GUI identity does not match MAIN/LB')
        if set(gui_hashes) != set(value['source_sha256']) | {'full-ui-source.json'}:
            raise ValueError('Unexpected GUI source files')
        for name, checksum in value['source_sha256'].items():
            if gui_hashes.get(name) != checksum:
                raise ValueError('GUI source checksum mismatch')
            if name in main_hashes and main_hashes[name] != checksum:
                raise ValueError('GUI and MAIN source differ: ' + name)
    for name, payload in [('main_update', 'main_payload'), ('node_update', 'node_payload')]:
        value = json.loads(paths[name].read_text())
        if any(value.get(key) != document.get(key) for key in IDENTITY) or value['sha256'] != digest(paths[payload]):
            raise ValueError('Update identity mismatch: ' + name)
        if name=='main_update' and value.get('node_installer')!={'asset':paths['node'].name,'sha256':digest(paths['node'])}:
            raise ValueError('MAIN update does not carry the matching LB installer')
    return document


def candidate(args):
    repository = args.source.resolve()
    if subprocess.check_output(['git', '-C', str(repository), 'status', '--porcelain'], text=True).strip():
        raise ValueError('Commit the reviewed source before building a suite')
    revision = subprocess.check_output(['git', '-C', str(repository), 'rev-parse', 'HEAD'], text=True).strip()
    output = args.output.resolve()
    if output.exists() or args.source_output.exists():
        raise ValueError('Use new source and suite directories')
    build.PROJECT = repository
    source = build.copy_source(args.source_output.resolve())
    configuration = json.loads((source / 'deployment/repository.json').read_text())
    version = configuration['release']
    if any(update_worker.version(value) >= update_worker.version(version) for value in args.from_version):
        raise ValueError('Updates must advance the previous distribution')
    build.build(source, output, args.php_runtime, args.go_runtime, version,
                migration_extensions=args.migration_extensions, native_agent_gzip=args.native_agent_gzip)
    main = output / 'xcvm-independent-main-linux-amd64.tar.gz'
    identity = {key: release(main)[key] for key in IDENTITY}
    if identity['source_commit'] != revision:
        raise ValueError('Source changed during the suite build')
    catalog(main, args.management_binary, output / 'catalog')
    build_full_ui.ROOT = source
    build_full_ui.build(output / 'horus-full-ui.tar.gz', args.php, identity)
    common = ['--output', str(output), '--version', version]
    for previous in args.from_version:
        common += ['--from-version', previous]
    subprocess.run([sys.executable, str(repository / 'deployment/build_update.py'), '--source', str(repository),
                    '--management-profile', 'hosted-full', *common], check=True)
    subprocess.run([sys.executable, str(repository / 'deployment/build_node_update.py'),
                    '--source-payload', str(output / 'xcvm-independent-node-linux-amd64.tar.gz'), *common], check=True)
    for name in (update_worker.MANIFEST, node_update.MANIFEST):
        path = output / name
        value = json.loads(path.read_text())
        value.update(identity)
        if name==update_worker.MANIFEST:
            node=output/'xcvm-independent-node-linux-amd64.tar.gz'
            value['node_installer']={'asset':node.name,'sha256':digest(node)}
        path.write_text(json.dumps(value, indent=2) + '\n')
    names = {'main': main.name, 'node': 'xcvm-independent-node-linux-amd64.tar.gz',
             'hosted_main': 'catalog/hosted-main.tar.gz', 'catalog': 'catalog/catalog.json',
             'gui': 'horus-full-ui.tar.gz', 'main_update': update_worker.MANIFEST,
             'main_payload': update_worker.PAYLOAD, 'node_update': node_update.MANIFEST,
             'node_payload': node_update.PAYLOAD}
    document = {'schema': 1, **identity, 'publication': 'private-candidate',
                'components': {name: {'file': file, 'sha256': digest(output / file)} for name, file in names.items()}}
    (output / MANIFEST).write_text(json.dumps(document, indent=2) + '\n')
    verify(output)
    (output / 'SHA256SUMS').write_text(''.join(digest(path) + '  ' + path.relative_to(output).as_posix() + '\n'
        for path in sorted(output.rglob('*')) if path.is_file() and path.name != 'SHA256SUMS'))
    return document


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--verify', type=pathlib.Path)
    parser.add_argument('--source', type=pathlib.Path)
    parser.add_argument('--source-output', type=pathlib.Path)
    parser.add_argument('--output', type=pathlib.Path)
    parser.add_argument('--php-runtime', type=pathlib.Path)
    parser.add_argument('--go-runtime', type=pathlib.Path)
    parser.add_argument('--management-binary', type=pathlib.Path)
    parser.add_argument('--migration-extensions', type=pathlib.Path)
    parser.add_argument('--native-agent-gzip', type=pathlib.Path)
    parser.add_argument('--from-version', action='append')
    parser.add_argument('--php', default='php')
    arguments = parser.parse_args()
    if arguments.verify:
        result = verify(arguments.verify)
    else:
        for name in ['source', 'source_output', 'output', 'php_runtime', 'go_runtime', 'management_binary',
                     'migration_extensions', 'native_agent_gzip', 'from_version']:
            if not getattr(arguments, name):
                parser.error('--' + name.replace('_', '-') + ' is required for building')
        result = candidate(arguments)
    print(json.dumps({key: result[key] for key in ('version', 'source_commit', 'publication')}))
