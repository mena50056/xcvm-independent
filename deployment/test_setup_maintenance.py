"""Root enrollment planning/rollback tests, with real protected temporary files.

Only fixed installation destinations are redirected to a private Linux fixture.
No installed service, network host or actual /etc, /opt or updater is changed.
"""
import copy
import fcntl
import json
import os
import pathlib
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

import build_signed_release as builder
import maintenance_runtime as runtime
import setup_maintenance as setup
import signed_release as signed


@unittest.skipUnless(os.name == 'posix' and os.geteuid() == 0 and shutil.which('openssl') and shutil.which('ssh-keygen'),
                     'Root Linux/OpenSSL/OpenSSH enrollment boundary required')
class EnrollmentTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='.horus-enrollment-', dir=pathlib.Path.home())
        self.base = pathlib.Path(self.temp.name)
        self.source = self.base / 'protected-source'
        self.source.mkdir(mode=0o755)
        original = pathlib.Path(setup.__file__).parent
        self.kernel = {name: (original / name).read_bytes() for name in setup.KERNEL}
        for name, content in self.kernel.items():
            (self.source / name).write_bytes(content)
            (self.source / name).chmod(0o644)
        self.host = self.base / 'main'
        (self.host / 'deployment').mkdir(mode=0o755, parents=True)
        for name in setup.KERNEL:
            (self.host / 'deployment' / name).write_text('old installed ' + name)
            (self.host / 'deployment' / name).chmod(0o600)
        self.updates, self.workers = self.base / 'updates', self.base / 'workers'
        self.updates.mkdir(mode=0o755)
        self.workers.mkdir(mode=0o755)
        self.trust = self.base / 'trust.json'
        builder.generate_key(self.base / 'offline/private.pem', self.base / 'offline/public.der', self.trust,
                             int(time.time()) - 60, int(time.time()) + 86400)
        self.proposed, self.output = self.base / 'proposed.json', self.base / 'etc/config.json'
        self.value = {'schema': 1, 'role': 'main', 'root': str(self.host), 'state': str(self.base / 'state'),
                      'catalog': str(self.base / 'catalog'), 'trust': str(self.trust)}
        self.patches = [patch.object(setup, '__file__', str(self.source / 'setup_maintenance.py')),
                        patch.object(setup, 'WORKERS', self.workers),
                        patch.object(setup, 'DEFAULT_UPDATE_STATE', self.updates),
                        patch.object(runtime, 'GUI_TENANTS', self.base / 'tenants')]
        for change in self.patches:
            change.start()
        self.write(self.proposed, self.value)

    def tearDown(self):
        for change in reversed(self.patches):
            change.stop()
        self.temp.cleanup()

    @staticmethod
    def write(target, value, mode=0o600):
        target.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        target.write_text(json.dumps(value))
        target.chmod(mode)

    def files(self):
        return {str(p.relative_to(self.base)): (p.read_bytes(), stat.S_IMODE(p.stat().st_mode), p.stat().st_uid, p.stat().st_gid)
                for p in self.base.rglob('*') if p.is_file() and not p.is_symlink()}

    def coordinator(self):
        app = self.base / 'platform'
        for name in ['deployment/maintenance_coordinator.py', 'hosted-ui/maintenance/authorize.php', 'hosted-ui/lifecycle/worker.php']:
            target = app / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text('fixture source')
            target.chmod(0o644)
        for folder, mode in [('registry', 0o700), ('panels', 0o755), ('lifecycle', 0o700), ('manager', 0o700)]:
            (self.base / folder).mkdir(mode=mode)
        tenant = self.base / 'tenants/TEST/app'
        tenant.mkdir(parents=True, mode=0o755)
        gui = {'schema': 1, 'role': 'gui', 'root': str(tenant), 'state': str(self.base / 'gui-state'),
               'catalog': str(self.base / 'catalog'), 'trust': str(self.trust), 'scope': 'tenant',
               'panel_id': 'TEST', 'main_instance': 'b' * 64, 'fpm_service': 'horus-ui-tenant-test',
               'health_url': 'https://panel.example/TEST/login'}
        self.gui_path = self.base / 'gui-config.json'
        self.write(self.gui_path, gui)
        self.lifecycle_path = self.base / 'lifecycle/config.json'
        lifecycle = {'registry': str(self.base / 'registry'), 'snapshots': str(self.base / 'panels'),
                     'app_root': str(app), 'state': str(self.base / 'lifecycle'), 'peer': '192.0.2.90'}
        self.write(self.lifecycle_path, lifecycle)
        self.manager_path = self.base / 'manager/config.json'
        self.write(self.manager_path, {key: lifecycle[key] for key in ['registry', 'snapshots', 'app_root']} |
                   {'lifecycle_state': lifecycle['state']})
        key = self.base / 'machine-key'
        subprocess.run(['/usr/bin/ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', str(key)], check=True, capture_output=True)
        pins = self.base / 'known-hosts'
        public = (self.base / 'machine-key.pub').read_text().strip()
        pins.write_text('192.0.2.44 ' + public + '\n192.0.2.45 ' + public + '\n')
        pins.chmod(0o644)
        value = {'schema': 1, 'state': str(self.base / 'state'), 'catalog': str(self.base / 'catalog'),
                 'trust': str(self.trust), 'snapshots': lifecycle['snapshots'], 'registry': lifecycle['registry'],
                 'app_root': str(app), 'lifecycle_config': str(self.lifecycle_path), 'manager_config': str(self.manager_path),
                 'php': shutil.which('php'), 'python': sys.executable,
                 'panels': {'TEST': {'main_instance': 'b' * 64, 'gui_config': str(self.gui_path),
                                     'main': {'host': '192.0.2.44', 'identity': str(key), 'known_hosts': str(pins)},
                                     'nodes': [{'id': 2, 'host': '192.0.2.45', 'identity': str(key), 'known_hosts': str(pins), 'node_instance': 'c' * 64}]}}}
        self.value = value
        self.write(self.proposed, value)
        return value

    def test_plan_is_read_only_even_when_state_catalog_and_output_are_missing(self):
        before = self.files()
        result = setup.enroll(self.proposed, self.output)
        self.assertFalse(result['applied'])
        self.assertFalse(result['services_restarted'])
        self.assertEqual(result['SQL_location'], 'MAIN')
        self.assertEqual(before, self.files())
        for name in ['state', 'catalog', 'etc']:
            self.assertFalse((self.base / name).exists())

    def test_plan_checks_schema_trust_and_kernel_without_mutating(self):
        for change in [{'schema': True}, {'role': 'unexpected'}, {'signing_private_key': '/root/no-secret-argument'}]:
            self.write(self.proposed, self.value | change)
            before = self.files()
            with self.assertRaises((ValueError, KeyError, runtime.MaintenanceError)):
                setup.enroll(self.proposed, self.output)
            self.assertEqual(before, self.files())
        self.write(self.proposed, self.value)
        (self.source / 'update_worker.py').write_text('def no_gate(): pass\n')
        before = self.files()
        with self.assertRaisesRegex(ValueError, 'signature gate'):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())

    def test_unsafe_paths_and_other_updater_state_are_refused_before_writes(self):
        unsafe = self.base / 'writable'
        unsafe.mkdir(mode=0o777)
        unsafe.chmod(0o777)
        for change in [{'state': str(unsafe / 'new-state')}, {'catalog': str(unsafe / 'new-catalog')},
                       {'state': str(self.base / '../escape')}, {'update_state': str(self.base / 'other-updater')}]:
            self.write(self.proposed, self.value | change)
            before = self.files()
            with self.assertRaises((ValueError, runtime.MaintenanceError)):
                setup.enroll(self.proposed, self.output, True)
            self.assertEqual(before, self.files())
        self.write(self.proposed, self.value)
        link = self.base / 'linked-output'
        link.symlink_to(self.source / 'signed_release.py')
        before = self.files()
        with self.assertRaises(ValueError):
            setup.enroll(self.proposed, link, True)
        self.assertEqual(before, self.files())

    def test_configuration_and_existing_enrollment_conflicts_are_preflight_errors(self):
        self.write(self.output, self.value | {'root': '/different/installation'})
        before = self.files()
        with self.assertRaisesRegex(ValueError, 'existing maintenance'):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())
        self.output.unlink()
        self.write(self.updates / 'signed-mode.json', {'schema': 1, 'config': '/different/configuration'})
        before = self.files()
        with self.assertRaisesRegex(ValueError, 'signed-mode'):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())

    def test_private_legacy_updater_state_is_refused_before_any_enrollment_writes(self):
        self.updates.chmod(0o700)
        for role in ['main', 'node']:
            value = self.value | {'role': role}
            if role == 'node':
                value['main_instance'] = 'b' * 64
            self.write(self.proposed, value)
            before = self.files()
            paths = set(self.base.rglob('*'))
            with self.assertRaisesRegex(ValueError, 'traversable by tenant PHP'):
                setup.enroll(self.proposed, self.output, True)
            self.assertEqual(before, self.files())
            self.assertEqual(paths, set(self.base.rglob('*')))
            self.assertEqual(stat.S_IMODE(self.updates.stat().st_mode), 0o700)
            self.assertFalse(self.output.exists())
            self.assertFalse((self.updates / 'signed-mode.json').exists())
            for name in ['state', 'catalog', 'etc']:
                self.assertFalse((self.base / name).exists())

    def test_main_enrollment_installs_matching_worker_and_permanent_gate_without_services(self):
        with patch.object(setup.subprocess, 'run', side_effect=AssertionError('Host enrollment must not execute a service or network process')):
            result = setup.enroll(self.proposed, self.output, True)
        self.assertTrue(result['applied'])
        self.assertFalse(result['services_restarted'])
        value = json.loads(self.output.read_text())
        self.assertEqual(value['update_state'], str(self.updates))
        self.assertEqual(json.loads((self.updates / 'signed-mode.json').read_text())['config'], str(self.output))
        for name, content in self.kernel.items():
            self.assertEqual((self.host / 'deployment' / name).read_bytes(), content)
        self.assertEqual((self.workers / 'worker.py').read_bytes(), self.kernel['update_worker.py'])
        self.assertEqual((self.workers / 'platforms.py').read_bytes(), self.kernel['platforms.py'])
        self.assertEqual(stat.S_IMODE(self.output.stat().st_mode), 0o600)
        self.assertEqual(stat.S_IMODE((self.base / 'state').stat().st_mode), 0o700)
        self.assertEqual(stat.S_IMODE(self.updates.stat().st_mode), 0o755)
        self.assertTrue((pathlib.Path(result['recovery']) / 'restore.json').is_file())
        # The same proposed file omits the default updater directory; retries
        # normalize it identically and do not require editing the proposal.
        self.assertTrue(setup.enroll(self.proposed, self.output, True)['applied'])
        self.assertEqual(stat.S_IMODE(self.updates.stat().st_mode), 0o755)

    def test_node_uses_node_lock_and_never_replaces_main_worker_directory(self):
        value = self.value | {'role': 'node', 'main_instance': 'b' * 64}
        self.write(self.host / 'installed.json', {'role': 'node', 'repository': signed.REPOSITORY, 'version': 'v0.1.0-lab.14'}, 0o644)
        self.write(self.proposed, value)
        result = setup.enroll(self.proposed, self.output, True)
        self.assertEqual(result['kind'], 'node')
        self.assertEqual(list(self.workers.iterdir()), [])
        self.assertTrue((self.updates / 'node-update.lock').exists())
        self.assertFalse((self.updates / 'worker.lock').exists())

    def node(self, *, pin=None, owner=0):
        value = self.value | {'role': 'node', 'main_instance': 'b' * 64}
        if pin is not None:
            value['baseline_version'] = pin
        installed = self.host / 'installed.json'
        self.write(installed, {'role': 'node', 'repository': signed.REPOSITORY, 'version': 'v0.1.0-lab.14'}, 0o644)
        os.chown(installed, owner, owner)
        self.write(self.proposed, value)
        return value, installed

    def test_app_owned_node_metadata_requires_an_independently_reviewed_baseline(self):
        value, installed = self.node(owner=65534)
        before = self.files()
        with self.assertRaises((ValueError, runtime.MaintenanceError)):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())
        self.assertFalse((self.base / 'state').exists())
        self.write(self.proposed, value | {'baseline_version': 'v0.1.0-lab.14'})
        setup.enroll(self.proposed, self.output, True)
        marker = self.updates / 'node-version.json'
        self.assertEqual(json.loads(marker.read_text()), {'version': 'v0.1.0-lab.14'})
        self.assertEqual(marker.stat().st_uid, 0)
        self.assertEqual(stat.S_IMODE(marker.stat().st_mode), 0o644)
        self.assertEqual(installed.stat().st_uid, 65534, 'Enrollment changed application metadata ownership')

    def test_node_baseline_refuses_invalid_version_role_repository_and_links(self):
        value, installed = self.node(pin='v0.1.0-lab.14', owner=65534)
        for patch_value in [{'version': 'v0.1.0-lab.15'}, {'role': 'main'}, {'repository': 'another/repository'}]:
            metadata = {'role': 'node', 'repository': signed.REPOSITORY, 'version': 'v0.1.0-lab.14'} | patch_value
            self.write(installed, metadata, 0o644)
            os.chown(installed, 65534, 65534)
            before = self.files()
            with self.assertRaises((ValueError, runtime.MaintenanceError)):
                setup.enroll(self.proposed, self.output, True)
            self.assertEqual(before, self.files())
        self.write(self.proposed, value | {'baseline_version': 'unreviewed'})
        with self.assertRaises((ValueError, runtime.MaintenanceError)):
            setup.enroll(self.proposed, self.output, True)
        self.write(self.proposed, value)
        installed.unlink()
        installed.symlink_to(self.trust)
        before = self.files()
        with self.assertRaises((ValueError, runtime.MaintenanceError, OSError)):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())

    def test_trusted_node_version_marker_wins_over_old_app_metadata_and_rejects_conflicting_pin(self):
        value, installed = self.node(owner=65534)
        self.write(self.updates / 'node-version.json', {'version': 'v0.1.0-lab.15'}, 0o644)
        before = self.files()
        setup.enroll(self.proposed, self.output)
        self.assertEqual(before, self.files())
        self.write(self.proposed, value | {'baseline_version': 'v0.1.0-lab.14'})
        before = self.files()
        with self.assertRaisesRegex(ValueError, 'conflicts'):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())

    def test_unchanged_registered_node_config_keeps_historical_pin_after_a_verified_update(self):
        self.node(pin='v0.1.0-lab.14', owner=65534)
        setup.enroll(self.proposed, self.output, True)
        marker = self.updates / 'node-version.json'
        self.write(marker, {'version': 'v0.1.0-lab.15'}, 0o644)
        before = marker.read_bytes(), marker.stat().st_mtime_ns, marker.stat().st_mode
        setup.enroll(self.proposed, self.output, True)
        self.assertEqual((marker.read_bytes(), marker.stat().st_mtime_ns, marker.stat().st_mode), before)
        enrolled = json.loads(self.output.read_text())
        self.assertEqual(enrolled['baseline_version'], 'v0.1.0-lab.14')
        backend = runtime.SystemBackend(runtime.configuration(enrolled))
        self.assertEqual(backend.current_version(), 'v0.1.0-lab.15')

    def test_existing_but_unregistered_config_does_not_override_a_conflicting_trusted_node_version(self):
        value, _ = self.node(pin='v0.1.0-lab.14', owner=65534)
        self.write(self.output, value)
        self.write(self.updates / 'node-version.json', {'version': 'v0.1.0-lab.15'}, 0o644)
        before = self.files()
        with self.assertRaisesRegex(ValueError, 'conflicts'):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())

    def test_failed_node_enrollment_removes_new_version_marker_and_preserves_reviewed_metadata(self):
        self.node(pin='v0.1.0-lab.14', owner=65534)
        before = self.files()
        real_atomic = setup.atomic
        def fail(target, content, mode=0o600):
            if pathlib.Path(target).name == 'receipt.json':
                raise OSError('Injected node receipt failure')
            real_atomic(target, content, mode)
        with patch.object(setup, 'atomic', side_effect=fail):
            with self.assertRaises(OSError):
                setup.enroll(self.proposed, self.output, True)
        after = self.files()
        for name, record in before.items():
            self.assertEqual(after[name], record, name)
        self.assertFalse((self.updates / 'node-version.json').exists())
        self.assertFalse((self.updates / 'signed-mode.json').exists())

    def test_existing_proposal_can_be_enrolled_in_place_with_documented_defaults(self):
        before = self.proposed.read_bytes()
        report = setup.enroll(self.proposed, self.proposed)
        self.assertFalse(report['applied'])
        self.assertEqual(self.proposed.read_bytes(), before)
        setup.enroll(self.proposed, self.proposed, True)
        self.assertEqual(json.loads(self.proposed.read_text())['update_state'], str(self.updates))

    def test_busy_updater_lock_prevents_kernel_replacement(self):
        lock = self.updates / 'worker.lock'
        with lock.open('a') as handle:
            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            old = (self.host / 'deployment/update_worker.py').read_bytes()
            with self.assertRaisesRegex(ValueError, 'busy'):
                setup.enroll(self.proposed, self.output, True)
            self.assertEqual((self.host / 'deployment/update_worker.py').read_bytes(), old)
            self.assertFalse(self.output.exists())
            self.assertFalse((self.updates / 'signed-mode.json').exists())

    def test_midwrite_failure_restores_old_bytes_modes_owners_and_removes_new_marker(self):
        self.write(self.output, self.value | {'update_state': str(self.updates)})
        original = self.files()
        real_atomic, count = setup.atomic, 0
        def fail(target, content, mode=0o600):
            nonlocal count
            count += 1
            real_atomic(target, content, mode)
            if count == 4:
                raise OSError('Injected enrollment disk failure after replacement')
        with patch.object(setup, 'atomic', side_effect=fail):
            with self.assertRaisesRegex(OSError, 'Injected enrollment'):
                setup.enroll(self.proposed, self.output, True)
        after = self.files()
        for name, record in original.items():
            self.assertEqual(after[name], record, name)
        self.assertFalse((self.updates / 'signed-mode.json').exists())
        failures = list((self.base / 'state').glob('enrollment-*/failed.json'))
        self.assertEqual(len(failures), 1)
        self.assertTrue(json.loads(failures[0].read_text())['configuration_restored'])

    def test_failure_after_marker_and_configuration_also_restores_every_system_file(self):
        original = self.files()
        real_atomic = setup.atomic
        def fail(target, content, mode=0o600):
            if pathlib.Path(target).name == 'receipt.json':
                raise OSError('Injected final receipt failure')
            real_atomic(target, content, mode)
        with patch.object(setup, 'atomic', side_effect=fail):
            with self.assertRaises(OSError):
                setup.enroll(self.proposed, self.output, True)
        after = self.files()
        for name, record in original.items():
            self.assertEqual(after[name], record, name)
        self.assertFalse(self.output.exists())
        self.assertFalse((self.updates / 'signed-mode.json').exists())
        self.assertEqual(list(self.workers.iterdir()), [])

    def test_source_kernel_is_cached_before_any_destination_changes(self):
        self.host = self.source.parent
        (self.host / 'deployment').mkdir(mode=0o755)
        # Source==destination is a supported installed-operator invocation.
        for name, content in self.kernel.items():
            (self.host / 'deployment' / name).write_bytes(content)
        with patch.object(setup, '__file__', str(self.host / 'deployment/setup_maintenance.py')):
            self.write(self.proposed, self.value | {'root': str(self.host)})
            real_atomic = setup.atomic
            def poison(target, content, mode=0o600):
                real_atomic(target, content, mode)
                if pathlib.Path(target) == self.workers / 'update_worker.py':
                    (self.host / 'deployment/signed_release.py').write_bytes(b'not the cached source')
            with patch.object(setup, 'atomic', side_effect=poison):
                setup.enroll(self.proposed, self.output, True)
        self.assertEqual((self.workers / 'signed_release.py').read_bytes(), self.kernel['signed_release.py'])

    def test_coordinator_plan_and_apply_validate_pins_and_wire_only_matching_stores(self):
        self.coordinator()
        before = self.files()
        report = setup.enroll(self.proposed, self.output)
        self.assertEqual(report['kind'], 'coordinator')
        self.assertEqual(before, self.files())
        result = setup.enroll(self.proposed, self.output, True)
        self.assertTrue(result['applied'])
        self.assertEqual(json.loads(self.lifecycle_path.read_text())['maintenance_config'], str(self.output))
        ledger = json.loads((self.base / 'lifecycle/maintenance-state.json').read_text())
        self.assertEqual(ledger, {'state': self.value['state'], 'config': str(self.output)})
        enrolled = json.loads(self.output.read_text())
        self.assertEqual(enrolled['python'], str(pathlib.Path(sys.executable).resolve()))
        self.assertFalse((self.base / 'gui-state').exists(), 'Coordinator enrollment created or changed a tenant runtime state')

    def test_coordinator_rejects_other_tenant_gui_and_mismatched_manager_before_writes(self):
        self.coordinator()
        manager = json.loads(self.manager_path.read_text())
        self.write(self.manager_path, manager | {'registry': str(self.base / 'wrong-registry')})
        before = self.files()
        with self.assertRaisesRegex(ValueError, 'Manager'):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())
        self.write(self.manager_path, manager)
        gui = json.loads(self.gui_path.read_text())
        self.write(self.gui_path, gui | {'main_instance': 'd' * 64})
        before = self.files()
        with self.assertRaisesRegex(ValueError, 'another tenant'):
            setup.enroll(self.proposed, self.output, True)
        self.assertEqual(before, self.files())

    def test_coordinator_rejects_missing_pin_duplicate_host_and_lifecycle_conflict(self):
        self.coordinator()
        original = copy.deepcopy(self.value)
        for changed in [
            lambda v: v['panels']['TEST']['main'].update(host='192.0.2.99'),
            lambda v: v['panels']['TEST']['nodes'][0].update(host='192.0.2.44'),
            lambda v: v.update(lifecycle_config=str(self.base / 'missing-lifecycle.json')),
        ]:
            value = copy.deepcopy(original)
            changed(value)
            self.write(self.proposed, value)
            before = self.files()
            with self.assertRaises((ValueError, runtime.MaintenanceError)):
                setup.enroll(self.proposed, self.output, True)
            self.assertEqual(before, self.files())

    def test_gui_scope_service_and_https_health_are_checked_in_a_read_only_plan(self):
        self.coordinator()
        value = json.loads(self.gui_path.read_text())
        for change in [{'scope': 'shared'}, {'fpm_service': 'horus-ui-fpm'},
                       {'health_url': 'http://panel.example/TEST/login'}, {'health_url': 'https://panel.example/OTHER/login'}]:
            self.write(self.proposed, value | change)
            before = self.files()
            with self.assertRaises((ValueError, runtime.MaintenanceError)):
                setup.enroll(self.proposed, self.output, True)
            self.assertEqual(before, self.files())

    def test_coordinator_failure_rolls_back_lifecycle_ledger_and_configuration(self):
        self.coordinator()
        original = self.files()
        real_atomic = setup.atomic
        def fail(target, content, mode=0o600):
            real_atomic(target, content, mode)
            if pathlib.Path(target).name == 'maintenance-state.json':
                raise OSError('Injected lifecycle handoff failure')
        with patch.object(setup, 'atomic', side_effect=fail):
            with self.assertRaises(OSError):
                setup.enroll(self.proposed, self.output, True)
        after = self.files()
        for name, record in original.items():
            self.assertEqual(after[name], record, name)
        self.assertFalse(self.output.exists())
        self.assertFalse((self.base / 'lifecycle/maintenance-state.json').exists())


if __name__ == '__main__':
    unittest.main()
