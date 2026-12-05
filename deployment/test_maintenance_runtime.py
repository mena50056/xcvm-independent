"""Root filesystem/Ed25519 transaction tests; no installed service is stopped.

The fake backend replaces host services/SQL only. Signatures, protected paths,
durable journals, snapshots, recovery and file mutations are exercised for real.
Actual native playback and service integration belong to disposable-VM QA.
"""
import contextlib
import hashlib
import io
import json
import os
import pathlib
import subprocess
import sys
import tarfile
import tempfile
import time
import types
import unittest
from unittest.mock import patch

import build_signed_release as builder
import maintenance_runtime as runtime
import signed_release as signed


class FilesystemBackend:
    def __init__(self, root, state):
        self.root, self.state = root, state
        self.apply_count = self.restore_count = self.backup_count = 0
        self.fail_apply = self.fail_backup = self.fail_restore = False
        self.crash_after = None
        self.fail_health_for = set()
        self.change_identity_on_apply = False
        self.identity_value = 'b' * 64

    def identity(self):
        return self.identity_value

    def current_version(self):
        return json.loads((self.root / 'version.json').read_text())['version']

    def inspect(self):
        return {'main_instance': self.identity_value, 'nodes': []}

    def backup_main(self, job_id):
        self.backup_count += 1
        if self.fail_backup:
            raise RuntimeError('Injected SQL backup failure')
        path = self.state / ('sql-' + job_id)
        path.write_bytes(b'isolated SQL safety copy')
        path.chmod(0o600)
        return {'main_instance': self.identity_value, 'checkpoint_id': job_id,
                'sql_sha256': runtime.digest(path), 'sql_file': str(path),
                'verified': True, 'job_id': job_id}

    def prepare(self, document, assets):
        return {'files': ['code.php', 'version.json']}

    def snapshot(self, directory, plan):
        files = {}
        for name in plan.get('files', []):
            path = self.root / name
            dest = directory / name
            dest.write_bytes(path.read_bytes())
            dest.chmod(0o600)
            files[name] = runtime.digest(dest)
        return {'files': files}

    def apply(self, document, assets, plan):
        self.apply_count += 1
        runtime.atomic(self.root / 'code.php', b'new signed application')
        if self.crash_after == 'code':
            raise SystemExit('Injected process loss after code mutation')
        runtime.atomic(self.root / 'version.json', {'version': document['version']})
        if self.change_identity_on_apply:
            self.identity_value = 'e' * 64
        if self.crash_after == 'version':
            raise SystemExit('Injected process loss after complete application')
        if self.fail_apply:
            raise RuntimeError('Injected post-mutation health failure')

    def applied(self, document):
        return self.current_version() == document['version'] and (self.root / 'code.php').read_bytes() == b'new signed application'

    def health(self):
        if not (self.root / 'code.php').is_file():
            raise RuntimeError('Missing application')
        if self.current_version() in self.fail_health_for:
            raise RuntimeError('Injected restored-version health failure')

    def restore(self, directory, checkpoint, preserve=None):
        self.restore_count += 1
        if self.fail_restore:
            raise RuntimeError('Injected recovery failure')
        files = checkpoint['snapshot']['files']
        for name, expected in files.items():
            source = runtime.signed.protected_path(directory / name)
            if runtime.digest(source) != expected:
                raise RuntimeError('Corrupted checkpoint')
        for name in files:
            runtime.atomic(self.root / name, (directory / name).read_bytes())


