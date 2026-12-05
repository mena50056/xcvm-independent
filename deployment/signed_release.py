"""Verify Horus maintenance releases against independently installed Ed25519 trust.

This module never downloads trust, extracts archives, executes package code or
advances the consumer's monotonic sequence. Consumers retain that high-water
mark outside rollback checkpoints and serialize all maintenance jobs.
"""
import base64
import ast
import hashlib
import json
import os
import pathlib
import re
import stat
import subprocess
import tarfile
import tempfile
import time

REPOSITORY = 'mena50056/xcvm-independent'
MANIFEST = 'horus-release.json'
SIGNATURE = 'horus-release.sig'
MAX_MANIFEST = 64 * 1024
MAX_LIFETIME = 90 * 86400
SPKI_PREFIX = bytes.fromhex('302a300506032b6570032100')
ARTIFACTS = {
    'main_manifest': ('xcvm-independent-update.json', 2 * 1024 * 1024),
    'main_payload': ('xcvm-independent-update.tar.gz', 100 * 1024 * 1024),
    'node_manifest': ('xcvm-independent-node-update.json', 64 * 1024),
    'node_payload': ('xcvm-independent-node-update.tar.gz', 64 * 1024 * 1024),
    'node_installer': ('xcvm-independent-node-linux-amd64.tar.gz', 64 * 1024 * 1024),
    'gui': ('horus-full-ui.tar.gz', 128 * 1024 * 1024),
    'bootstrap': ('horus-maintenance-bootstrap.tar.gz', 8 * 1024 * 1024),
}
BOOTSTRAP_FILES = frozenset({
    'deployment/update_worker.py', 'deployment/worker.py', 'deployment/node_update.py',
    'deployment/configure.py', 'deployment/trusted-node.py', 'deployment/fetch_release.py',
    'deployment/install.py', 'deployment/platforms.py', 'deployment/maintenance_runtime.py', 'deployment/signed_release.py',
})
BOOTSTRAP_REQUIRED = BOOTSTRAP_FILES - {'deployment/worker.py', 'deployment/platforms.py'}
_HEX64 = re.compile(r'[a-f0-9]{64}\Z')
_VERSION = re.compile(r'v(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})(?:-lab\.(0|[1-9][0-9]{0,8}))?\Z')


def canonical(document):
    """One exact ASCII JSON representation is signed, without a trailing LF."""
    return json.dumps(document, sort_keys=True, separators=(',', ':'), ensure_ascii=True,
                      allow_nan=False).encode('ascii')


def _pairs(values):
    result = {}
    for key, value in values:
        if key in result:
            raise ValueError('Duplicate release JSON field')
        result[key] = value
    return result


def strict_json(data):
    if not isinstance(data, bytes) or not data or len(data) > MAX_MANIFEST:
        raise ValueError('Release document exceeds limit')
    try:
        value = json.loads(data.decode('utf-8'), object_pairs_hook=_pairs,
                           parse_constant=lambda _: (_ for _ in ()).throw(ValueError('Non-finite JSON number')))
    except (UnicodeError, json.JSONDecodeError, RecursionError) as error:
        raise ValueError('Invalid release JSON') from error
    if not isinstance(value, dict):
        raise ValueError('Release document must be an object')
    return value


def _keys(value, expected, label):
    if not isinstance(value, dict) or set(value) != set(expected):
        raise ValueError('Unexpected ' + label + ' fields')


def _integer(value, minimum=0, maximum=9007199254740991):
    return type(value) is int and minimum <= value <= maximum


def version(value):
    match = _VERSION.fullmatch(value) if isinstance(value, str) else None
    if not match:
        raise ValueError('Invalid release version')
    a, b, c, lab = match.groups()
    return int(a), int(b), int(c), 1 if lab is None else 0, int(lab or 0)


