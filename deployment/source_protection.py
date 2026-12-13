"""Offline, opt-in source-key provisioning. Never starts streams or prints keys.

Prepare/install the node key first, check the exact custom FFmpeg+FFprobe pair,
then activate. MAIN target keys live in source-keys/nodes/<id>; transfer key files
only over the existing authenticated administrative channel, never as arguments.
"""
import argparse
import hashlib
import json
import os
import pathlib
import pwd
import re
import secrets
import stat
import subprocess
import sys
import time

DEFAULT_DIRECTORY = '/etc/horus/source-keys'
KEY_ID = re.compile(r'^[0-9a-f]{16}$')
AUDIT_COUNTS = {'assigned', 'direct_redirect', 'direct_proxy', 'local_sources', 'unsupported_schemes',
                'custom_commands', 'created_channels', 'php_loopback', 'resolver_sources'}


class ProvisionError(ValueError):
    pass


def identity(name):
    account = pwd.getpwnam(name)
    if os.geteuid() not in (0, account.pw_uid):
        raise ProvisionError('Run as root or the selected runtime user')
    return account.pw_uid, account.pw_gid


def directory(value, *, create=False, owner=None):
    path = pathlib.Path(value)
    if not path.is_absolute() or '..' in path.parts:
        raise ProvisionError('Key directory must be an absolute normalized path')
    # Reject a symlink at every existing path component, not only the leaf.
    for item in reversed([path, *path.parents]):
        if item.is_symlink():
            raise ProvisionError('Symlink key paths are forbidden')
    if create and not path.exists():
        pending = []
        item = path
        while not item.exists():
            pending.append(item)
            item = item.parent
        for item in reversed(pending):
            item.mkdir(mode=0o700)
            if owner is not None:
                os.chown(item, *owner)
    info = path.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_mode & 0o077:
        raise ProvisionError('Key directory must be a private regular directory')
    allowed = {0, os.geteuid()}
    if owner is not None:
        allowed.add(owner[0])
    if info.st_uid not in allowed:
        raise ProvisionError('Unexpected key directory owner')
    return path


def read_private(path, limit, *, owner=None):
    before = path.lstat()
    allowed = {0, os.geteuid()}
    if owner is not None:
        allowed.add(owner[0])
    if not stat.S_ISREG(before.st_mode) or before.st_mode & 0o077 or before.st_uid not in allowed:
        raise ProvisionError('Expected an owner-only regular key/config file')
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        opened = os.fstat(fd)
        if (opened.st_dev, opened.st_ino) != (before.st_dev, before.st_ino) or opened.st_size > limit:
            raise ProvisionError('Key/config file changed or exceeds its bound')
        with os.fdopen(fd, 'rb', closefd=False) as stream:
            data = stream.read(limit + 1)
        if len(data) != opened.st_size or len(data) > limit:
            raise ProvisionError('Key/config file changed or exceeds its bound')
        return data
    finally:
        os.close(fd)


def key(directory_path, key_id, *, owner=None):
    if not KEY_ID.fullmatch(key_id):
        raise ProvisionError('Invalid key identifier')
    value = read_private(directory_path / (key_id + '.key'), 32, owner=owner)
    if len(value) != 32 or hashlib.sha256(value).hexdigest()[:16] != key_id:
        raise ProvisionError('Invalid source key or identifier')
    return value


def atomic_private(path, value, owner, *, replace=False):
    if path.exists() or path.is_symlink():
        if not replace:
            raise ProvisionError('Refusing to replace an existing key')
        read_private(path, 64, owner=owner)
    temporary = path.parent / ('.prepare-' + secrets.token_hex(12))
    fd = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
    try:
        os.fchown(fd, *owner)
        with os.fdopen(fd, 'wb', closefd=False) as stream:
            stream.write(value)
            stream.flush()
            os.fsync(fd)
        if replace:
            os.replace(temporary, path)
        else:
            # link() publishes without overwriting a racing destination.
            os.link(temporary, path, follow_symlinks=False)
            temporary.unlink()
        parent_fd = os.open(path.parent, os.O_DIRECTORY | os.O_RDONLY | os.O_NOFOLLOW)
        try:
            os.fsync(parent_fd)
        finally:
            os.close(parent_fd)
    finally:
        os.close(fd)
        if temporary.exists():
            temporary.unlink()


def prepare(directory_path, owner, source=None):
    value = secrets.token_bytes(32) if source is None else read_private(pathlib.Path(source), 32, owner=owner)
    if len(value) != 32:
        raise ProvisionError('A source key must contain exactly 32 bytes')
    key_id = hashlib.sha256(value).hexdigest()[:16]
    target = directory_path / (key_id + '.key')
    if target.exists():
        if key(directory_path, key_id, owner=owner) != value:
            raise ProvisionError('Existing key identifier conflict')
    else:
        atomic_private(target, value, owner)
    return {'prepared': True, 'key_id': key_id, 'activated': False}


def runtime_identity(owner):
    if os.geteuid() != 0:
        return None
    def reduce_identity():
        os.setgroups([])
        os.setgid(owner[1])
        os.setuid(owner[0])
    return reduce_identity


