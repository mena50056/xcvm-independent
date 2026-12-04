"""Offline Ed25519 signing tools. Never publish trust, deploy code or contact MAIN."""
import argparse
import base64
import hashlib
import io
import json
import os
import pathlib
import shutil
import stat
import subprocess
import tarfile
import tempfile
import time

import signed_release as signed


def _command(*args):
    return subprocess.run(['openssl', *map(str, args)], capture_output=True, check=True, timeout=30).stdout


def digest(path):
    checksum = hashlib.sha256()
    with pathlib.Path(path).open('rb') as stream:
        while chunk := stream.read(1024 * 1024):
            checksum.update(chunk)
    return checksum.hexdigest()


def component_json(path, role):
    """Parse a bounded component document without widening the signed envelope.

    MAIN's existing file-hash map is much larger than the small signed release
    envelope. Its separate 2MiB artifact limit applies here; NODE remains64KiB.
    Duplicate keys/non-finite values still fail before signing compatibility.
    """
    if role not in ['main_manifest', 'node_manifest']:
        raise ValueError('Unsupported component manifest role')
    raw=signed._read(path, signed.ARTIFACTS[role][1])
    def nonfinite(value):
        raise ValueError('Non-finite component JSON number')
    try:
        document=json.loads(raw.decode('utf-8'),object_pairs_hook=signed._pairs,parse_constant=nonfinite)
    except (UnicodeError,json.JSONDecodeError,RecursionError) as error:
        raise ValueError('Invalid component manifest JSON') from error
    if not isinstance(document,dict):
        raise ValueError('Component manifest must be an object')
    return document


def public_bytes(private_key):
    der = _command('pkey', '-in', private_key, '-pubout', '-outform', 'DER')
    if len(der) != len(signed.SPKI_PREFIX) + 32 or not der.startswith(signed.SPKI_PREFIX):
        raise ValueError('An Ed25519 signing key is required')
    return der[len(signed.SPKI_PREFIX):]


def generate_key(private_key, public_key, trust_output, not_before, not_after, min_sequence=1):
    private_key, public_key, trust_output = map(pathlib.Path, [private_key, public_key, trust_output])
    if len({str(p.absolute()) for p in [private_key, public_key, trust_output]}) != 3 or any(p.exists() or p.is_symlink() for p in [private_key, public_key, trust_output]):
        raise ValueError('Refusing to replace a signing key or trust policy')
    if not signed._integer(not_before) or not signed._integer(not_after, 1) or not_before >= not_after or not signed._integer(min_sequence, 1):
        raise ValueError('Invalid signing key validity or initial sequence')
    # Generated private material is never printed. Its root-owned independent
    # distribution is an operator responsibility, separate from release upload.
    for path in [private_key, public_key, trust_output]:
        path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    previous = os.umask(0o077)
    try:
        _command('genpkey', '-algorithm', 'ED25519', '-out', private_key)
        private_key.chmod(0o600)
        raw = public_bytes(private_key)
        public_key.write_bytes(signed.SPKI_PREFIX + raw)
        public_key.chmod(0o644)
        key_id = hashlib.sha256(raw).hexdigest()
        trust = {'schema': 1, 'repository': signed.REPOSITORY, 'min_sequence': min_sequence,
                 'keys': {key_id: {'public_key': base64.b64encode(raw).decode('ascii'),
                                   'not_before': not_before, 'not_after': not_after, 'revoked': False}}}
        trust_output.write_bytes(signed.canonical(trust))
        trust_output.chmod(0o644)
    finally:
        os.umask(previous)
    return key_id