def validate_document(document):
    _keys(document, {'schema', 'kind', 'repository', 'version', 'source_commit', 'source_sha256',
                     'signing_key', 'sequence', 'issued_at', 'expires_at', 'from_versions',
                     'compatibility', 'artifacts'}, 'release')
    if type(document['schema']) is not int or document['schema'] != 1 or document['kind'] != 'horus-signed-release' or document['repository'] != REPOSITORY:
        raise ValueError('Unsupported signed release identity')
    target = version(document['version'])
    if not isinstance(document['source_commit'], str) or not re.fullmatch('[a-f0-9]{40}', document['source_commit']):
        raise ValueError('Committed release source required')
    if any(not isinstance(document[key], str) or not _HEX64.fullmatch(document[key]) for key in ['source_sha256', 'signing_key']):
        raise ValueError('Invalid signed release fingerprint')
    if not _integer(document['sequence'], 1) or not _integer(document['issued_at'], 1) or not _integer(document['expires_at'], 1):
        raise ValueError('Invalid signed release sequence or timestamps')
    lifetime = document['expires_at'] - document['issued_at']
    if not 1 <= lifetime <= MAX_LIFETIME:
        raise ValueError('Invalid signed release lifetime')
    _keys(document['from_versions'], {'main', 'node', 'gui'}, 'compatibility roles')
    for supported in document['from_versions'].values():
        if not isinstance(supported, list) or not 1 <= len(supported) <= 32 or any(not isinstance(current, str) for current in supported) or len(set(supported)) != len(supported):
            raise ValueError('Explicit compatible source versions required')
        if any(version(current) >= target for current in supported):
            raise ValueError('Signed updates must advance each component version')
    _keys(document['compatibility'], {'management_profile', 'database_migrations'}, 'compatibility')
    if document['compatibility'] != {'management_profile': 'hosted-full', 'database_migrations': []}:
        raise ValueError('Only headless code/native updates without database migrations are supported')
    _keys(document['artifacts'], ARTIFACTS, 'artifact roles')
    for role, record in document['artifacts'].items():
        _keys(record, {'file', 'sha256', 'bytes'}, 'artifact')
        expected, maximum = ARTIFACTS[role]
        if record['file'] != expected or not isinstance(record['sha256'], str) or not _HEX64.fullmatch(record['sha256']) or not _integer(record['bytes'], 1, maximum):
            raise ValueError('Invalid signed artifact identity or bounds')
    return document


def release_id(document):
    return hashlib.sha256(canonical(validate_document(document))).hexdigest()


