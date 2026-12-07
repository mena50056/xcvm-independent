"""Root-only, signed, local maintenance transactions for one Horus component.

The customer web process never loads this module. A trusted root coordinator
supplies the installed configuration and a MAIN checkpoint receipt over pinned
SSH. SQL stays on MAIN. Rollback restores software only, never customer data.
"""
import argparse
import base64
import contextlib
import fcntl
import hashlib
import http.client
import importlib.util
import json
import os
import pathlib
import re
import shutil
import socket
import ssl
import stat
import subprocess
import sys
import tarfile
import time
import urllib.parse

import signed_release as signed

ID = re.compile(r'[a-f0-9]{32}\Z')
SHA = re.compile(r'[a-f0-9]{64}\Z')
PANEL = re.compile(r'[A-Z][A-Z0-9_]{0,23}\Z')
REPOSITORY = signed.REPOSITORY
LIFECYCLE_STATE = pathlib.Path('/root/horus-bootstrap')
WORKERS = pathlib.Path('/usr/local/lib/xcvm-independent-updates')
UNITS = pathlib.Path('/etc/systemd/system')
GUI_TENANTS = pathlib.Path('/opt/horus-ui/tenants')
ROLE_ARTIFACTS = {'main': ('main_manifest', 'main_payload', 'node_installer', 'bootstrap'),
                  'node': ('node_manifest', 'node_payload', 'bootstrap'), 'gui': ('gui',)}
FIXED_DROPS = {
    'xcvm-independent-monitor.service.d/90-horus-maintenance.conf':
        '[Unit]\nAfter=mariadb.service redis-server.service\n[Service]\nRestart=always\n',
    'xcvm-independent-fanout-sync.service.d/90-horus-maintenance.conf':
        '[Unit]\nAfter=mariadb.service redis-server.service xcvm-independent-fanout.service\n[Service]\nRestart=always\n',
}
# The independently bootstrapped signature-enforcement kernel is monotonic.
# Restoring an older application must never reopen its unsigned legacy updater.
PERMANENT_KERNEL = frozenset('root/deployment/' + name for name in [
    'worker.py', 'update_worker.py', 'node_update.py', 'platforms.py', 'maintenance_runtime.py', 'signed_release.py']) | frozenset(
    'workers/' + name for name in ['worker.py', 'update_worker.py', 'node_update.py', 'platforms.py', 'signed_release.py'])


class MaintenanceError(RuntimeError):
    pass


def digest(path):
    checksum = hashlib.sha256()
    with pathlib.Path(path).open('rb') as source:
        while chunk := source.read(1024 * 1024):
            checksum.update(chunk)
    return checksum.hexdigest()


def read_json(path):
    path = signed.protected_path(path)
    if path.stat().st_size > 4 * 1024 * 1024:
        raise MaintenanceError('MAINTENANCE_STATE_INVALID')
    value = json.loads(path.read_text(), object_pairs_hook=signed._pairs)
    if not isinstance(value, dict):
        raise MaintenanceError('MAINTENANCE_STATE_INVALID')
    return value


def installation_metadata(root):
    """Read legacy app-owned metadata as consistency data, never as a trust pin."""
    root = signed.protected_path(root, directory=True)
    descriptor = os.open(root / 'installed.json', os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        info = os.fstat(descriptor)
        if not stat.S_ISREG(info.st_mode) or not 0 < info.st_size <= 65536:
            raise MaintenanceError('NODE_BASELINE_REQUIRED')
        with os.fdopen(descriptor, 'rb', closefd=False) as stream:
            raw = stream.read(65537)
        if len(raw) != info.st_size:
            raise MaintenanceError('NODE_BASELINE_REQUIRED')
        value = json.loads(raw, object_pairs_hook=signed._pairs)
        if not isinstance(value, dict):
            raise MaintenanceError('NODE_BASELINE_REQUIRED')
        return value
    finally:
        os.close(descriptor)


def reviewed_node_baseline(config):
    """Use an operator pin for legacy app-owned metadata, never trust its claim."""
    if config.get('role') != 'node':
        raise MaintenanceError('NODE_BASELINE_REQUIRED')
    pin = config.get('baseline_version')
    if pin is not None:
        signed.version(pin)
        metadata = installation_metadata(config['root'])
    else:
        try:
            metadata = read_json(pathlib.Path(config['root']) / 'installed.json')
        except (OSError, ValueError) as error:
            raise MaintenanceError('NODE_BASELINE_REQUIRED') from error
        pin = metadata.get('version')
        signed.version(pin)
    if metadata.get('role') != 'node' or metadata.get('repository') != REPOSITORY or metadata.get('version') != pin:
        raise MaintenanceError('NODE_BASELINE_REQUIRED')
    return pin


def atomic(path, value, mode=0o600):
    """Persist an entire document and its directory before acknowledging it."""
    path = pathlib.Path(path)
    signed.protected_path(path.parent, directory=True)
    if path.exists() or path.is_symlink():
        signed.protected_path(path)
    temporary = path.with_name('.' + path.name + '-' + os.urandom(8).hex())
    data = value if isinstance(value, bytes) else json.dumps(value, sort_keys=True).encode()
    fd = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL, mode)
    try:
        with os.fdopen(fd, 'wb') as output:
            # Public bootstrap code must remain readable by the panel account
            # even when the root worker inherits umask 077. Private documents
            # keep the explicit/default 0600 mode.
            os.fchmod(output.fileno(), mode)
            output.write(data)
            output.flush()
            os.fsync(output.fileno())
        temporary.replace(path)
        fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)
    finally:
        temporary.unlink(missing_ok=True)


def private_directory(path):
    path = pathlib.Path(path)
    if not path.exists():
        signed.protected_path(path.parent, directory=True)
        path.mkdir(mode=0o700)
    signed.protected_path(path, directory=True)
    if path.stat().st_mode & 0o077:
        raise MaintenanceError('PRIVATE_MAINTENANCE_DIRECTORY_REQUIRED')
    return path


def identifier(value, expression=ID):
    if not isinstance(value, str) or not expression.fullmatch(value):
        raise MaintenanceError('INVALID_MAINTENANCE_ID')
    return value


def compatibility_sequence(document, ledger):
    """Permit an owner's retry of the same still-valid immutable release.

    Signature, trust validity and starting-version checks remain mandatory. An
    equal sequence naming another envelope and every lower sequence are refused.
    """
    sequence = ledger.get('sequence', 0)
    if type(sequence) is not int or sequence < 0:
        raise MaintenanceError('MAINTENANCE_STATE_INVALID')
    pinned = ledger.get('release_id', ledger.get('highwater_release_id'))
    if sequence == document['sequence'] and pinned == signed.release_id(document):
        return sequence - 1
    return sequence