def sign_document(document, private_key, manifest_path, signature_path):
    signed.validate_document(document)
    private_key = pathlib.Path(private_key)
    info = private_key.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or info.st_mode & 0o077 or not 0 < info.st_size <= 16384:
        raise ValueError('Private signing key must be owner-only, regular and locally owned')
    descriptor=os.open(private_key,os.O_RDONLY|getattr(os,'O_NOFOLLOW',0)|getattr(os,'O_NONBLOCK',0))
    try:
        opened=os.fstat(descriptor)
        if not stat.S_ISREG(opened.st_mode) or opened.st_uid!=os.geteuid() or opened.st_mode&0o077 or not 0<opened.st_size<=16384 or (opened.st_dev,opened.st_ino)!=(info.st_dev,info.st_ino):
            raise ValueError('Private signing key changed while opening')
        with os.fdopen(descriptor,'rb',closefd=False) as stream:key_bytes=stream.read(16385)
        if len(key_bytes)!=opened.st_size:raise ValueError('Private signing key changed while reading')
    finally:os.close(descriptor)
    # Copy once into an owner-only directory, so public-key derivation and
    # signing cannot observe different operator-key files through a rename.
    with tempfile.TemporaryDirectory(prefix='horus-offline-sign-') as temporary:
        root = pathlib.Path(temporary)
        key, message, signature = root / 'private.pem', root / 'manifest', root / 'signature'
        key.write_bytes(key_bytes)
        key.chmod(0o600)
        raw = public_bytes(key)
        if hashlib.sha256(raw).hexdigest() != document['signing_key']:
            raise ValueError('Signing key does not match release identity')
        message.write_bytes(signed.canonical(document))
        _command('pkeyutl', '-sign', '-rawin', '-inkey', key, '-in', message, '-out', signature)
        signature_bytes = signature.read_bytes()
        if len(signature_bytes) != 64:
            raise ValueError('Unexpected Ed25519 signature length')
        for target, data in [(pathlib.Path(manifest_path), message.read_bytes()), (pathlib.Path(signature_path), signature_bytes)]:
            if target.exists() or target.is_symlink():
                raise ValueError('Refusing to replace an existing signed release envelope')
            target.write_bytes(data)
            target.chmod(0o644)


def bootstrap_archive(source, output):
    source, output = map(pathlib.Path, [source, output])
    with tarfile.open(output, 'w:gz', format=tarfile.USTAR_FORMAT) as archive:
        for name in sorted(signed.BOOTSTRAP_FILES):
            original = source / ('deployment/update_worker.py' if name == 'deployment/worker.py' else name)
            if original.is_symlink() or not original.is_file():
                raise ValueError('Missing reviewed bootstrap helper: ' + name)
            content = original.read_bytes()
            if not 1 <= len(content) <= 2 * 1024 * 1024:
                raise ValueError('Bootstrap helper exceeds bounds')
            compile(content, name, 'exec')
            member = tarfile.TarInfo(name)
            member.size = len(content)
            member.mode = 0o644
            member.uid = member.gid = 0
            archive.addfile(member, io.BytesIO(content))
    output.chmod(0o644)
    signed.validate_bootstrap(output)