def protected_path(path, directory=False):
    """Root trust/staged artifacts cannot be replaced through writable ancestors."""
    path = pathlib.Path(path)
    if not path.is_absolute() or '..' in path.parts:
        raise ValueError('Absolute protected release path required')
    for index, item in enumerate([path, *path.parents]):
        info = item.lstat()
        if stat.S_ISLNK(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Root-owned protected release path required')
        expected_directory = index > 0 or directory
        if not (stat.S_ISDIR(info.st_mode) if expected_directory else stat.S_ISREG(info.st_mode)):
            raise ValueError('Unexpected protected release path type')
    return path


def _read(path, limit):
    path = pathlib.Path(path)
    # Read one regular inode with O_NOFOLLOW; signature checks use these exact
    # copied bytes, never a second read of an attacker-controlled document.
    flags = os.O_RDONLY | getattr(os, 'O_NOFOLLOW', 0) | getattr(os, 'O_NONBLOCK', 0)
    fd = os.open(path, flags)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= limit:
            raise ValueError('Invalid bounded release file')
        with os.fdopen(fd, 'rb', closefd=False) as stream:
            data = stream.read(limit + 1)
        if len(data) != info.st_size or len(data) > limit:
            raise ValueError('Release file changed while reading')
        return data
    finally:
        os.close(fd)


def load_trust(path):
    trust = strict_json(_read(protected_path(path), MAX_MANIFEST))
    _keys(trust, {'schema', 'repository', 'min_sequence', 'keys'}, 'trust policy')
    if type(trust['schema']) is not int or trust['schema'] != 1 or trust['repository'] != REPOSITORY or not _integer(trust['min_sequence'], 1):
        raise ValueError('Invalid independently installed trust policy')
    if not isinstance(trust['keys'], dict) or not 1 <= len(trust['keys']) <= 16:
        raise ValueError('Invalid trusted signing keys')
    for key_id, key in trust['keys'].items():
        _keys(key, {'public_key', 'not_before', 'not_after', 'revoked'}, 'trusted key')
        if not isinstance(key_id, str) or not _HEX64.fullmatch(key_id) or type(key['revoked']) is not bool or not _integer(key['not_before']) or not _integer(key['not_after'], 1) or key['not_before'] >= key['not_after']:
            raise ValueError('Invalid trusted signing key policy')
        try:
            raw = base64.b64decode(key['public_key'], validate=True)
        except (ValueError, TypeError) as error:
            raise ValueError('Invalid Ed25519 public key') from error
        if len(raw) != 32 or base64.b64encode(raw).decode('ascii') != key['public_key'] or hashlib.sha256(raw).hexdigest() != key_id:
            raise ValueError('Trusted signing key fingerprint mismatch')
    return trust


def verify_release(manifest_path, signature_path, trust_path, now=None):
    raw = _read(manifest_path, MAX_MANIFEST)
    document = validate_document(strict_json(raw))
    if canonical(document) != raw:
        raise ValueError('Signed release JSON must use exact canonical encoding')
    signature = _read(signature_path, 64)
    if len(signature) != 64:
        raise ValueError('An Ed25519 signature must be exactly 64 bytes')
    trust = load_trust(trust_path)
    key = trust['keys'].get(document['signing_key'])
    if key is None or key['revoked']:
        raise ValueError('Release signing key is unknown or revoked')
    current = int(time.time()) if now is None else now
    if not _integer(current, 1) or document['issued_at'] > current + 300 or document['expires_at'] <= current:
        raise ValueError('Signed release has expired or is not yet valid')
    if document['sequence'] < trust['min_sequence'] or not key['not_before'] <= document['issued_at'] < document['expires_at'] <= key['not_after']:
        raise ValueError('Signed release violates pinned sequence or key validity')
    with tempfile.TemporaryDirectory(prefix='horus-signature-') as temporary:
        root = pathlib.Path(temporary)
        message, sig, public = root / 'message', root / 'signature', root / 'public.der'
        for path, data in [(message, raw), (sig, signature), (public, SPKI_PREFIX + base64.b64decode(key['public_key']))]:
            path.write_bytes(data)
            path.chmod(0o600)
        result = subprocess.run(['openssl', 'pkeyutl', '-verify', '-rawin', '-pubin', '-keyform', 'DER',
                                 '-inkey', str(public), '-in', str(message), '-sigfile', str(sig)],
                                capture_output=True, timeout=15)
        if result.returncode != 0:
            raise ValueError('Signed release signature verification failed')
    return document


def verify_artifact(document, role_or_name, path):
    validate_document(document)
    role = role_or_name if role_or_name in ARTIFACTS else next((role for role, spec in ARTIFACTS.items() if spec[0] == role_or_name), None)
    if role is None:
        raise ValueError('Unknown signed artifact role')
    expected = document['artifacts'][role]
    path = protected_path(path)
    if path.name != expected['file']:
        raise ValueError('Signed artifact filename mismatch')
    checksum = hashlib.sha256()
    with path.open('rb') as stream:
        info = os.fstat(stream.fileno())
        if info.st_size != expected['bytes']:
            raise ValueError('Signed artifact size mismatch')
        count = 0
        while chunk := stream.read(1024 * 1024):
            checksum.update(chunk)
            count += len(chunk)
            if count > expected['bytes']:
                raise ValueError('Signed artifact changed while reading')
    if count != expected['bytes'] or checksum.hexdigest() != expected['sha256']:
        raise ValueError('Signed artifact checksum mismatch')
    return path


def assert_compatible(document, role, current_version, previous_sequence=0):
    validate_document(document)
    if role not in document['from_versions'] or not _integer(previous_sequence):
        raise ValueError('Invalid signed update compatibility request')
    if document['sequence'] <= previous_sequence:
        raise ValueError('Signed release replay or sequence downgrade refused')
    if current_version not in document['from_versions'][role] or version(current_version) >= version(document['version']):
        raise ValueError('Current component version is not compatible with this release')


def validate_bootstrap(path):
    """Inspect a verified archive; return hashes, without extracting/executing it."""
    path = pathlib.Path(path)
    if path.stat().st_size > ARTIFACTS['bootstrap'][1]:
        raise ValueError('Bootstrap archive exceeds limit')
    seen = {}
    needs_platforms = False
    total = 0
    with tarfile.open(path, 'r|gz') as archive:
        for member in archive:
            total += member.size
            if member.name not in BOOTSTRAP_FILES or member.name in seen or not member.isfile() or member.size < 1 or member.size > 2 * 1024 * 1024 or total > 8 * 1024 * 1024 or member.mode & 0o022 or member.uid != 0 or member.gid != 0 or member.pax_headers:
                raise ValueError('Unexpected or unsafe bootstrap archive member')
            checksum = hashlib.sha256()
            content = bytearray()
            count = 0
            stream = archive.extractfile(member)
            while chunk := stream.read(1024 * 1024):
                checksum.update(chunk)
                content.extend(chunk)
                count += len(chunk)
            if count != member.size:
                raise ValueError('Incomplete bootstrap archive member')
            seen[member.name] = checksum.hexdigest()
            try:tree=ast.parse(bytes(content),filename=member.name)
            except (SyntaxError,ValueError):raise ValueError('Bootstrap helper is not valid Python') from None
            needs_platforms = needs_platforms or any(
                isinstance(node,ast.ImportFrom) and node.module=='platforms'
                or isinstance(node,ast.Import) and any(alias.name=='platforms' for alias in node.names)
                for node in ast.walk(tree))
    if not BOOTSTRAP_REQUIRED <= set(seen):
        raise ValueError('Required trusted bootstrap helper is missing')
    if needs_platforms and 'deployment/platforms.py' not in seen:
        raise ValueError('Required trusted platform bootstrap helper is missing')
    if 'deployment/worker.py' in seen and seen['deployment/worker.py'] != seen['deployment/update_worker.py']:
        raise ValueError('Bootstrap worker alias does not match the reviewed updater')
    return seen