def protocol_check(binary, owner, directory_path):
    path = pathlib.Path(binary)
    if not path.is_absolute() or path.is_symlink():
        raise ProvisionError('Use an absolute regular custom runtime binary')
    info = path.stat()
    if not stat.S_ISREG(info.st_mode) or info.st_mode & 0o022 or info.st_uid not in {0, owner[0]}:
        raise ProvisionError('Unsafe custom runtime binary')
    result = subprocess.run(
        [str(path), '-hide_banner', '-protocols'],
        stdin=subprocess.DEVNULL, capture_output=True, timeout=15,
        preexec_fn=runtime_identity(owner),
        env={'PATH': '/usr/bin:/bin', 'LANG': 'C', 'LC_ALL': 'C', 'HORUS_SOURCE_KEY_DIR': str(directory_path)},
    )
    if result.returncode or len(result.stdout) > 1024 * 1024:
        raise ProvisionError('Custom runtime capability check failed')
    inputs = result.stdout.decode('utf-8', errors='replace').split('Input:', 1)
    if len(inputs) != 2 or 'horus' not in inputs[1].split('Output:', 1)[0].split():
        raise ProvisionError('Custom runtime does not support horus input')
    return hashlib.sha256(path.read_bytes()).hexdigest()


def readiness(directory_path, key_id, owner, ffmpeg, ffprobe):
    key(directory_path, key_id, owner=owner)
    # Test key readability as the actual media user, not only as root.
    probe = subprocess.run(
        [sys.executable, '-I', '-c',
         'import os,sys;f=os.open(sys.argv[1],os.O_RDONLY|os.O_NOFOLLOW);d=os.read(f,33);os.close(f);sys.exit(0 if len(d)==32 else 1)',
         str(directory_path / (key_id + '.key'))],
        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        timeout=10, preexec_fn=runtime_identity(owner),
    )
    if probe.returncode:
        raise ProvisionError('Runtime user cannot read the prepared key')
    return {
        'ready': True, 'key_id': key_id, 'protocol_version': 1,
        'ffmpeg_sha256': protocol_check(ffmpeg, owner, directory_path),
        'ffprobe_sha256': protocol_check(ffprobe, owner, directory_path),
    }


def status(directory_path, owner):
    active = directory_path / 'active'
    if not active.exists() and not active.is_symlink():
        return {'enabled': False, 'prepared_keys_retained': True}
    raw = read_private(active, 17, owner=owner)
    try:
        key_id = raw.decode('ascii').removesuffix('\n')
    except UnicodeError as error:
        raise ProvisionError('Invalid active key identifier') from error
    key(directory_path, key_id, owner=owner)
    return {'enabled': True, 'key_id': key_id}


def assignment_audit(path, server_id, owner):
    if not path or not isinstance(server_id, int) or server_id <= 0:
        raise ProvisionError('Activation requires a fresh assignment audit and the target server identifier')
    document = json.loads(read_private(pathlib.Path(path), 65536, owner=owner).decode('utf-8'))
    counts = document.get('counts', {}) if isinstance(document, dict) else {}
    if (not isinstance(document, dict) or document.get('schema') != 'horus-source-audit-v1'
            or type(document.get('server_id')) is not int or document['server_id'] != server_id
            or document.get('source_protection_ready') is not True or set(counts) != AUDIT_COUNTS
            or any(type(value) is not int or value < 0 for value in counts.values())):
        raise ProvisionError('Assignment audit is invalid, mismatched or not ready')
    generated = document.get('generated_at')
    if type(generated) is not int or not -30 <= time.time() - generated <= 600:
        raise ProvisionError('Assignment audit must be regenerated within ten minutes of activation')
    if any(value for name, value in counts.items() if name not in {'assigned', 'local_sources'}):
        raise ProvisionError('Assigned workloads need review before source protection activation')
    return {'server_id': server_id, 'assigned_workloads': counts['assigned'], 'assignment_audit_passed': True}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('operation', choices=['prepare', 'install', 'check', 'activate', 'status', 'deactivate'])
    parser.add_argument('--directory', default=os.environ.get('HORUS_SOURCE_KEY_DIR', DEFAULT_DIRECTORY))
    parser.add_argument('--user', required=True, help='Existing FFmpeg runtime account; keys stay owner-only')
    parser.add_argument('--key-file', help='Owner-only raw key input file; never pass key bytes as an argument')
    parser.add_argument('--key-id')
    parser.add_argument('--ffmpeg')
    parser.add_argument('--ffprobe')
    parser.add_argument('--assignment-audit', help='Owner-only JSON from the read-only MAIN assignment audit')
    parser.add_argument('--server-id', type=int)
    args = parser.parse_args(argv)
    try:
        owner = identity(args.user)
        target = directory(args.directory, create=args.operation in ['prepare', 'install'], owner=owner)
        if args.operation in ['prepare', 'install']:
            if args.operation == 'install' and not args.key_file:
                raise ProvisionError('install requires a protected --key-file')
            result = prepare(target, owner, args.key_file if args.operation == 'install' else None)
        elif args.operation in ['check', 'activate']:
            if not all([args.key_id, args.ffmpeg, args.ffprobe]):
                raise ProvisionError('Both exact runtime binaries and a key identifier are required')
            result = readiness(target, args.key_id, owner, args.ffmpeg, args.ffprobe)
            if args.operation == 'activate':
                result.update(assignment_audit(args.assignment_audit, args.server_id, owner))
                atomic_private(target / 'active', (args.key_id + '\n').encode('ascii'), owner, replace=True)
                result['enabled'] = True
                result['existing_producers_restarted'] = False
        elif args.operation == 'deactivate':
            result = status(target, owner)
            if result['enabled']:
                (target / 'active').unlink()
            result.update(enabled=False, keys_retained=True, existing_producers_restarted=False)
        else:
            result = status(target, owner)
        print(json.dumps(result, sort_keys=True))
        return 0
    except ProvisionError as error:
        print(json.dumps({'accepted': False, 'error': 'SOURCE_PROTECTION_PROVISION_FAILED', 'reason': str(error)}))
        return 1
    except (OSError, ValueError, KeyError, subprocess.SubprocessError):
        # Keep private material and underlying tool stderr out of all CLI logs.
        print(json.dumps({'accepted': False, 'error': 'SOURCE_PROTECTION_PROVISION_FAILED'}))
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