def build(suite, source, output, private_key, sequence, issued_at, expires_at, from_versions):
    import build_suite
    suite, source, output, private_key = map(pathlib.Path, [suite, source, output, private_key])
    if private_key.resolve().is_relative_to(source.resolve()) or private_key.resolve().is_relative_to(output.resolve()):
        raise ValueError('Signing keys must stay outside source and release output')
    # Suite identity must come from a committed, clean checkout. Signed root
    # helpers are taken from that same checkout, not arbitrary downloaded hooks.
    build_suite.verify(suite)
    suite_doc = signed.strict_json((suite / build_suite.MANIFEST).read_bytes())
    commit = subprocess.check_output(['git', '-C', str(source), 'rev-parse', 'HEAD'], text=True).strip()
    status = subprocess.check_output(['git', '-C', str(source), 'status', '--porcelain'], text=True)
    if status or commit != suite_doc['source_commit']:
        raise ValueError('Signing requires the suite exact clean committed source')
    raw = public_bytes(private_key)
    document = {'schema': 1, 'kind': 'horus-signed-release', 'repository': signed.REPOSITORY,
                'version': suite_doc['version'], 'source_commit': commit, 'source_sha256': suite_doc['source_sha256'],
                'signing_key': hashlib.sha256(raw).hexdigest(), 'sequence': sequence,
                'issued_at': issued_at, 'expires_at': expires_at, 'from_versions': from_versions,
                'compatibility': {'management_profile': 'hosted-full', 'database_migrations': []}, 'artifacts': {}}
    # Create a new directory only, so interrupted signing never silently mixes
    # one candidate's payloads with another candidate's signature.
    output.mkdir(mode=0o755, parents=False)
    try:
        for role, (name, _) in signed.ARTIFACTS.items():
            target = output / name
            if role == 'bootstrap':
                bootstrap_archive(source, target)
            else:
                candidate = suite / name
                if candidate.is_symlink() or not candidate.is_file():
                    raise ValueError('Required suite artifact unavailable: ' + name)
                shutil.copyfile(candidate, target)
                target.chmod(0o644)
            document['artifacts'][role] = {'file': name, 'sha256': digest(target), 'bytes': target.stat().st_size}
        signed.validate_document(document)
        for role, name in [('main', 'xcvm-independent-update.json'), ('node', 'xcvm-independent-node-update.json')]:
            update = component_json(output / name, role+'_manifest')
            if update.get('version') != document['version'] or update.get('repository') != document['repository'] or set(update.get('from_versions', [])) != set(document['from_versions'][role]):
                raise ValueError('Signed compatibility does not match component update manifest')
        sign_document(document, private_key, output / signed.MANIFEST, output / signed.SIGNATURE)
    except Exception:
        # Keep a failed private build for diagnostics; it has no valid completed
        # envelope and is never activated or automatically deleted here.
        raise
    return document


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    keys = commands.add_parser('keygen', help='Generate an offline key and proposed public trust policy')
    keys.add_argument('--private-key', type=pathlib.Path, required=True)
    keys.add_argument('--public-key', type=pathlib.Path, required=True)
    keys.add_argument('--trust-output', type=pathlib.Path, required=True)
    keys.add_argument('--not-before', type=int, default=int(time.time()) - 300)
    keys.add_argument('--not-after', type=int, required=True)
    keys.add_argument('--min-sequence', type=int, default=1)
    package = commands.add_parser('build', help='Sign an already verified private suite')
    for name in ['suite', 'source', 'output', 'private-key']:
        package.add_argument('--' + name, type=pathlib.Path, required=True)
    package.add_argument('--sequence', type=int, required=True)
    package.add_argument('--issued-at', type=int, default=int(time.time()))
    package.add_argument('--expires-at', type=int, required=True)
    package.add_argument('--from-version', action='append', required=True, metavar='ROLE=VERSION')
    verify = commands.add_parser('verify', help='Verify a release using independently pinned root trust')
    verify.add_argument('--directory', type=pathlib.Path, required=True)
    verify.add_argument('--trust', type=pathlib.Path, required=True)
    args = parser.parse_args()
    if args.command == 'keygen':
        key_id = generate_key(args.private_key, args.public_key, args.trust_output, args.not_before, args.not_after, args.min_sequence)
        print(json.dumps({'signing_key': key_id, 'trust_activated': False, 'private_key_printed': False}))
    elif args.command == 'build':
        supported = {'main': [], 'node': [], 'gui': []}
        for entry in args.from_version:
            role, separator, value = entry.partition('=')
            if not separator or role not in supported:
                parser.error('--from-version must be main=VERSION, node=VERSION or gui=VERSION')
            supported[role].append(value)
        document = build(args.suite, args.source, args.output, args.private_key, args.sequence, args.issued_at, args.expires_at, supported)
        print(json.dumps({'release_id': signed.release_id(document), 'version': document['version'], 'artifacts': len(document['artifacts']), 'published': False}))
    else:
        document = signed.verify_release(args.directory / signed.MANIFEST, args.directory / signed.SIGNATURE, args.trust)
        for role, record in document['artifacts'].items():
            signed.verify_artifact(document, role, args.directory / record['file'])
        signed.validate_bootstrap(args.directory / signed.ARTIFACTS['bootstrap'][0])
        print(json.dumps({'verified': True, 'release_id': signed.release_id(document), 'version': document['version']}))


if __name__ == '__main__':
    main()