@unittest.skipUnless(hasattr(os, 'geteuid') and os.geteuid() == 0, 'Root-only protected filesystem tests')
class MaintenanceTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='horus-maintenance-test-', dir='/root')
        self.addCleanup(self.temporary.cleanup)
        self.base = pathlib.Path(self.temporary.name)
        self.root, self.state, self.catalog, self.updates = [self.base / name for name in ['app', 'state', 'catalog', 'updates']]
        for path in [self.root, self.state, self.catalog, self.updates]:
            path.mkdir(mode=0o700)
        runtime.atomic(self.root / 'version.json', {'version': 'v0.1.0-lab.14'})
        runtime.atomic(self.root / 'code.php', b'previous application')
        runtime.atomic(self.root / 'customer-data.json', {'existing': ['customer', 'stream']})
        self.customer_before = (self.root / 'customer-data.json').read_bytes()
        self.key, self.public, self.trust = [self.base / name for name in ['signing.key', 'signing.pub', 'trust.json']]
        now = int(time.time())
        builder.generate_key(self.key, self.public, self.trust, now - 60, now + 86400)
        self.backend = FilesystemBackend(self.root, self.state)
        self.config = {'schema': 1, 'role': 'main', 'root': str(self.root), 'state': str(self.state),
                       'catalog': str(self.catalog), 'trust': str(self.trust), 'update_state': str(self.updates)}
        self.executor = runtime.Executor(self.config, self.backend)
        self.document, self.release = self.make_release()
        self.job = '1' * 32

    def make_release(self, sequence=15, version='v0.1.0-lab.15'):
        stage = self.base / ('release-' + str(sequence))
        stage.mkdir(mode=0o700)
        artifacts = {}
        for role, (name, limit) in signed.ARTIFACTS.items():
            path = stage / name
            path.write_bytes(('isolated verified ' + role).encode())
            path.chmod(0o600)
            artifacts[role] = {'file': name, 'sha256': runtime.digest(path), 'bytes': path.stat().st_size}
        trust = json.loads(self.trust.read_text())
        now = int(time.time())
        document = {'schema': 1, 'kind': 'horus-signed-release', 'repository': signed.REPOSITORY,
                    'version': version, 'source_commit': 'a' * 40, 'source_sha256': 'c' * 64,
                    'signing_key': next(iter(trust['keys'])), 'sequence': sequence,
                    'issued_at': now - 1, 'expires_at': now + 3600,
                    'from_versions': {role: ['v0.1.0-lab.14'] for role in ['main', 'node', 'gui']},
                    'compatibility': {'management_profile': 'hosted-full', 'database_migrations': []},
                    'artifacts': artifacts}
        builder.sign_document(document, self.key, stage / signed.MANIFEST, stage / signed.SIGNATURE)
        release = signed.release_id(document)
        stage.rename(self.catalog / release)
        return document, release

    def receipt(self, job='9' * 32):
        return {'main_instance': 'b' * 64, 'checkpoint_id': job, 'sql_sha256': 'c' * 64, 'verified': True, 'job_id': job}

    def gui_fixture(self, name):
        base = self.base / name
        root, state = base / 'tenant' / 'app', base / 'state'
        root.mkdir(parents=True, mode=0o755)
        state.mkdir(mode=0o700)
        for directory in ['jobs', 'checkpoints']:
            (state / directory).mkdir(mode=0o700)
        backend = runtime.SystemBackend(dict(self.config, role='gui', root=root, state=state))
        old = {'hosted-ui/router.php': b'<?php echo "old GUI";',
               'panel/src/Public/assets/style.css': b'/* old GUI */'}
        new = {'hosted-ui/router.php': b'<?php echo "new GUI";',
               'panel/src/Public/assets/style.css': b'/* new GUI */'}
        def metadata(files, version):
            return {'schema': 1, 'role': 'original-gui-php', 'main_html_relay': False,
                    'backups_stored_on': 'MAIN',
                    'source_sha256': {n: hashlib.sha256(data).hexdigest() for n, data in files.items()},
                    'release': dict(self.document, version=version)}
        def files_with_metadata(files, version):
            return dict(files, **{'full-ui-source.json': json.dumps(metadata(files, version)).encode()})
        for filename, data in files_with_metadata(old, 'v0.1.0-lab.14').items():
            path = root / filename
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
            path.chmod(0o644)
        for path in [root, *[p for p in root.rglob('*') if p.is_dir()]]:
            path.chmod(0o755)
        archive = base / 'gui.tar.gz'
        with tarfile.open(archive, 'w:gz', format=tarfile.GNU_FORMAT) as package:
            for filename, data in files_with_metadata(new, self.document['version']).items():
                member = tarfile.TarInfo(filename)
                member.mode, member.size = 0o644, len(data)
                package.addfile(member, io.BytesIO(data))
        plan = backend._prepare_gui(self.document, archive)
        runtime.atomic(state / 'jobs' / (self.job + '.json'),
                       {'id': self.job, 'state': 'running', 'release_id': self.release})
        checkpoint_dir = state / 'checkpoints' / self.job
        checkpoint_dir.mkdir(mode=0o700)
        checkpoint = {'id': self.job, 'version': 'v0.1.0-lab.14',
                      'snapshot': backend.snapshot(checkpoint_dir, {})}
        runtime.atomic(checkpoint_dir / 'checkpoint.json', checkpoint)
        return backend, plan, checkpoint, old, new

    def assert_gui_public_permissions_and_private_journal(self, backend, files):
        self.assertEqual(backend.root.stat().st_mode & 0o777, 0o755)
        for path in backend.root.rglob('*'):
            self.assertEqual(path.stat().st_mode & 0o777, 0o755 if path.is_dir() else 0o644, str(path))
        # Popen enters cwd before dropping privileges. Reading relative to cwd
        # tests app traversal without granting access to /root fixture ancestors.
        result = subprocess.run([sys.executable, '-c',
                                 "import pathlib;print(pathlib.Path('hosted-ui/router.php').read_text())"],
                                cwd=backend.root, user=65534, group=65534, extra_groups=[],
                                capture_output=True, text=True, check=True)
        self.assertEqual(result.stdout.strip(), files['hosted-ui/router.php'].decode())
        for directory in [backend.state, backend.state / 'jobs', backend.state / 'checkpoints']:
            self.assertEqual(directory.stat().st_mode & 0o777, 0o700)
        self.assertEqual((backend.state / 'jobs' / (self.job + '.json')).stat().st_mode & 0o777, 0o600)

    def test_gui_fresh_and_resumed_apply_and_restore_publish_readable_code_under_umask_077(self):
        previous_umask = os.umask(0o077)
        try:
            for resumed in [False, True]:
                with self.subTest(resumed=resumed):
                    backend, plan, checkpoint, old, new = self.gui_fixture('gui-mode-' + str(resumed))
                    if resumed:
                        stage = backend.root.parent / ('.horus-next-' + self.release)
                        stage.mkdir(mode=0o755)
                        with tarfile.open(plan['archive'], 'r:gz') as package:
                            for member in package:
                                path = stage / member.name
                                path.parent.mkdir(parents=True, exist_ok=True)
                                path.write_bytes(package.extractfile(member).read())
                        self.assertEqual(stage.stat().st_mode & 0o777, 0o700)
                        self.assertEqual((stage / 'hosted-ui').stat().st_mode & 0o777, 0o700)
                        self.assertEqual((stage / 'hosted-ui/router.php').stat().st_mode & 0o777, 0o600)
                    with patch.object(backend, '_fpm') as fpm:
                        backend._apply_gui(self.document, plan)
                        self.assert_gui_public_permissions_and_private_journal(backend, new)
                        if resumed:
                            previous = backend.root.parent / ('.horus-before-' + self.job)
                            stage = backend.root.parent / ('.horus-restore-' + self.job)
                            stage.mkdir(mode=0o755)
                            for source in previous.rglob('*'):
                                if source.is_file():
                                    path = stage / source.relative_to(previous)
                                    path.parent.mkdir(parents=True, exist_ok=True)
                                    path.write_bytes(source.read_bytes())
                            self.assertEqual(stage.stat().st_mode & 0o777, 0o700)
                            self.assertEqual((stage / 'hosted-ui/router.php').stat().st_mode & 0o777, 0o600)
                        backend._restore_gui(backend.state / 'checkpoints' / self.job, checkpoint)
                        self.assert_gui_public_permissions_and_private_journal(backend, old)
                    self.assertEqual([args.args[0] for args in fpm.call_args_list], ['stop', 'start', 'stop', 'start'])
        finally:
            os.umask(previous_umask)

    def test_main_bootstrap_and_restore_keep_installer_helpers_readable_under_umask_077(self):
        self.root.chmod(0o755)
        deployment = self.root / 'deployment'
        deployment.mkdir(mode=0o755)
        deployment.chmod(0o755)
        workers, units = self.base / 'workers', self.base / 'units'
        for directory in [workers, units]:
            directory.mkdir(mode=0o755)
            directory.chmod(0o755)
        helper_names = ['trusted-node.py', 'fetch_release.py', 'install.py', 'configure.py']
        old = {name: ('# previous helper ' + name + '\n').encode() for name in helper_names}
        for name, content in old.items():
            target = deployment / name
            target.write_bytes(content)
            target.chmod(0o644)
        bootstrap = {name: ('# verified bootstrap ' + name + '\n').encode()
                     for name in signed.BOOTSTRAP_REQUIRED}
        plan = {'targets': ['root/deployment/' + name for name in helper_names], 'bootstrap': bootstrap}
        backend = runtime.SystemBackend(runtime.configuration(self.config))
        common = types.SimpleNamespace(allowed=lambda _: False)
        checkpoint_dir = self.state / 'bootstrap-mode-checkpoint'
        checkpoint_dir.mkdir(mode=0o700)
        actual_run = subprocess.run
        def no_host_mutation(arguments, *args, **kwargs):
            if arguments[0] == 'systemctl':
                self.assertEqual(arguments, ['systemctl', 'daemon-reload'])
                return subprocess.CompletedProcess(arguments, 0)
            return actual_run(arguments, *args, **kwargs)

        def assert_helpers(expected):
            for name, content in expected.items():
                target = deployment / name
                self.assertEqual(target.read_bytes(), content)
                self.assertEqual(target.stat().st_uid, 0)
                self.assertEqual(target.stat().st_mode & 0o777, 0o644, name)
            # Enter the public code directory before dropping privileges, just
            # as the GUI mode test does; /root fixture ancestors stay private.
            result = subprocess.run([sys.executable, '-c',
                                     'import json,pathlib,sys;print(json.dumps({n:pathlib.Path(n).read_text() for n in sys.argv[1:]}))',
                                     *helper_names], cwd=deployment, user=65534, group=65534, extra_groups=[],
                                    capture_output=True, text=True, check=True)
            self.assertEqual(json.loads(result.stdout), {n: c.decode() for n, c in expected.items()})

        previous_umask = os.umask(0o077)
        try:
            with patch.object(backend, 'common', return_value=common), \
                    patch.object(runtime, 'WORKERS', workers), patch.object(runtime, 'UNITS', units), \
                    patch.object(runtime.subprocess, 'run', side_effect=no_host_mutation):
                checkpoint = {'snapshot': backend.snapshot(checkpoint_dir, plan)}
                runtime.atomic(checkpoint_dir / 'checkpoint.json', checkpoint)
                journal = self.state / 'private-permission-journal.json'
                secret = self.state / 'private-permission.key'
                runtime.atomic(journal, {'state': 'isolated test'})
                runtime.atomic(secret, b'isolated private bytes')
                # Only daemon-reload is a mocked host operation. The source
                # writes and unprivileged reads are real filesystem operations.
                backend._install_bootstrap(plan)
                assert_helpers({name: bootstrap['deployment/' + name] for name in helper_names})
                backend.restore(checkpoint_dir, checkpoint)
                assert_helpers(old)
                for path in [journal, secret, checkpoint_dir / 'checkpoint.json',
                             *(checkpoint_dir / 'files').rglob('*')]:
                    if path.is_file():
                        self.assertEqual(path.stat().st_mode & 0o777, 0o600, str(path))
                        self.assertEqual(path.stat().st_uid, 0)
        finally:
            os.umask(previous_umask)

    def test_successful_real_signed_transaction_is_idempotent_and_preserves_customers(self):
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'succeeded')
        self.assertTrue(result['signed'])
        self.assertTrue(result['main_checkpoint']['verified'])
        self.assertEqual(self.backend.backup_count, 1)
        self.assertEqual(self.executor.apply(self.job, self.release)['state'], 'succeeded')
        self.assertEqual(self.backend.apply_count, 1)
        self.assertEqual((self.root / 'customer-data.json').read_bytes(), self.customer_before)

    def test_sql_backup_failure_aborts_before_any_code_mutation(self):
        self.backend.fail_backup = True
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'failed')
        self.assertFalse(result['rollback'])
        self.assertEqual(self.backend.apply_count, 0)
        self.assertEqual((self.root / 'code.php').read_bytes(), b'previous application')

    def test_gui_prepare_failure_has_durable_unchanged_proof_without_a_checkpoint(self):
        tenant = self.base / 'TEST' / 'app'
        tenant.mkdir(parents=True)
        config = dict(self.config, role='gui', root=str(tenant), panel_id='TEST', scope='tenant',
                      main_instance='b' * 64, fpm_service='horus-ui-tenant-test',
                      health_url='https://192.0.2.1/TEST/login')
        with patch.object(runtime, 'GUI_TENANTS', self.base):
            executor = runtime.Executor(config, self.backend)
        with patch.object(self.backend, 'prepare', side_effect=RuntimeError('GUI_PACKAGE_INVALID /private/path')):
            result = executor.apply(self.job, self.release, self.receipt())
        self.assertEqual(result['state'], 'failed')
        self.assertIs(result['mutation_started'], False)
        self.assertIs(result['unchanged'], True)
        self.assertEqual(result['role'], 'gui')
        self.assertEqual(result['release_id'], self.release)
        self.assertFalse((self.state / 'checkpoints' / self.job / 'checkpoint.json').exists())
        self.assertEqual(self.backend.apply_count, 0)
        self.assertEqual(self.backend.restore_count, 0)
        self.assertEqual(executor.status(self.job)['unchanged'], True)
        self.assertNotIn('/private/path', json.dumps(result))

    def test_interruption_before_mutation_recovers_as_unchanged_without_restore(self):
        with patch.object(self.backend, 'prepare', side_effect=SystemExit('Process loss before checkpoint')):
            with self.assertRaises(SystemExit):
                self.executor.apply(self.job, self.release)
        running = self.executor.status(self.job)
        self.assertIs(running['mutation_started'], False)
        self.assertNotIn('unchanged', running)
        result = runtime.Executor(self.config, self.backend).apply(self.job, self.release)
        self.assertEqual(result['state'], 'failed')
        self.assertIs(result['unchanged'], True)
        self.assertEqual(self.backend.apply_count, 0)
        self.assertEqual(self.backend.restore_count, 0)

    def test_mutation_flag_is_durable_before_backend_entry_and_cannot_claim_unchanged_after_loss(self):
        def interrupted(*args):
            saved = runtime.read_json(self.state / 'jobs' / (self.job + '.json'))
            self.assertIs(saved['mutation_started'], True)
            raise SystemExit('Process loss at mutation boundary')
        with patch.object(self.backend, 'apply', side_effect=interrupted):
            with self.assertRaises(SystemExit):
                self.executor.apply(self.job, self.release)
        result = self.executor.status(self.job)
        self.assertIs(result['mutation_started'], True)
        self.assertNotIn('unchanged', result)
        recovered = runtime.Executor(self.config, self.backend).apply(self.job, self.release)
        self.assertTrue(recovered['rollback'])
        self.assertNotIn('unchanged', recovered)
        self.assertEqual(self.backend.restore_count, 1)

    def test_legacy_failed_journal_without_flag_does_not_acquire_unchanged_proof(self):
        self.backend.fail_backup = True
        self.executor.apply(self.job, self.release)
        path = self.state / 'jobs' / (self.job + '.json')
        legacy = runtime.read_json(path)
        legacy.pop('mutation_started')
        runtime.atomic(path, legacy)
        result = runtime.Executor(self.config, self.backend).apply(self.job, self.release)
        self.assertEqual(result['state'], 'failed')
        self.assertNotIn('mutation_started', result)
        self.assertNotIn('unchanged', result)

    def test_missing_checkpoint_restore_is_explicitly_unchanged_and_never_marked_rolled_back(self):
        result = self.executor.restore(self.job, 'f' * 32)
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(result['error'], 'CHECKPOINT_NOT_FOUND')
        self.assertIs(result['mutation_started'], False)
        self.assertIs(result['unchanged'], True)
        self.assertFalse(result['rollback'])
        self.assertEqual(self.backend.restore_count, 0)

    def test_health_failure_rolls_back_real_files_and_retains_highwater(self):
        self.backend.fail_apply = True
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertFalse(result['needs_attention'])
        self.assertEqual(self.backend.current_version(), 'v0.1.0-lab.14')
        self.assertEqual((self.root / 'code.php').read_bytes(), b'previous application')
        self.assertEqual(runtime.read_json(self.state / 'highwater.json')['sequence'], 15)
        self.assertEqual((self.root / 'customer-data.json').read_bytes(), self.customer_before)

    def test_failed_rollback_is_needs_attention_not_false_success(self):
        self.backend.fail_apply = self.backend.fail_restore = True
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'needs_attention')
        self.assertFalse(result['rollback'])
        self.assertTrue(result['needs_attention'])

    def test_recovery_after_complete_apply_checks_files_without_applying_twice(self):
        self.backend.crash_after = 'version'
        with self.assertRaises(SystemExit):
            self.executor.apply(self.job, self.release)
        self.assertEqual(self.executor.status(self.job)['state'], 'running')
        self.backend.crash_after = None
        result = runtime.Executor(self.config, self.backend).apply(self.job, self.release)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.backend.apply_count, 1)
        self.assertEqual(self.backend.restore_count, 0)

    def test_recovery_after_partial_apply_restores_previous_files(self):
        self.backend.crash_after = 'code'
        with self.assertRaises(SystemExit):
            self.executor.apply(self.job, self.release)
        self.backend.crash_after = None
        result = runtime.Executor(self.config, self.backend).apply(self.job, self.release)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.backend.apply_count, 1)
        self.assertEqual(self.backend.current_version(), 'v0.1.0-lab.14')

    def test_explicit_restore_makes_a_fresh_main_backup_and_keeps_sequence(self):
        self.executor.apply(self.job, self.release)
        result = self.executor.restore('2' * 32, self.job)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(result['version'], 'v0.1.0-lab.14')
        self.assertEqual(self.backend.backup_count, 2)
        self.assertEqual(self.executor.restore('2' * 32, self.job)['state'], 'succeeded')
        self.assertEqual(self.backend.backup_count, 2)
        self.assertEqual(runtime.read_json(self.state / 'highwater.json')['sequence'], 15)

    def test_owner_can_reapply_same_valid_release_after_software_restore(self):
        self.executor.apply(self.job, self.release)
        self.executor.restore('2' * 32, self.job)
        result = self.executor.apply('3' * 32, self.release)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.backend.apply_count, 2)
        self.assertEqual(runtime.read_json(self.state / 'highwater.json')['sequence'], 15)

    def test_owner_can_retry_same_valid_release_after_backup_failure(self):
        self.backend.fail_backup = True
        self.assertEqual(self.executor.apply(self.job, self.release)['state'], 'failed')
        self.backend.fail_backup = False
        result = self.executor.apply('2' * 32, self.release)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.backend.apply_count, 1)

    def test_equal_sequence_with_another_release_or_lower_sequence_is_refused(self):
        self.backend.fail_backup = True
        self.executor.apply(self.job, self.release)
        self.backend.fail_backup = False
        _, other = self.make_release(sequence=15, version='v0.1.0-lab.16')
        self.assertEqual(self.executor.apply('2' * 32, other)['state'], 'failed')
        _, lower = self.make_release(sequence=14)
        self.assertEqual(self.executor.apply('3' * 32, lower)['state'], 'failed')
        self.assertEqual(self.backend.apply_count, 0)
        self.assertEqual(runtime.read_json(self.state / 'highwater.json')['sequence'], 15)

    def test_same_release_cannot_reapply_when_already_installed(self):
        self.assertEqual(self.executor.apply(self.job, self.release)['state'], 'succeeded')
        self.assertEqual(self.executor.apply('2' * 32, self.release)['state'], 'failed')
        self.assertEqual(self.backend.apply_count, 1)

    def test_checkpoint_identity_change_prevents_restore(self):
        self.executor.apply(self.job, self.release)
        self.backend.identity_value = 'e' * 64
        result = self.executor.restore('2' * 32, self.job)
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(result['error'], 'CHECKPOINT_INSTANCE_MISMATCH')
        self.assertEqual(self.backend.restore_count, 0)

    def test_identity_change_during_update_requires_attention_without_cross_instance_restore(self):
        self.backend.change_identity_on_apply = True
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'needs_attention')
        self.assertEqual(result['error'], 'CHECKPOINT_INSTANCE_MISMATCH')
        self.assertFalse(result['rollback'])
        self.assertEqual(self.backend.restore_count, 0)

    def test_damaged_checkpoint_is_not_written_to_the_app(self):
        self.executor.apply(self.job, self.release)
        (self.state / 'checkpoints' / self.job / 'code.php').write_bytes(b'corruption')
        result = self.executor.restore('2' * 32, self.job)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual((self.root / 'code.php').read_bytes(), b'new signed application')

    def test_restore_health_failure_reverts_to_pre_restore_files_and_has_safety_checkpoint(self):
        self.executor.apply(self.job, self.release)
        self.backend.fail_health_for.add('v0.1.0-lab.14')
        result = self.executor.restore('2' * 32, self.job)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertFalse(result['needs_attention'])
        self.assertEqual(result['checkpoint_id'], '2' * 32)
        self.assertEqual(result['restore_checkpoint_id'], self.job)
        self.assertEqual(self.backend.current_version(), 'v0.1.0-lab.15')
        self.assertEqual(self.backend.backup_count, 2)
        self.assertEqual((self.root / 'customer-data.json').read_bytes(), self.customer_before)

    def test_completed_restore_can_be_rolled_back_by_the_coordinator(self):
        self.executor.apply(self.job, self.release)
        result = self.executor.restore('2' * 32, self.job)
        self.assertEqual(result['state'], 'succeeded')
        self.assertIs(result['mutation_started'], True)
        self.assertNotIn('unchanged', result)
        self.assertEqual(self.backend.current_version(), 'v0.1.0-lab.14')
        result = self.executor.restore('3' * 32, '2' * 32)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.backend.current_version(), 'v0.1.0-lab.15')
        self.assertEqual(self.backend.backup_count, 3)
        self.assertEqual(runtime.read_json(self.state / 'highwater.json')['sequence'], 15)

    def test_actual_runtime_cli_exposes_only_sanitized_nonmutation_proof(self):
        config = self.base / 'config.json'
        runtime.atomic(config, self.config)
        output = io.StringIO()
        with (patch.object(runtime, 'SystemBackend', return_value=self.backend),
              patch.object(self.backend, 'prepare', side_effect=RuntimeError('/private/secret credential')),
              contextlib.redirect_stdout(output)):
            status = runtime.main(['--config', str(config), 'apply', '--job', self.job, '--release', self.release])
        self.assertEqual(status, 1)
        result = json.loads(output.getvalue())
        self.assertIs(result['unchanged'], True)
        self.assertIs(result['mutation_started'], False)
        self.assertEqual(result['error'], 'MAINTENANCE_FAILED')
        for private in ['request_target', 'main_checkpoint', 'sql_file', '/private/', 'credential']:
            self.assertNotIn(private, output.getvalue())

    def test_main_precheckpoint_promotes_to_restore_without_duplicate_sql(self):
        self.executor.apply(self.job, self.release)
        safety = self.executor.checkpoint('2' * 32)
        self.assertEqual(safety['state'], 'succeeded')
        self.assertEqual(self.backend.backup_count, 2)
        result = self.executor.restore('2' * 32, self.job)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.backend.backup_count, 2)
        self.assertEqual(result['checkpoint_id'], '2' * 32)
        self.assertEqual(self.backend.current_version(), 'v0.1.0-lab.14')

    def test_system_restore_never_downgrades_permanent_signed_kernel(self):
        kernel = self.root / 'deployment/update_worker.py'
        kernel.parent.mkdir()
        runtime.atomic(kernel, b'new permanent signed gate')
        cp = self.state / 'kernel-checkpoint'
        cp.mkdir(mode=0o700)
        old = cp / 'files/root/deployment/update_worker.py'
        old.parent.mkdir(parents=True)
        runtime.atomic(old, b'old unsigned updater')
        checkpoint = {'snapshot': {'files': {'root/deployment/update_worker.py': {
            'exists': True, 'sha256': runtime.digest(old), 'mode': 0o644}}}}
        backend = runtime.SystemBackend(runtime.configuration(self.config))
        common = types.SimpleNamespace(allowed=lambda _: True)
        with patch.object(backend, 'common', return_value=common), patch.object(runtime.subprocess, 'run') as commands:
            backend.restore(cp, checkpoint)
        self.assertEqual(kernel.read_bytes(), b'new permanent signed gate')
        commands.assert_not_called()

    def test_checkpoint_can_promote_to_update_same_job_without_duplicate_sql(self):
        result = self.executor.checkpoint(self.job)
        self.assertEqual(result['state'], 'succeeded')
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.backend.backup_count, 1)
        self.assertEqual(result['checkpoint_id'], self.job)
        self.executor.restore('2' * 32, self.job)
        self.assertEqual((self.root / 'code.php').read_bytes(), b'previous application')

    def test_reused_request_with_other_target_is_rejected(self):
        self.executor.apply(self.job, self.release)
        with self.assertRaisesRegex(runtime.MaintenanceError, 'REQUEST_REUSED'):
            self.executor.apply(self.job, 'f' * 64)

    def test_modified_artifact_is_refused_before_backup_or_mutation(self):
        path = self.catalog / self.release / signed.ARTIFACTS['main_payload'][0]
        path.write_bytes(b'replacement')
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(self.backend.backup_count, 0)
        self.assertEqual(self.backend.apply_count, 0)

    def test_modified_signature_is_refused_before_backup(self):
        path = self.catalog / self.release / signed.SIGNATURE
        path.write_bytes(bytes(64))
        result = self.executor.apply(self.job, self.release)
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(self.backend.backup_count, 0)

    def test_busy_worker_does_not_start_another_transaction(self):
        with self.executor.lock():
            with self.assertRaisesRegex(runtime.MaintenanceError, 'BUSY'):
                runtime.Executor(self.config, self.backend).apply(self.job, self.release)
        self.assertEqual(self.backend.apply_count, 0)

    def test_journal_and_artifact_symlinks_are_rejected(self):
        path = self.state / 'jobs' / (self.job + '.json')
        path.symlink_to(self.root / 'customer-data.json')
        with self.assertRaises(ValueError):
            self.executor.apply(self.job, self.release)
        self.assertEqual((self.root / 'customer-data.json').read_bytes(), self.customer_before)

    def test_node_requires_verified_receipt_bound_to_same_main(self):
        config = dict(self.config, role='node', main_instance='b' * 64)
        executor = runtime.Executor(config, self.backend)
        result = executor.apply(self.job, self.release, dict(self.receipt(), main_instance='a' * 64))
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(result['error'], 'MAIN_BACKUP_REQUIRED')
        self.assertEqual(self.backend.apply_count, 0)

    def test_node_uses_main_receipt_without_copying_or_dumping_sql_locally(self):
        config = dict(self.config, role='node', main_instance='b' * 64)
        executor = runtime.Executor(config, self.backend)
        result = executor.apply(self.job, self.release, self.receipt())
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.backend.backup_count, 0)
        self.assertFalse(list(self.state.glob('sql-*')))

    def test_shared_gui_root_and_service_are_not_customer_targets(self):
        config = {key: value for key, value in self.config.items() if key != 'update_state'}
        config.update(role='gui', scope='shared', panel_id='TEST', main_instance='b' * 64,
                      fpm_service='horus-ui-fpm', health_url='https://192.0.2.1/TEST/login')
        with self.assertRaisesRegex(runtime.MaintenanceError, 'TENANT_GUI_SCOPE'):
            runtime.Executor(config, self.backend)

    def test_public_job_strips_private_receipt_and_error_details(self):
        result = self.executor.apply(self.job, self.release)
        public = runtime.public_job(dict(result, private_key='secret', sql_file='/main/private.sql', request_target='hidden'))
        self.assertNotIn('main_checkpoint', public)
        self.assertNotIn('sql_file', public)
        self.assertNotIn('private_key', public)
        self.assertNotIn('request_target', public)

    def test_inspection_exposes_history_but_never_sql_or_secrets(self):
        self.executor.apply(self.job, self.release)
        result = self.executor.inspect()
        self.assertEqual(result['version'], self.document['version'])
        self.assertEqual(result['sequence'], 15)
        self.assertEqual(result['highwater_release_id'], self.release)
        self.assertEqual(result['checkpoints'][0]['id'], self.job)
        self.assertNotIn('sql_file', json.dumps(result))

    def test_config_does_not_allow_browser_supplied_commands(self):
        with self.assertRaisesRegex(runtime.MaintenanceError, 'CONFIGURATION'):
            runtime.Executor(dict(self.config, command='anything'), self.backend)

    def test_gui_archive_refuses_state_and_parent_escape_members(self):
        config = dict(self.config, role='gui', panel_id='TEST', scope='tenant', main_instance='b' * 64)
        backend = runtime.SystemBackend(config)
        for name in ['../escape.php', 'panel/src/config/private.json', 'hosted-ui/session.key']:
            path = self.base / 'gui.tar.gz'
            with tarfile.open(path, 'w:gz') as archive:
                member = tarfile.TarInfo(name)
                member.size = 1
                archive.addfile(member, io.BytesIO(b'x'))
            with self.assertRaisesRegex(runtime.MaintenanceError, 'GUI_PACKAGE_INVALID'):
                backend._prepare_gui(self.document, path)

    def test_node_identity_ignores_lease_epoch_counters_but_binds_key_material(self):
        path = self.root / 'panel/src/config/cluster/agent.json'
        path.parent.mkdir(parents=True)
        value = {'node_uuid': 'owned-node', 'server_id': 2, 'enrolled': True, 'node_sign_seed': 'seed',
                 'node_box_sk': 'box', 'panel_sign_pub': 'public', 'epochs': [], 'cmd_seq': 1}
        runtime.atomic(path, value)
        backend = runtime.SystemBackend(dict(self.config, role='node', main_instance='b' * 64))
        first = backend.identity()
        value.update(epochs=[{'epoch': 2}], cmd_seq=20, pending_eph_sk='new temporary value')
        runtime.atomic(path, value)
        self.assertEqual(first, backend.identity())
        value['node_sign_seed'] = 'another node key'
        runtime.atomic(path, value)
        self.assertNotEqual(first, backend.identity())

    def test_fresh_node_requires_operator_baseline_pin_for_app_owned_installation_metadata(self):
        installed = self.root / 'installed.json'
        runtime.atomic(installed, {'role': 'node', 'repository': signed.REPOSITORY, 'version': 'v0.1.0-lab.14'})
        os.chown(installed, 65534, 65534)
        config = dict(self.config, role='node', main_instance='b' * 64)
        backend = runtime.SystemBackend(runtime.configuration(config))
        with self.assertRaisesRegex(runtime.MaintenanceError, 'NODE_BASELINE_REQUIRED'):
            backend.current_version()
        backend = runtime.SystemBackend(runtime.configuration(dict(config, baseline_version='v0.1.0-lab.14')))
        self.assertEqual(backend.current_version(), 'v0.1.0-lab.14')
        runtime.atomic(self.updates / 'node-version.json', {'version': 'v0.1.0-lab.15'}, 0o644)
        self.assertEqual(backend.current_version(), 'v0.1.0-lab.15')

    def test_operator_baseline_pin_cannot_silently_accept_different_installed_role_or_version(self):
        installed = self.root / 'installed.json'
        runtime.atomic(installed, {'role': 'node', 'repository': signed.REPOSITORY, 'version': 'v0.1.0-lab.14'})
        backend = runtime.SystemBackend(runtime.configuration(dict(self.config, role='node', main_instance='b' * 64, baseline_version='v0.1.0-lab.13')))
        with self.assertRaisesRegex(runtime.MaintenanceError, 'NODE_BASELINE_REQUIRED'):
            backend.current_version()
        with self.assertRaisesRegex(runtime.MaintenanceError, 'CONFIGURATION'):
            runtime.configuration(dict(self.config, baseline_version='v0.1.0-lab.14'))

    def test_snapshot_reads_application_bytes_only_inside_the_application_account_context(self):
        target = self.root / 'panel/src/Core/example.php'
        target.parent.mkdir(parents=True)
        runtime.atomic(target, b'<?php echo "fixture";', 0o644)
        cp = self.state / 'app-read-checkpoint'
        cp.mkdir(mode=0o700)
        active = [False]
        @contextlib.contextmanager
        def application():
            active[0] = True
            try:
                yield
            finally:
                active[0] = False
        common = types.SimpleNamespace(allowed=lambda _: True, panel_user=application)
        backend = runtime.SystemBackend(runtime.configuration(self.config))
        actual_open = os.open
        def checked_open(path, flags, *args, **kwargs):
            if pathlib.Path(path) == target:
                self.assertTrue(active[0], 'Application source was read using root privileges')
            return actual_open(path, flags, *args, **kwargs)
        with patch.object(backend, 'common', return_value=common), patch.object(runtime.os, 'open', side_effect=checked_open):
            result = backend.snapshot(cp, {'targets': ['root/panel/src/Core/example.php']})
        self.assertEqual(result['files']['root/panel/src/Core/example.php']['sha256'], hashlib.sha256(target.read_bytes()).hexdigest())

    def test_snapshot_does_not_follow_a_leaf_symlink_swapped_after_validation(self):
        target = self.root / 'panel/src/Core/example.php'
        target.parent.mkdir(parents=True)
        runtime.atomic(target, b'<?php echo "fixture";', 0o644)
        secret = self.base / 'root-only-secret'
        runtime.atomic(secret, b'never export root private bytes')
        cp = self.state / 'raced-checkpoint'
        cp.mkdir(mode=0o700)
        @contextlib.contextmanager
        def raced_application():
            target.unlink()
            target.symlink_to(secret)
            yield
        common = types.SimpleNamespace(allowed=lambda _: True, panel_user=raced_application)
        backend = runtime.SystemBackend(runtime.configuration(self.config))
        with patch.object(backend, 'common', return_value=common), self.assertRaises(OSError):
            backend.snapshot(cp, {'targets': ['root/panel/src/Core/example.php']})
        self.assertFalse((cp / 'files/root/panel/src/Core/example.php').exists())

    def test_gui_members_allow_literal_vendor_scope_and_fixed_maintenance_helpers(self):
        self.assertTrue(runtime.SystemBackend._gui_name('panel/src/Public/assets/admin/libs/@algolia/autocomplete.js'))
        for name in ['maintenance_coordinator.py', 'maintenance_runtime.py', 'signed_release.py', 'setup_maintenance.py', 'tenant_ui.py', 'update_worker.py', 'node_update.py']:
            self.assertTrue(runtime.SystemBackend._gui_name('deployment/' + name))
        self.assertFalse(runtime.SystemBackend._gui_name('deployment/arbitrary-hook.py'))


if __name__ == '__main__':
    unittest.main()