def configuration(value, *, create_state=True, allow_missing=False):
    allowed = {'schema', 'role', 'root', 'state', 'catalog', 'trust', 'update_state',
               'panel_id', 'main_instance', 'scope', 'fpm_service', 'health_url', 'health_ca', 'baseline_version'}
    required = {'schema', 'role', 'root', 'state', 'catalog', 'trust'}
    if not isinstance(value, dict) or set(value) - allowed or not required <= set(value):
        raise MaintenanceError('MAINTENANCE_CONFIGURATION_REQUIRED')
    if type(value['schema']) is not int or value['schema'] != 1 or value['role'] not in ROLE_ARTIFACTS:
        raise MaintenanceError('MAINTENANCE_CONFIGURATION_REQUIRED')
    result = dict(value)
    for name in ['root', 'state', 'catalog', 'trust']:
        path = pathlib.Path(result[name])
        if not path.is_absolute() or '..' in path.parts or path == pathlib.Path('/'):
            raise MaintenanceError('MAINTENANCE_CONFIGURATION_REQUIRED')
        result[name] = path
    if result['root'].exists() or value['role'] != 'gui':
        signed.protected_path(result['root'], directory=True)
    else:
        # Atomic directory activation may have been interrupted between renames.
        # Only the fixed tenant container and its root-owned journal can recover it.
        signed.protected_path(result['root'].parent, directory=True)
    def directory_or_ancestor(path):
        path = pathlib.Path(path)
        if path.exists() or path.is_symlink() or not allow_missing:
            signed.protected_path(path, directory=True)
        else:
            parent = path.parent
            while not parent.exists() and not parent.is_symlink():
                parent = parent.parent
            signed.protected_path(parent, directory=True)
    directory_or_ancestor(result['catalog'])
    signed.protected_path(result['trust'])
    if create_state:
        private_directory(result['state'])
    else:
        directory_or_ancestor(result['state'])
        if result['state'].exists() and result['state'].stat().st_mode & 0o077:
            raise MaintenanceError('PRIVATE_MAINTENANCE_DIRECTORY_REQUIRED')
    role = result['role']
    if 'baseline_version' in result:
        if role != 'node':
            raise MaintenanceError('MAINTENANCE_CONFIGURATION_REQUIRED')
        signed.version(result['baseline_version'])
    if role in ('main', 'node'):
        result['update_state'] = pathlib.Path(result.get('update_state', '/var/lib/xcvm-independent-updates'))
        directory_or_ancestor(result['update_state'])
    if role in ('node', 'gui'):
        identifier(result.get('main_instance'), SHA)
    if role == 'gui':
        panel = identifier(result.get('panel_id'), PANEL)
        expected = GUI_TENANTS / panel / 'app'
        if result.get('scope') != 'tenant' or result['root'] != expected:
            raise MaintenanceError('TENANT_GUI_SCOPE_REQUIRED')
        if result.get('fpm_service') != 'horus-ui-tenant-' + panel.lower():
            raise MaintenanceError('TENANT_GUI_SERVICE_REQUIRED')
        parsed = urllib.parse.urlsplit(result.get('health_url', ''))
        if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment or not parsed.path.startswith('/' + panel + '/'):
            raise MaintenanceError('TENANT_GUI_HEALTH_REQUIRED')
        if 'health_ca' in result:
            result['health_ca'] = signed.protected_path(result['health_ca'])
    return result


def public_job(job):
    fields = ['id', 'operation', 'role', 'release_id', 'checkpoint_id', 'restore_checkpoint_id', 'version', 'previous_version',
              'state', 'phase', 'created', 'updated', 'error', 'rollback', 'needs_attention', 'signed']
    result = {key: job[key] for key in fields if key in job}
    if type(job.get('mutation_started')) is bool:
        result['mutation_started'] = job['mutation_started']
        target = job.get('release_id') if job.get('operation') == 'update' else job.get('restore_checkpoint_id')
        # Only a new, durably tracked transaction can prove that it never
        # entered a software mutation. Legacy journals remain conservative.
        if (job.get('operation') in ['update', 'restore'] and target is not None
                and job.get('request_target') == target and job.get('state') == 'failed'
                and job['mutation_started'] is False and job.get('rollback') is False
                and job.get('needs_attention') is False):
            result['unchanged'] = True
    return result


