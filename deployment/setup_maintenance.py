"""Plan or transactionally enroll independently trusted signed maintenance.

Planning does not create directories, locks, files or services. Enrollment never
downloads trust, accepts a signing secret or restarts a service. Root-owned
machine keys are solely for the coordinator's independently pinned SSH transport.
"""
import argparse
import ast
import contextlib
import fcntl
import hashlib
import ipaddress
import json
import os
import pathlib
import re
import stat
import subprocess
import time

import signed_release as signed
import maintenance_runtime as runtime
from maintenance_runtime import configuration

KERNEL = ('update_worker.py', 'node_update.py', 'platforms.py', 'maintenance_runtime.py', 'signed_release.py')
WORKERS = pathlib.Path('/usr/local/lib/xcvm-independent-updates')
DEFAULT_UPDATE_STATE = pathlib.Path('/var/lib/xcvm-independent-updates')
PANEL = re.compile(r'[A-Z][A-Z0-9_]{0,23}\Z')
SHA = re.compile(r'[a-f0-9]{64}\Z')
MAX_CONFIG = 1024 * 1024


def path(value):
    if not isinstance(value, (str, pathlib.Path)) or not str(value) or '\x00' in str(value):
        raise ValueError('Absolute protected enrollment path required')
    result = pathlib.Path(value)
    if not result.is_absolute() or '..' in result.parts or result == pathlib.Path('/'):
        raise ValueError('Absolute protected enrollment path required')
    return result


def validate_path(value, *, directory=False, missing=False, private=False):
    target = path(value)
    if target.exists() or target.is_symlink():
        signed.protected_path(target, directory=directory)
        if private and target.stat().st_mode & 0o077:
            raise ValueError('Owner-only enrollment path required')
    elif missing:
        parent = target.parent
        while not parent.exists() and not parent.is_symlink():
            parent = parent.parent
        signed.protected_path(parent, directory=True)
    else:
        raise ValueError('Required enrollment path is missing')
    return target


def load(value, *, private=False):
    target = validate_path(value, private=private)
    if not 0 < target.stat().st_size <= MAX_CONFIG:
        raise ValueError('Enrollment configuration size invalid')
    document = json.loads(target.read_bytes(), object_pairs_hook=signed._pairs,
                          parse_constant=lambda _: (_ for _ in ()).throw(ValueError('Invalid JSON number')))
    if not isinstance(document, dict):
        raise ValueError('Enrollment configuration must be an object')
    return document