class Executor:
    def __init__(self, config, backend=None):
        if not hasattr(os, 'geteuid') or os.geteuid() != 0:
            raise MaintenanceError('ROOT_MAINTENANCE_WORKER_REQUIRED')
        self.config = configuration(config)
        self.state = self.config['state']
        self.role = self.config['role']
        self.backend = backend or SystemBackend(self.config)
        for name in ['jobs', 'checkpoints']:
            private_directory(self.state / name)

    @contextlib.contextmanager
    def lock(self):
        with contextlib.ExitStack() as stack:
            paths = [self.state / 'worker.lock']
            if self.role in ('main', 'node'):
                paths.append(self.config['update_state'] / ('worker.lock' if self.role == 'main' else 'node-update.lock'))
            if self.role == 'main' and LIFECYCLE_STATE.exists():
                signed.protected_path(LIFECYCLE_STATE, directory=True)
                paths.append(LIFECYCLE_STATE / 'server.lock')
            for path in paths:
                if path.exists() or path.is_symlink():
                    signed.protected_path(path)
                descriptor = stack.enter_context(path.open('a'))
                os.chmod(path, 0o600)
                try:
                    fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
                except BlockingIOError as error:
                    raise MaintenanceError('MAINTENANCE_BUSY') from error
            pause = getattr(getattr(self, 'backend', None), 'pause_catalog', None)
            if self.role == 'main' and callable(pause):
                stack.enter_context(pause())
            yield

    def _journal(self, job):
        job['updated'] = int(time.time())
        atomic(self.state / 'jobs' / (job['id'] + '.json'), job)

    def _previous_job(self, job_id, operation, target):
        path = self.state / 'jobs' / (job_id + '.json')
        if not path.exists():
            return None
        old = read_json(path)
        if old.get('operation') != operation or old.get('request_target') != target:
            raise MaintenanceError('MAINTENANCE_REQUEST_REUSED')
        return old

    def _phase(self, job, phase):
        job['phase'] = phase
        self._journal(job)

    def _mutating(self, job, phase):
        # Persist before calling any backend that can replace source, install
        # bootstrap files, stop services or restore an earlier application.
        job['mutation_started'] = True
        self._phase(job, phase)

    def _receipt(self, value, job_id=None):
        if not isinstance(value, dict) or not {'main_instance', 'checkpoint_id', 'sql_sha256', 'verified'} <= set(value):
            raise MaintenanceError('MAIN_BACKUP_REQUIRED')
        identifier(value['main_instance'], SHA)
        identifier(value['checkpoint_id'])
        identifier(value['sql_sha256'], SHA)
        if value['verified'] is not True or (self.role != 'main' and value['main_instance'] != self.config['main_instance']):
            raise MaintenanceError('MAIN_BACKUP_REQUIRED')
        if job_id is not None and value.get('job_id') != job_id:
            raise MaintenanceError('MAIN_BACKUP_JOB_MISMATCH')
        return value

    def _checkpoint(self, job, plan, main_checkpoint=None):
        directory = private_directory(self.state / 'checkpoints' / job['id'])
        path = directory / 'checkpoint.json'
        if path.exists():
            saved = read_json(path)
            self._identity(saved)
            if plan and not saved['snapshot'].get('files') and not saved['snapshot'].get('gui'):
                saved['snapshot'] = self.backend.snapshot(directory, plan)
                atomic(path, saved)
            job['checkpoint_id'] = saved['id']
            self._journal(job)
            return saved
        self._phase(job, 'backing_up')
        if self.role == 'main':
            receipt = self._receipt(self.backend.backup_main(job['id']), job['id'])
        else:
            receipt = self._receipt(main_checkpoint)
        checkpoint = {'schema': 1, 'id': job['id'], 'role': self.role, 'identity': self.backend.identity(),
                      'version': self.backend.current_version(), 'created': int(time.time()),
                      'main_checkpoint': receipt, 'snapshot': self.backend.snapshot(directory, plan)}
        atomic(path, checkpoint)
        job['checkpoint_id'] = checkpoint['id']
        self._journal(job)
        return checkpoint

    def _identity(self, checkpoint):
        if checkpoint.get('role') != self.role or checkpoint.get('identity') != self.backend.identity():
            raise MaintenanceError('CHECKPOINT_INSTANCE_MISMATCH')

    def _result(self, job):
        result = public_job(job)
        if job.get('checkpoint_id'):
            saved = read_json(self.state / 'checkpoints' / job['checkpoint_id'] / 'checkpoint.json')
            # Root coordinator strips this private receipt before publishing status.
            result['main_checkpoint'] = saved['main_checkpoint']
        return result

    def checkpoint(self, job_id):
        identifier(job_id)
        if self.role != 'main':
            raise MaintenanceError('MAIN_BACKUP_REQUIRED')
        with self.lock():
            old = self._previous_job(job_id, 'checkpoint', job_id)
            if old and old.get('state') == 'succeeded':
                return self._result(old)
            job = old or self._new_job(job_id, 'checkpoint', job_id)
            self._journal(job)
            try:
                self._checkpoint(job, {}, None)
                job.update(state='succeeded', phase='succeeded')
            except Exception as error:
                self._failed(job, error)
            self._journal(job)
            return self._result(job)

    def _new_job(self, job_id, operation, target):
        return {'id': job_id, 'role': self.role, 'operation': operation, 'request_target': target,
                'state': 'running', 'phase': 'verifying', 'created': int(time.time()),
                'previous_version': self.backend.current_version(), 'rollback': False, 'needs_attention': False,
                'mutation_started': False}

    def _failed(self, job, error):
        # Driver/SQL/path messages are private and never become a customer API error.
        atomic(self.state / 'jobs' / (job['id'] + '.error.json'), {'type': type(error).__name__, 'detail': str(error)[:3000]})
        allowed = {'MAIN_BACKUP_REQUIRED', 'MAIN_BACKUP_JOB_MISMATCH', 'CHECKPOINT_INSTANCE_MISMATCH',
                   'MAINTENANCE_BUSY', 'MAINTENANCE_REQUEST_REUSED', 'CHECKPOINT_NOT_FOUND',
                   'MAINTENANCE_REPLAY', 'MAINTENANCE_INCOMPATIBLE', 'MAINTENANCE_HEALTH_FAILED'}
        job.update(state='needs_attention' if job.get('needs_attention') else 'failed', phase='failed',
                   error=str(error) if str(error) in allowed else 'MAINTENANCE_FAILED')

    def _recover(self, job):
        if job.get('state') != 'running':
            return self._result(job)
        if job.get('mutation_started') is False:
            # A checkpoint/SQL backup may exist, but no software write started.
            self._failed(job, MaintenanceError('MAINTENANCE_FAILED'))
            self._journal(job)
            return self._result(job)
        path = self.state / 'checkpoints' / job['id'] / 'checkpoint.json'
        if not path.exists():
            if job.get('mutation_started') is True:
                job['needs_attention'] = True
            self._failed(job, MaintenanceError('MAINTENANCE_FAILED'))
            self._journal(job)
            return self._result(job)
        checkpoint = read_json(path)
        try:
            self._identity(checkpoint)
        except MaintenanceError as error:
            job['needs_attention'] = True
            self._failed(job, error)
            self._journal(job)
            return self._result(job)
        saved = self.state / 'jobs' / (job['id'] + '.release.json')
        try:
            try:
                already_applied = saved.exists() and self.backend.applied(read_json(saved))
            except (OSError, ValueError, KeyError):
                already_applied = False
            if already_applied:
                self.backend.health()
                job.update(state='succeeded', phase='succeeded')
            else:
                self._mutating(job, 'rolling_back')
                self.backend.restore(self.state / 'checkpoints' / job['id'], checkpoint)
                self.backend.health()
                job['rollback'] = True
                self._failed(job, MaintenanceError('MAINTENANCE_FAILED'))
        except Exception as error:
            job['needs_attention'] = True
            self._failed(job, error)
        self._journal(job)
        return self._result(job)

    def apply(self, job_id, release_id, main_checkpoint=None):
        identifier(job_id)
        identifier(release_id, SHA)
        with self.lock():
            journal = self.state / 'jobs' / (job_id + '.json')
            initial = read_json(journal) if journal.exists() else None
            promoted = initial and initial.get('operation') == 'checkpoint' and initial.get('request_target') == job_id and initial.get('state') == 'succeeded'
            previous = None if promoted else self._previous_job(job_id, 'update', release_id)
            if previous:
                return self._recover(previous)
            job = self._new_job(job_id, 'update', release_id)
            job.update(release_id=release_id, signed=True)
            self._journal(job)
            checkpoint = None
            try:
                directory = signed.protected_path(self.config['catalog'] / release_id, directory=True)
                document = signed.verify_release(directory / signed.MANIFEST, directory / signed.SIGNATURE, self.config['trust'])
                if signed.release_id(document) != release_id:
                    raise MaintenanceError('MAINTENANCE_RELEASE_CHANGED')
                ledger = read_json(self.state / 'highwater.json') if (self.state / 'highwater.json').exists() else {'sequence': 0}
                signed.assert_compatible(document, self.role, self.backend.current_version(), compatibility_sequence(document, ledger))
                assets = {role: signed.verify_artifact(document, role, directory / document['artifacts'][role]['file']) for role in ROLE_ARTIFACTS[self.role]}
                plan = self.backend.prepare(document, assets)
                atomic(self.state / 'jobs' / (job_id + '.release.json'), document)
                # Never rolled back. Only this exact still-valid envelope may be
                # retried from a supported starting version after a safe failure/restore.
                atomic(self.state / 'highwater.json', {'sequence': document['sequence'], 'release_id': release_id})
                checkpoint = self._checkpoint(job, plan, main_checkpoint)
                job['version'] = document['version']
                self._mutating(job, 'updating')
                self.backend.apply(document, assets, plan)
                self._phase(job, 'health')
                self._identity(checkpoint)
                if not self.backend.applied(document):
                    raise MaintenanceError('MAINTENANCE_HEALTH_FAILED')
                self.backend.health()
                job.update(state='succeeded', phase='succeeded')
            except Exception as error:
                if str(error) == 'CHECKPOINT_INSTANCE_MISMATCH':
                    job['needs_attention'] = True
                elif checkpoint is not None and job.get('mutation_started') is True:
                    try:
                        self._mutating(job, 'rolling_back')
                        self.backend.restore(self.state / 'checkpoints' / job_id, checkpoint)
                        self.backend.health()
                        job['rollback'] = True
                    except Exception:
                        job['needs_attention'] = True
                self._failed(job, error)
            self._journal(job)
            return self._result(job)

    def restore(self, job_id, checkpoint_id, main_checkpoint=None):
        identifier(job_id)
        identifier(checkpoint_id)
        with self.lock():
            journal = self.state / 'jobs' / (job_id + '.json')
            initial = read_json(journal) if journal.exists() else None
            promoted = initial and initial.get('operation') == 'checkpoint' and initial.get('request_target') == job_id and initial.get('state') == 'succeeded'
            previous = None if promoted else self._previous_job(job_id, 'restore', checkpoint_id)
            if previous:
                if previous.get('state') == 'running':
                    # Restore is idempotent; the verified checkpoint is retained.
                    job = previous
                else:
                    return self._result(previous)
            else:
                job = self._new_job(job_id, 'restore', checkpoint_id)
                job['restore_checkpoint_id'] = checkpoint_id
                self._journal(job)
            safety = None
            try:
                if job.get('phase') == 'rolling_back':
                    own = self.state / 'checkpoints' / job_id
                    safety = read_json(own / 'checkpoint.json')
                    self._identity(safety)
                    self._mutating(job, 'rolling_back')
                    self.backend.restore(own, safety)
                    self.backend.health()
                    job['rollback'] = True
                    self._failed(job, MaintenanceError('MAINTENANCE_FAILED'))
                    self._journal(job)
                    return self._result(job)
                directory = self.state / 'checkpoints' / checkpoint_id
                if not (directory / 'checkpoint.json').exists():
                    raise MaintenanceError('CHECKPOINT_NOT_FOUND')
                checkpoint = read_json(directory / 'checkpoint.json')
                self._identity(checkpoint)
                targets = list(checkpoint['snapshot'].get('files', {}))
                # Both real and filesystem-only test backends snapshot exactly
                # the target checkpoint's code paths, not customer database data.
                plan = {'targets': targets, 'files': targets, 'gui': self.role == 'gui'}
                safety = self._checkpoint(job, plan, main_checkpoint)
                self._mutating(job, 'restoring')
                self.backend.restore(directory, checkpoint, preserve=job_id)
                self._identity(checkpoint)
                self.backend.health()
                job.update(state='succeeded', phase='succeeded', version=checkpoint['version'])
            except Exception as error:
                if safety is not None and str(error) == 'CHECKPOINT_INSTANCE_MISMATCH':
                    job['needs_attention'] = True
                elif safety is not None and job.get('mutation_started') is True:
                    try:
                        self._mutating(job, 'rolling_back')
                        self.backend.restore(self.state / 'checkpoints' / job_id, safety)
                        self.backend.health()
                        job['rollback'] = True
                    except Exception:
                        job['needs_attention'] = True
                self._failed(job, error)
            self._journal(job)
            return self._result(job)

    def inspect(self):
        with self.lock():
            info = self.backend.inspect()
            checkpoints = []
            for path in sorted((self.state / 'checkpoints').glob('*/checkpoint.json')):
                saved = read_json(path)
                if saved.get('identity') == self.backend.identity() and saved.get('role') == self.role:
                    checkpoints.append({key: saved[key] for key in ['id', 'version', 'created', 'role']})
            jobs = [public_job(read_json(p)) for p in (self.state / 'jobs').glob('*.json') if ID.fullmatch(p.stem)]
            info.update(role=self.role, identity=self.backend.identity(), version=self.backend.current_version(),
                        checkpoints=sorted(checkpoints, key=lambda p: p['created'], reverse=True)[:20],
                        jobs=sorted(jobs, key=lambda p: p.get('updated', 0), reverse=True)[:20],
                        sequence=read_json(self.state / 'highwater.json')['sequence'] if (self.state / 'highwater.json').exists() else 0)
            info['highwater_release_id'] = read_json(self.state / 'highwater.json').get('release_id') if (self.state / 'highwater.json').exists() else None
            return info

    def status(self, job_id):
        identifier(job_id)
        with self.lock():
            path = self.state / 'jobs' / (job_id + '.json')
            if not path.exists():
                raise MaintenanceError('MAINTENANCE_JOB_NOT_FOUND')
            return self._result(read_json(path))


class SystemBackend:
    """Fixed host operations; all downloaded bytes were checked before this class."""
    def __init__(self, config):
        self.config = config
        self.root, self.state, self.role = pathlib.Path(config['root']), pathlib.Path(config['state']), config['role']
        self.updates = pathlib.Path(config['update_state']) if config.get('update_state') else None
        self._common = None

    def _load(self, name, path):
        path = signed.protected_path(path)
        spec = importlib.util.spec_from_file_location(name, path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def common(self):
        if self._common is None:
            self._common = self._load('_horus_maintenance_common', self.root / 'deployment/update_worker.py')
            self._common.ROOT, self._common.STATE = self.root, self.updates
        return self._common

    def pause_catalog(self):
        pause = getattr(self.common(), 'pause_catalog', None)
        return pause() if callable(pause) else contextlib.nullcontext()

    def current_version(self):
        if self.role == 'gui':
            value = read_json(self.root / 'full-ui-source.json').get('release', {}).get('version')
        else:
            marker = self.updates / ('version.json' if self.role == 'main' else 'node-version.json')
            if marker.exists():
                value = read_json(marker)['version']
            elif self.role == 'node':
                value = reviewed_node_baseline(self.config)
            else:
                value = read_json(self.root / 'installed.json')['version']
        signed.version(value)
        return value

    def identity(self):
        if self.role == 'main':
            path = self.root / '.runtime-state/main/master.key'
            if path.is_symlink() or not path.is_file():
                raise MaintenanceError('MAIN_IDENTITY_REQUIRED')
            return digest(path)
        if self.role == 'node':
            value = self._node_identity()
            # Epochs, command counters, leases and transient URLs change during
            # normal streaming. They are not part of the installed node identity.
            stable = {key: value[key] for key in ['node_uuid', 'server_id', 'node_sign_seed', 'node_box_sk', 'panel_sign_pub']}
            return hashlib.sha256(signed.canonical(stable)).hexdigest()
        return hashlib.sha256((self.config['panel_id'] + ':' + str(self.root) + ':' + self.config['main_instance']).encode()).hexdigest()

    def _node_identity(self):
        path = self.root / 'panel/src/config/cluster/agent.json'
        if path.is_symlink() or not path.is_file() or path.stat().st_size > 2 * 1024 * 1024:
            raise MaintenanceError('NODE_IDENTITY_REQUIRED')
        value = json.loads(path.read_text(), object_pairs_hook=signed._pairs)
        keys = ['node_uuid', 'server_id', 'node_sign_seed', 'node_box_sk', 'panel_sign_pub']
        if not isinstance(value, dict) or not all(key in value for key in keys) or type(value['server_id']) is not int or value['server_id'] < 1 or not value.get('enrolled'):
            raise MaintenanceError('NODE_IDENTITY_REQUIRED')
        return value

    def _php(self, code, timeout=120):
        boot = "putenv('XCVM_LAB_STATE=" + str(self.root) + "/.runtime-state/main');require " + json.dumps(str(self.root / 'runtime/bootstrap.php')) + ';require ' + json.dumps(str(self.root / 'panel/src/bootstrap.php')) + ';XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);'
        result = subprocess.run(['runuser', '-u', 'xcvm_lab', '--', str(self.root / 'panel/src/bin/php/bin/php'), '-c', str(self.root / 'php.ini'), '-r', boot + 'try{' + code + '}catch(Throwable $e){fwrite(STDERR,"MAINTENANCE_PHP_FAILED");exit(1);}'], capture_output=True, env=dict(os.environ, PHP_INI_SCAN_DIR=''), timeout=timeout)
        if result.returncode != 0:
            raise MaintenanceError('MAIN_BACKUP_REQUIRED')
        return json.loads(result.stdout)

    def inspect(self):
        if self.role == 'node':
            identity = self._node_identity()
            try:
                public = base64.b64decode(identity['panel_sign_pub'], validate=True)
            except (ValueError, TypeError) as error:
                raise MaintenanceError('NODE_IDENTITY_REQUIRED') from error
            if len(public) != 32:
                raise MaintenanceError('NODE_IDENTITY_REQUIRED')
            return {'main_instance': self.config['main_instance'], 'server_id': identity['server_id'],
                    'node_uuid': identity['node_uuid'], 'node_instance': self.identity(), 'enrolled': True,
                    'panel_sign_fingerprint': hashlib.sha256(public).hexdigest()}
        if self.role == 'gui':
            return {'main_instance': self.config['main_instance'], 'panel_id': self.config['panel_id'],
                    'scope': 'tenant', 'root': str(self.root)}
        result = self._php("$p=XC_VM::db_connect();$info=XcVm\\Core\\Cluster\\Crypto\\ClusterCryptoFactory::create()->info();$pub=$info['panel_sign_pub']??'';if(strlen($pub)!==32)throw new RuntimeException('MAIN_IDENTITY_REQUIRED');echo json_encode(['nodes'=>$p->query('SELECT s.id AS server_id,s.server_ip,s.server_name,s.enabled,n.node_uuid,n.state AS cluster_state,n.agent_version FROM servers s JOIN cluster_nodes n ON n.server_id=s.id WHERE s.is_main=0 AND s.serve_only=1 ORDER BY s.id')->fetchAll(PDO::FETCH_ASSOC),'panel_sign_fingerprint'=>hash('sha256',$pub)]);")
        result['main_instance'] = self.identity()
        return result

    def backup_main(self, job_id):
        if self.role != 'main':
            raise MaintenanceError('MAIN_BACKUP_REQUIRED')
        filename = 'pre_maintenance_' + identifier(job_id) + '.sql'
        code = '$file=MAIN_HOME.' + json.dumps('backups/' + filename) + ';$lock=XcVm\\Core\\Backup\\BackupIntegrity::lock();if(!$lock)throw new RuntimeException("BACKUP_BUSY");try{if(is_file($file)){if(XcVm\\Core\\Backup\\BackupIntegrity::inspect($file)!=="verified")throw new RuntimeException("BACKUP_FAILED");}else{if(!XcVm\\Core\\Backup\\BackupService::create($file))throw new RuntimeException("BACKUP_FAILED");chmod($file,0600);XcVm\\Core\\Backup\\BackupIntegrity::seal($file);}if(XcVm\\Core\\Backup\\BackupIntegrity::inspect($file)!=="verified")throw new RuntimeException("BACKUP_FAILED");echo json_encode(["sql_file"=>$file,"sql_sha256"=>hash_file("sha256",$file)]);}finally{flock($lock,LOCK_UN);fclose($lock);}'
        receipt = self._php(code, timeout=600)
        path = pathlib.Path(receipt['sql_file'])
        if path != self.root / 'panel/src/backups' / filename or path.is_symlink() or not path.is_file() or path.stat().st_mode & 0o077 or digest(path) != receipt['sql_sha256']:
            raise MaintenanceError('MAIN_BACKUP_REQUIRED')
        return dict(receipt, main_instance=self.identity(), checkpoint_id=job_id, job_id=job_id, verified=True)

    def _bootstrap(self, path):
        expected = signed.validate_bootstrap(path)
        result = {}
        with tarfile.open(path, 'r|gz') as archive:
            for member in archive:
                data = archive.extractfile(member).read()
                if hashlib.sha256(data).hexdigest() != expected[member.name]:
                    raise MaintenanceError('MAINTENANCE_RELEASE_CHANGED')
                if member.name.endswith('.py'):
                    compile(data, member.name, 'exec')
                result[member.name] = data
        return result

    def _target(self, name):
        prefix, relative = name.split('/', 1)
        roots = {'root': self.root, 'updates': self.updates, 'workers': WORKERS, 'units': UNITS}
        if prefix not in roots or roots[prefix] is None or '..' in pathlib.PurePosixPath(relative).parts or relative.startswith('/'):
            raise MaintenanceError('CHECKPOINT_INVALID')
        if prefix == 'root':
            permitted = self.common().allowed(relative) or relative in signed.BOOTSTRAP_FILES or relative in {'panel/src/bin/xc_agent/xc_agent', 'panel/src/bin/xc_fanout/xc_fanout'}
        elif prefix == 'updates':
            permitted = relative in {'version.json', 'status.json', 'node-version.json', 'installer.json'}
        elif prefix == 'workers':
            permitted = relative in {'worker.py', 'update_worker.py', 'node_update.py', 'platforms.py', 'signed_release.py'}
        else:
            permitted = relative in FIXED_DROPS
        if not permitted:
            raise MaintenanceError('CHECKPOINT_INVALID')
        target = roots[prefix] / relative
        if target.is_symlink() or any(p.is_symlink() for p in target.parents):
            raise MaintenanceError('CHECKPOINT_LINK_REFUSED')
        return target

    def prepare(self, document, assets):
        if self.role == 'gui':
            return self._prepare_gui(document, assets['gui'])
        common = self.common()
        key = 'main_manifest' if self.role == 'main' else 'node_manifest'
        manifest = json.loads(assets[key].read_text(), object_pairs_hook=signed._pairs)
        for field in ['repository', 'version', 'source_commit', 'source_sha256']:
            if manifest.get(field) != document[field]:
                raise MaintenanceError('MAINTENANCE_RELEASE_CHANGED')
        if self.role == 'main':
            common.validate_manifest(manifest, document['version'], self.current_version())
            if not common.headless(self.root):
                raise MaintenanceError('HOSTED_MAIN_REQUIRED')
            files = [name for name in manifest['files'] if common.main_file(name)]
            if manifest.get('node_installer', {}).get('sha256') != document['artifacts']['node_installer']['sha256']:
                raise MaintenanceError('MAINTENANCE_RELEASE_CHANGED')
        else:
            node = self._node()
            node.validate(manifest)
            files = list(node.FILES)
        bootstrap = self._bootstrap(assets['bootstrap'])
        targets = ['root/' + name for name in files] + ['root/' + name for name in bootstrap]
        targets += ['updates/' + name for name in ['version.json', 'status.json', 'node-version.json', 'installer.json']]
        if self.role == 'main':
            targets += ['workers/' + name for name in ['worker.py', 'update_worker.py', 'node_update.py', 'platforms.py', 'signed_release.py']]
            targets += ['units/' + name for name in FIXED_DROPS]
        for name in targets:
            self._target(name)
        return {'targets': sorted(set(targets)), 'manifest': manifest, 'bootstrap': bootstrap}

    def snapshot(self, directory, plan):
        if self.role == 'gui':
            metadata = read_json(self.root / 'full-ui-source.json')
            if not self._verify_gui_tree(self.root, metadata):
                raise MaintenanceError('GUI_CHECKPOINT_INVALID')
            return {'gui': True, 'directory': str(self.root.parent / ('.horus-before-' + directory.name)),
                    'metadata_sha256': digest(self.root / 'full-ui-source.json')}
        entries = {}
        for name in plan.get('targets', []):
            target = self._target(name)
            if target.exists():
                account = self.common().panel_user() if name.startswith('root/panel/') else contextlib.nullcontext()
                with account:
                    descriptor = os.open(target, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
                    try:
                        info = os.fstat(descriptor)
                        if not stat.S_ISREG(info.st_mode) or info.st_size > 64 * 1024 * 1024:
                            raise MaintenanceError('CHECKPOINT_INVALID')
                        with os.fdopen(descriptor, 'rb', closefd=False) as stream:
                            content = stream.read(64 * 1024 * 1024 + 1)
                        if len(content) != info.st_size:
                            raise MaintenanceError('CHECKPOINT_INVALID')
                    finally:
                        os.close(descriptor)
                saved = directory / 'files' / name
                saved.parent.mkdir(parents=True, mode=0o700, exist_ok=True)
                saved.write_bytes(content)
                saved.chmod(0o600)
                with saved.open('rb') as stream:
                    os.fsync(stream.fileno())
                entries[name] = {'exists': True, 'sha256': digest(saved), 'mode': info.st_mode & 0o777}
            else:
                entries[name] = {'exists': False}
        return {'files': entries}

    def _write(self, name, content, mode=0o644):
        target = self._target(name)
        if name.startswith('root/panel/'):
            with self.common().panel_user():
                target.parent.mkdir(parents=True, exist_ok=True)
                if content is None:
                    target.unlink(missing_ok=True)
                else:
                    self.common().atomic(target, content, mode)
        else:
            signed.protected_path(target.parent, directory=True) if target.parent.exists() else signed.protected_path(target.parent.parent, directory=True)
            target.parent.mkdir(parents=True, exist_ok=True, mode=0o755)
            if content is None:
                target.unlink(missing_ok=True)
            else:
                atomic(target, content, mode)

    def _install_bootstrap(self, plan):
        for name, content in plan['bootstrap'].items():
            self._write('root/' + name, content)
        if self.role == 'main':
            data = plan['bootstrap']['deployment/update_worker.py']
            for name in ['worker.py', 'update_worker.py']:
                self._write('workers/' + name, data)
            self._write('workers/node_update.py', plan['bootstrap']['deployment/node_update.py'])
            self._write('workers/signed_release.py', plan['bootstrap']['deployment/signed_release.py'])
            if 'deployment/platforms.py' in plan['bootstrap']:
                self._write('workers/platforms.py', plan['bootstrap']['deployment/platforms.py'])
            for name, content in FIXED_DROPS.items():
                self._write('units/' + name, content.encode())
            subprocess.run(['systemctl', 'daemon-reload'], check=True, timeout=30)
        self._common = None

    def _node(self):
        common = self.common()
        previous = sys.modules.get('update_worker')
        sys.modules['update_worker'] = common
        try:
            return self._load('_horus_maintenance_node', self.root / 'deployment/node_update.py')
        finally:
            if previous is None:
                sys.modules.pop('update_worker', None)
            else:
                sys.modules['update_worker'] = previous

    def apply(self, document, assets, plan):
        if self.role == 'gui':
            return self._apply_gui(document, plan)
        self._install_bootstrap(plan)
        common = self.common()
        local = {str(path): path for path in assets.values()}
        def get(url, limit=8 * 1024 * 1024, binary=False):
            if url not in local or local[url].stat().st_size > limit:
                raise MaintenanceError('MAINTENANCE_LOCAL_ARTIFACT_REQUIRED')
            content = local[url].read_bytes()
            return content if binary else content.decode()
        common.get = get
        names = ['main_manifest', 'main_payload', 'node_installer'] if self.role == 'main' else ['node_manifest', 'node_payload']
        candidate = {'version': document['version'], 'assets': {assets[name].name: str(assets[name]) for name in names}}
        directory = self.config['catalog'] / signed.release_id(document)
        candidate['signed_release'] = {'manifest': str(directory / signed.MANIFEST),
                                       'signature': str(directory / signed.SIGNATURE),
                                       'trust': str(self.config['trust']), 'release_id': signed.release_id(document)}
        if self.role == 'main':
            common.apply_update(candidate, self.current_version())
        else:
            self._node().apply(candidate, self.current_version())

    def applied(self, document):
        if self.current_version() != document['version']:
            return False
        if self.role == 'gui':
            metadata = read_json(self.root / 'full-ui-source.json')
            release = metadata.get('release', {})
            return all(release.get(k) == document[k] for k in ['version', 'source_commit', 'source_sha256']) and self._verify_gui_tree(self.root, metadata)
        directory = self.config['catalog'] / signed.release_id(document)
        key = 'main_manifest' if self.role == 'main' else 'node_manifest'
        manifest = json.loads((directory / document['artifacts'][key]['file']).read_text())
        for name, checksum in manifest['files'].items():
            if self.role == 'main' and not self.common().main_file(name):
                continue
            target = self._target('root/' + name)
            if not target.is_file() or digest(target) != checksum:
                return False
        return True

    def health(self):
        if self.role == 'main':
            self.common().health()
        elif self.role == 'node':
            self._node().health()
        else:
            self._gui_health()

    def restore(self, directory, checkpoint, preserve=None):
        if self.role == 'gui':
            return self._restore_gui(directory, checkpoint, preserve)
        entries = checkpoint['snapshot'].get('files', {})
        contents = {}
        for name, spec in entries.items():
            self._target(name)
            if name in PERMANENT_KERNEL:
                continue
            if spec['exists']:
                saved = signed.protected_path(directory / 'files' / name)
                if digest(saved) != spec['sha256']:
                    raise MaintenanceError('CHECKPOINT_CHECKSUM_FAILED')
                contents[name] = saved.read_bytes()
            else:
                contents[name] = None
        changed = {}
        for name, content in contents.items():
            target = self._target(name)
            if content is None:
                different = target.exists()
            else:
                different = not target.exists() or digest(target) != hashlib.sha256(content).hexdigest() or target.stat().st_mode & 0o777 != entries[name].get('mode', 0o644)
            if different:
                changed[name] = content
        common = self.common()
        application_changed = self.role == 'main' and any(name.startswith(('root/panel/', 'root/runtime/')) for name in changed)
        broker = application_changed and subprocess.run(['systemctl', 'is-active', '--quiet', 'horus-main-management'], capture_output=True).returncode == 0
        if application_changed:
            if broker:
                subprocess.run(['systemctl', 'stop', 'horus-main-management'], check=True, timeout=90)
            common.stop_web()
        try:
            for name, content in changed.items():
                self._write(name, content, entries[name].get('mode', 0o644))
            self._common = None
            if any(name.startswith('units/') for name in changed):
                subprocess.run(['systemctl', 'daemon-reload'], check=True, timeout=30)
        finally:
            if application_changed:
                self.common().restart()
                if broker:
                    subprocess.run(['systemctl', 'start', 'horus-main-management'], check=True, timeout=90)
            elif self.role == 'node':
                for name, service in [('root/panel/src/bin/xc_agent/xc_agent', 'xcvm-independent-agent'),
                                      ('root/panel/src/bin/xc_fanout/xc_fanout', 'xcvm-independent-fanout')]:
                    if name in changed:
                        subprocess.run(['systemctl', 'restart', service], check=True, timeout=45)

    @staticmethod
    def _gui_name(name):
        path = pathlib.PurePosixPath(name)
        if path.is_absolute() or '..' in path.parts or '\\' in name or str(path) != name:
            return False
        forbidden = {'private', '.git', '__pycache__', '.runtime-state', 'node_modules'}
        if forbidden.intersection(path.parts) or path.suffix.lower() in {'.sql', '.key', '.pem', '.sqlite', '.log', '.pyc'}:
            return False
        if name.startswith('panel/src/') and len(path.parts) > 2 and path.parts[2] in {'config', 'tmp', 'content', 'signals', 'storage', 'backups', 'bin', 'modules_archives', '.module_backups'}:
            return False
        return name in {'full-ui-source.json', 'LICENSE', 'NOTICE.md'} or name.startswith(('panel/src/', 'hosted-ui/', 'runtime/ui-shared/', 'generated-proxies/')) or name in {'runtime/StaticAssets.php', 'runtime/ConnectProtocol.php', 'deployment/repository.json', 'deployment/setup_full_ui.py', 'deployment/setup_hosted_panel.py', 'deployment/lifecycle_remote.py', 'deployment/setup_lifecycle.php', 'deployment/setup_manager.py', 'deployment/setup_manager_monitor.py', 'deployment/manage_manager.php', 'deployment/manager_pool.py', 'deployment/maintenance_coordinator.py', 'deployment/maintenance_runtime.py', 'deployment/signed_release.py', 'deployment/setup_maintenance.py', 'deployment/tenant_ui.py', 'deployment/update_worker.py', 'deployment/node_update.py', 'deployment/platforms.py'}

    def _verify_gui_tree(self, root, metadata):
        files = metadata.get('source_sha256')
        if metadata.get('schema') != 1 or metadata.get('role') != 'original-gui-php' or metadata.get('main_html_relay') is not False or metadata.get('backups_stored_on') != 'MAIN' or not isinstance(files, dict) or not 1 <= len(files) <= 20000:
            return False
        for name, checksum in files.items():
            if not self._gui_name(name) or not SHA.fullmatch(checksum):
                return False
            path = root / name
            if path.is_symlink() or not path.is_file() or digest(path) != checksum:
                return False
        return True

    def _prepare_gui(self, document, archive):
        metadata = None
        seen, total = set(), 0
        with tarfile.open(archive, 'r|gz') as package:
            for member in package:
                total += member.size
                if not member.isfile() or member.name in seen or not self._gui_name(member.name) or member.mode & 0o022 or member.pax_headers or member.size > 64 * 1024 * 1024 or total > 400 * 1024 * 1024:
                    raise MaintenanceError('GUI_PACKAGE_INVALID')
                seen.add(member.name)
                if member.name == 'full-ui-source.json':
                    if member.size > 4 * 1024 * 1024:
                        raise MaintenanceError('GUI_PACKAGE_INVALID')
                    metadata = json.load(package.extractfile(member))
        release = (metadata or {}).get('release', {})
        if any(release.get(key) != document[key] for key in ['repository', 'version', 'source_commit', 'source_sha256']) or set(metadata.get('source_sha256', {})) | {'full-ui-source.json'} != seen:
            raise MaintenanceError('GUI_PACKAGE_INVALID')
        return {'archive': str(archive), 'metadata': metadata}

    @staticmethod
    def _gui_public_permissions(root, metadata):
        # The root worker runs under umask 077. Normalize only verified public
        # source paths, including a fully written stage resumed after a crash.
        directories = {root}
        for name in [*metadata['source_sha256'], 'full-ui-source.json']:
            path = root / name
            path.chmod(0o644)
            parent = path.parent
            while parent != root:
                directories.add(parent)
                parent = parent.parent
        for directory in directories:
            directory.chmod(0o755)

    def _apply_gui(self, document, plan):
        stage = self.root.parent / ('.horus-next-' + signed.release_id(document))
        if stage.exists():
            if stage.is_symlink() or not self._verify_gui_tree(stage, plan['metadata']):
                raise MaintenanceError('GUI_STAGE_INVALID')
        else:
            stage.mkdir(mode=0o755)
            with tarfile.open(plan['archive'], 'r|gz') as package:
                for member in package:
                    if not member.isfile() or not self._gui_name(member.name):
                        raise MaintenanceError('GUI_PACKAGE_INVALID')
                    target = stage / member.name
                    target.parent.mkdir(parents=True, exist_ok=True)
                    target.write_bytes(package.extractfile(member).read())
            if not self._verify_gui_tree(stage, plan['metadata']):
                raise MaintenanceError('GUI_STAGE_INVALID')
        self._gui_public_permissions(stage, plan['metadata'])
        # The durable checkpoint identifies this directory without trusting a
        # path from the downloaded archive or browser.
        journals = [read_json(p) for p in (self.state / 'jobs').glob('*.json') if ID.fullmatch(p.stem)]
        job = next(j for j in journals if j.get('state') == 'running' and j.get('release_id') == signed.release_id(document))
        previous = self.root.parent / ('.horus-before-' + job['id'])
        if previous.exists() or previous.is_symlink():
            raise MaintenanceError('GUI_CHECKPOINT_EXISTS')
        self._fpm('stop')
        try:
            self.root.rename(previous)
            stage.rename(self.root)
        finally:
            self._fpm('start')

    def _fpm(self, action):
        subprocess.run(['systemctl', action, self.config['fpm_service']], check=True, timeout=60)

    def _gui_health(self):
        target = urllib.parse.urlsplit(self.config['health_url'])
        context = ssl.create_default_context()
        if self.config.get('health_ca'):
            context.load_verify_locations(cafile=str(self.config['health_ca']))
        for attempt in range(15):
            try:
                connection = http.client.HTTPSConnection(target.hostname, target.port or 443, timeout=10, context=context)
                connection.request('GET', target.path)
                result = connection.getresponse()
                ready = result.status == 200 and result.getheader('X-Horus-UI-Renderer') == 'local-php'
                result.read(1024 * 1024)
                connection.close()
                if ready:
                    return
            except (OSError, http.client.HTTPException):
                pass
            if attempt < 14:
                time.sleep(1)
        raise MaintenanceError('MAINTENANCE_HEALTH_FAILED')

    def _restore_gui(self, directory, checkpoint, preserve=None):
        previous = self.root.parent / ('.horus-before-' + checkpoint['id'])
        if checkpoint['snapshot'].get('directory') != str(previous) or previous.is_symlink():
            raise MaintenanceError('CHECKPOINT_INVALID')
        if self.root.exists() and self.current_version() == checkpoint['version'] and digest(self.root / 'full-ui-source.json') == checkpoint['snapshot'].get('metadata_sha256'):
            return
        if not previous.is_dir():
            # A failure before the source swap leaves the original app in place.
            if self.current_version() == checkpoint['version']:
                return
            raise MaintenanceError('CHECKPOINT_NOT_FOUND')
        metadata = read_json(previous / 'full-ui-source.json')
        if digest(previous / 'full-ui-source.json') != checkpoint['snapshot'].get('metadata_sha256') or not self._verify_gui_tree(previous, metadata):
            raise MaintenanceError('CHECKPOINT_CHECKSUM_FAILED')
        if preserve is not None:
            identifier(preserve)
        suffix = preserve or checkpoint['id']
        stage = self.root.parent / ('.horus-restore-' + suffix)
        if stage.exists():
            if stage.is_symlink() or not self._verify_gui_tree(stage, metadata):
                raise MaintenanceError('GUI_STAGE_INVALID')
        else:
            if any(path.is_symlink() for path in previous.rglob('*')):
                raise MaintenanceError('CHECKPOINT_LINK_REFUSED')
            shutil.copytree(previous, stage)
            if not self._verify_gui_tree(stage, metadata):
                raise MaintenanceError('GUI_STAGE_INVALID')
        self._gui_public_permissions(stage, metadata)
        retained = self.root.parent / (('.horus-before-' + preserve) if preserve else ('.horus-after-' + checkpoint['id'] + '-' + os.urandom(4).hex()))
        if retained.exists() or retained.is_symlink():
            raise MaintenanceError('GUI_RESTORE_CONFLICT')
        self._fpm('stop')
        try:
            if self.root.exists():
                self.root.rename(retained)
            stage.rename(self.root)
        finally:
            self._fpm('start')


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=pathlib.Path, required=True)
    parser.add_argument('operation', choices=['inspect', 'checkpoint', 'apply', 'restore', 'status'])
    parser.add_argument('--job')
    parser.add_argument('--release')
    parser.add_argument('--checkpoint')
    parser.add_argument('--main-checkpoint', type=pathlib.Path)
    args = parser.parse_args(argv)
    os.umask(0o077)
    executor = Executor(read_json(args.config))
    receipt = read_json(args.main_checkpoint) if args.main_checkpoint else None
    if args.operation == 'inspect':
        result = executor.inspect()
    elif args.operation == 'status':
        result = executor.status(args.job)
    elif args.operation == 'checkpoint':
        result = executor.checkpoint(args.job)
    elif args.operation == 'apply':
        result = executor.apply(args.job, args.release, receipt)
    else:
        result = executor.restore(args.job, args.checkpoint, receipt)
    print(json.dumps(result))
    return 0 if result.get('state', 'succeeded') == 'succeeded' else 1


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except MaintenanceError as error:
        print(json.dumps({'state': 'failed', 'error': str(error)}))
        raise SystemExit(1)