def directories(value, private=False):
    target = validate_path(value, directory=True, missing=True, private=private)
    missing = []
    parent = target
    while not parent.exists():
        missing.append(parent)
        parent = parent.parent
    for item in reversed(missing):
        item.mkdir(mode=0o700 if private and item == target else 0o755)
        descriptor = os.open(item.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(descriptor)
        finally:
            os.close(descriptor)
    validate_path(target, directory=True, private=private)


def _atomic(value, content, mode=0o600, uid=0, gid=0):
    target = path(value)
    signed.protected_path(target.parent, directory=True)
    if target.exists() or target.is_symlink():
        signed.protected_path(target)
    temporary = target.with_name('.' + target.name + '-' + os.urandom(8).hex())
    fd = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | getattr(os, 'O_NOFOLLOW', 0), mode)
    try:
        with os.fdopen(fd, 'wb') as stream:
            os.fchmod(stream.fileno(), mode)
            os.fchown(stream.fileno(), uid, gid)
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
        temporary.replace(target)
        descriptor = os.open(target.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(descriptor)
        finally:
            os.close(descriptor)
    finally:
        temporary.unlink(missing_ok=True)


def atomic(value, content, mode=0o600):
    _atomic(value, content, mode)


def executable(value):
    """Permit distro executable links only along root-controlled ancestry."""
    target = path(value)
    for item in [target, *target.parents]:
        info = item.lstat()
        if info.st_uid != 0 or not stat.S_ISLNK(info.st_mode) and info.st_mode & 0o022:
            raise ValueError('Protected interpreter required')
    resolved = signed.protected_path(target.resolve(strict=True))
    if not resolved.stat().st_mode & 0o111:
        raise ValueError('Executable interpreter required')
    return resolved


def _machine(value, *, node=False):
    required = {'host', 'identity', 'known_hosts'} | ({'id', 'node_instance'} if node else set())
    allowed = required | {'port', 'name'}
    if not isinstance(value, dict) or not required <= set(value) or set(value) - allowed:
        raise ValueError('Invalid pinned machine configuration')
    if not isinstance(value['host'], str) or '%' in value['host']:
        raise ValueError('Invalid machine address')
    ipaddress.ip_address(value['host'])
    port = value.get('port', 22)
    if type(port) is not int or not 1 <= port <= 65535:
        raise ValueError('Invalid machine port')
    if node and (type(value['id']) is not int or not 1 <= value['id'] <= 2147483647 or not isinstance(value['node_instance'], str) or not SHA.fullmatch(value['node_instance'])):
        raise ValueError('Invalid node identity')
    if 'name' in value and (not isinstance(value['name'], str) or not 1 <= len(value['name']) <= 120 or any(ord(c) < 32 for c in value['name'])):
        raise ValueError('Invalid machine label')
    identity = validate_path(value['identity'], private=True)
    hosts = validate_path(value['known_hosts'])
    key = subprocess.run(['/usr/bin/ssh-keygen', '-y', '-P', '', '-f', str(identity)],
                         capture_output=True, timeout=15)
    endpoint = value['host'] if port == 22 else '[' + value['host'] + ']:' + str(port)
    pin = subprocess.run(['/usr/bin/ssh-keygen', '-F', endpoint, '-f', str(hosts)],
                         capture_output=True, timeout=15)
    if key.returncode or pin.returncode or not pin.stdout.strip():
        raise ValueError('A usable machine key and matching SSH host pin are required')


def _coordinator(value, output):
    required = {'schema', 'state', 'catalog', 'trust', 'snapshots', 'app_root', 'registry',
                'lifecycle_config', 'php', 'python', 'panels'}
    allowed = required | {'php_ini', 'php_scan_dir', 'manager_config'}
    if not required <= set(value) or set(value) - allowed:
        raise ValueError('Invalid coordinator configuration fields')
    for name in ['state', 'catalog']:
        validate_path(value[name], directory=True, missing=True, private=name == 'state')
    for name in ['snapshots', 'app_root', 'registry']:
        validate_path(value[name], directory=True, private=name == 'registry')
    for name in ['deployment/maintenance_coordinator.py', 'hosted-ui/maintenance/authorize.php',
                 'hosted-ui/lifecycle/worker.php']:
        validate_path(path(value['app_root']) / name)
    for name in ['php', 'python']:
        executable(value[name])
    if value.get('php_ini'):
        validate_path(value['php_ini'])
    if value.get('php_scan_dir'):
        validate_path(value['php_scan_dir'], directory=True)
    if any(name in value and not isinstance(value[name], str) for name in ['php_ini', 'php_scan_dir']):
        raise ValueError('Invalid PHP interpreter configuration')
    lifecycle = load(value['lifecycle_config'], private=True)
    for name in ['registry', 'snapshots', 'app_root']:
        if lifecycle.get(name) != value[name]:
            raise ValueError('Coordinator and lifecycle tenant stores must match')
    state = validate_path(lifecycle.get('state'), directory=True, private=True)
    if lifecycle.get('maintenance_config') not in (None, str(output)):
        raise ValueError('Preserve existing lifecycle maintenance enrollment')
    ledger = state / 'maintenance-state.json'
    desired_ledger = {'state': value['state'], 'config': str(output)}
    if ledger.exists() or ledger.is_symlink():
        if load(ledger) != desired_ledger:
            raise ValueError('Preserve existing lifecycle maintenance ledger')
    manager = value.get('manager_config')
    inferred = path(value['lifecycle_config']).parent.parent / 'manager/config.json'
    if manager is None and (inferred.exists() or inferred.is_symlink()):
        manager = str(inferred)
    if manager is not None:
        managed = load(manager, private=True)
        for name in ['registry', 'snapshots', 'app_root']:
            if managed.get(name) != value[name]:
                raise ValueError('Manager and coordinator tenant stores must match')
        if managed.get('lifecycle_state') != str(state):
            raise ValueError('Manager and lifecycle task stores must match')
    if not isinstance(value['panels'], dict) or not value['panels'] or len(value['panels']) > 10000:
        raise ValueError('Explicit maintenance tenants required')
    used_hosts, used_guis = set(), set()
    for panel, options in value['panels'].items():
        if not isinstance(panel, str) or not PANEL.fullmatch(panel) or not isinstance(options, dict) or not {'main_instance', 'gui_config', 'main'} <= set(options) or set(options) - {'main_instance', 'gui_config', 'main', 'nodes'}:
            raise ValueError('Invalid maintenance tenant')
        if not isinstance(options['main_instance'], str) or not SHA.fullmatch(options['main_instance']):
            raise ValueError('Explicit MAIN identity required')
        _machine(options['main'])
        machines = [options['main']]
        nodes = options.get('nodes', [])
        if not isinstance(nodes, list) or len(nodes) > 1000:
            raise ValueError('Invalid maintenance node inventory')
        node_ids = set()
        for node in nodes:
            _machine(node, node=True)
            if node['id'] in node_ids:
                raise ValueError('Duplicate maintenance node ID')
            node_ids.add(node['id'])
            machines.append(node)
        for machine in machines:
            address = str(ipaddress.ip_address(machine['host']))
            if address in used_hosts:
                raise ValueError('A maintenance host cannot serve multiple tenant targets')
            used_hosts.add(address)
        gui = load(options['gui_config'], private=True)
        config = configuration(gui, create_state=False, allow_missing=True)
        if gui.get('role') != 'gui' or gui.get('panel_id') != panel or gui.get('main_instance') != options['main_instance']:
            raise ValueError('Maintenance GUI belongs to another tenant')
        if str(config['root']) in used_guis:
            raise ValueError('A tenant GUI root cannot be shared')
        used_guis.add(str(config['root']))
    lifecycle['maintenance_config'] = str(output)
    return [(path(value['lifecycle_config']), json.dumps(lifecycle).encode(), 0o600),
            (ledger, json.dumps(desired_ledger).encode(), 0o644)]


def normalized(value):
    value = dict(value)
    if type(value.get('schema')) is not int or value['schema'] != 1:
        raise ValueError('Unsupported maintenance enrollment')
    if 'panels' not in value and value.get('role') in ['main', 'node']:
        value.setdefault('update_state', str(DEFAULT_UPDATE_STATE))
        if path(value['update_state']) != DEFAULT_UPDATE_STATE:
            raise ValueError('Enrollment must use the installed updater state directory')
    if 'panels' in value:
        for name in ['php', 'python']:
            if name in value:
                value[name] = str(executable(value[name]))
    return value


def preflight(proposed, output):
    proposed, output = path(proposed), path(output)
    value = normalized(load(proposed, private=True))
    validate_path(value.get('trust'))
    signed.load_trust(value['trust'])
    validate_path(output.parent, directory=True, missing=True)
    existing_enrollment = output.exists() or output.is_symlink()
    if existing_enrollment:
        if normalized(load(output, private=True)) != value:
            raise ValueError('Preserve and review existing maintenance configuration before replacement')
    source = pathlib.Path(__file__).resolve().parent
    kernel = {}
    for name in KERNEL:
        original = validate_path(source / name)
        if not 0 < original.stat().st_size <= 2 * 1024 * 1024:
            raise ValueError('Enrollment kernel size invalid')
        kernel[name] = original.read_bytes()
        tree = ast.parse(kernel[name], filename=name)
        if name == 'update_worker.py' and not any(isinstance(n, ast.FunctionDef) and n.name == 'signed_update_gate' for n in tree.body):
            raise ValueError('Permanent signature gate is missing')
        compile(tree, name, 'exec')
    coordinator = 'panels' in value
    writes = []
    if coordinator:
        writes.extend(_coordinator(value, output))
        lock_path = path(value['state']) / 'enrollment.lock'
    else:
        config = configuration(value, create_state=False, allow_missing=True)
        if value['role'] in ['main', 'node']:
            # PHP checks the protected public markers as the application user.
            # A private legacy updater directory hides them and defeats those
            # guards; preserve its permissions and require operator correction.
            if config['update_state'].exists() and not config['update_state'].stat().st_mode & stat.S_IXOTH:
                raise ValueError('Legacy updater state must be traversable by tenant PHP')
            if value['role'] == 'node':
                version_marker = config['update_state'] / 'node-version.json'
                if version_marker.exists() or version_marker.is_symlink():
                    trusted_version = load(version_marker).get('version')
                    signed.version(trusted_version)
                    pin = value.get('baseline_version')
                    if pin is not None and pin != trusted_version:
                        registered = config['update_state'] / 'signed-mode.json'
                        same_enrollment = existing_enrollment and registered.exists() and load(registered) == {'schema': 1, 'config': str(output)}
                        if not same_enrollment or signed.version(trusted_version) < signed.version(pin):
                            raise ValueError('Reviewed node baseline conflicts with the trusted version marker')
                else:
                    trusted_version = runtime.reviewed_node_baseline(config)
                    writes.append((version_marker, json.dumps({'version': trusted_version}).encode(), 0o644))
            for name in KERNEL:
                writes.append((config['root'] / 'deployment' / name, kernel[name], 0o644))
            if value['role'] == 'main':
                for name in ['update_worker.py', 'node_update.py', 'platforms.py', 'signed_release.py']:
                    writes.append((WORKERS / name, kernel[name], 0o644))
                writes.append((WORKERS / 'worker.py', kernel['update_worker.py'], 0o644))
            marker = config['update_state'] / 'signed-mode.json'
            content = {'schema': 1, 'config': str(output)}
            if marker.exists() or marker.is_symlink():
                if load(marker) != content:
                    raise ValueError('Preserve existing signed-mode enrollment')
            writes.append((marker, json.dumps(content).encode(), 0o644))
            lock_path = config['update_state'] / ('worker.lock' if value['role'] == 'main' else 'node-update.lock')
        else:
            lock_path = config['state'] / 'enrollment.lock'
    encoded = json.dumps(value, sort_keys=True, separators=(',', ':')).encode()
    writes.append((output, encoded, 0o600))
    targets = [str(item[0]) for item in writes]
    if len(set(targets)) != len(targets) or str(lock_path) in targets:
        raise ValueError('Enrollment output paths overlap')
    for target, content, mode in writes:
        validate_path(target.parent, directory=True, missing=True)
        if target.exists() or target.is_symlink():
            validate_path(target)
    validate_path(lock_path.parent, directory=True, missing=True)
    if lock_path.exists() or lock_path.is_symlink():
        validate_path(lock_path)
    report = {'kind': 'coordinator' if coordinator else value['role'], 'output': str(output),
              'trust': value['trust'], 'source_sha256': {n: hashlib.sha256(data).hexdigest() for n, data in kernel.items()},
              'SQL_location': 'MAIN', 'services_restarted': False, 'applied': False}
    return value, writes, lock_path, report


@contextlib.contextmanager
def enrollment_lock(value):
    target = path(value)
    directories(target.parent)
    if target.exists() or target.is_symlink():
        validate_path(target)
    fd = os.open(target, os.O_RDWR | os.O_CREAT | getattr(os, 'O_NOFOLLOW', 0), 0o600)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Protected enrollment lock required')
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as error:
            raise ValueError('Maintenance enrollment is busy') from error
        yield
    finally:
        os.close(fd)


def enroll(proposed, output, apply=False):
    value, writes, lock_path, report = preflight(proposed, output)
    if not apply:
        return report
    if os.geteuid() != 0:
        raise ValueError('Root enrollment required')
    directories(value['state'], private=True)
    directories(value['catalog'])
    with enrollment_lock(lock_path):
        second, next_writes, _, next_report = preflight(proposed, output)
        if value != second or writes != next_writes or report != next_report:
            raise ValueError('Enrollment plan changed; review it again')
        backup = path(value['state']) / ('enrollment-' + str(time.time_ns()))
        backup.mkdir(mode=0o700)
        descriptor = os.open(backup.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(descriptor)
        finally:
            os.close(descriptor)
        originals = []
        for index, (target, content, mode) in enumerate(writes):
            record = {'path': str(target), 'existed': target.exists()}
            if record['existed']:
                info = target.stat()
                saved = backup / ('file-' + str(index))
                _atomic(saved, target.read_bytes(), 0o600)
                record.update(saved=saved.name, mode=stat.S_IMODE(info.st_mode), uid=info.st_uid,
                              gid=info.st_gid, sha256=hashlib.sha256(saved.read_bytes()).hexdigest())
            originals.append(record)
        _atomic(backup / 'restore.json', json.dumps(originals).encode())
        attempted = []
        try:
            for record, (target, content, mode) in zip(originals, writes):
                directories(target.parent)
                info = target.stat() if target.exists() else None
                if info and target.read_bytes() == content and stat.S_IMODE(info.st_mode) == mode and info.st_uid == 0 and info.st_gid == 0:
                    continue
                attempted.append(record)
                _atomic(backup / 'attempted.json', json.dumps(attempted).encode())
                atomic(target, content, mode)
            report.update(applied=True, recovery=str(backup))
            atomic(backup / 'receipt.json', json.dumps(report).encode())
            return report
        except BaseException as error:
            recovered = True
            for record in reversed(attempted):
                target = path(record['path'])
                try:
                    if record['existed']:
                        saved = backup / record['saved']
                        content = saved.read_bytes()
                        if hashlib.sha256(content).hexdigest() != record['sha256']:
                            raise ValueError('Enrollment recovery checksum mismatch')
                        _atomic(target, content, record['mode'], record['uid'], record['gid'])
                    elif target.exists() or target.is_symlink():
                        validate_path(target)
                        target.unlink()
                        fd = os.open(target.parent, os.O_RDONLY | os.O_DIRECTORY)
                        try:
                            os.fsync(fd)
                        finally:
                            os.close(fd)
                except Exception:
                    recovered = False
            _atomic(backup / 'failed.json', json.dumps({'error_type': type(error).__name__, 'configuration_restored': recovered}).encode())
            if not recovered:
                raise RuntimeError('Enrollment failed; retained recovery files need operator review') from error
            raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', required=True, type=pathlib.Path)
    parser.add_argument('--out', required=True, type=pathlib.Path)
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    print(json.dumps(enroll(args.config, args.out, args.apply)))


if __name__ == '__main__':
    main()
