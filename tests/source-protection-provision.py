"""Provisioning security/state-transition tests; entirely local synthetic keys."""
import contextlib
import hashlib
import importlib.util
import io
import json
import os
import pathlib
import pwd
import tempfile
import time
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location('source_protection_provision', ROOT / 'deployment/source_protection.py')
provision = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(provision)


class Provisioning(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='horus-key-test-')
        self.root = pathlib.Path(self.temporary.name)
        self.owner = (os.geteuid(), os.getegid())
        self.user = pwd.getpwuid(self.owner[0]).pw_name
        self.keys = provision.directory(str(self.root / 'keys'), create=True, owner=self.owner)
        self.audit = self.root / 'assignment-audit.json'
        self.audit.write_text(json.dumps({'schema': 'horus-source-audit-v1', 'server_id': 1,
            'generated_at': int(time.time()), 'source_protection_ready': True,
            'counts': {name: 0 for name in provision.AUDIT_COUNTS}}), encoding='utf-8')
        self.audit.chmod(0o600)
        self.engine = self.root / 'ffmpeg'
        self.probe = self.root / 'ffprobe'
        for path in [self.engine, self.probe]:
            path.write_text('#!/bin/sh\nprintf "Protocols:\\nInput:\\n  file\\n  horus\\nOutput:\\n  file\\n"\n', encoding='utf-8')
            path.chmod(0o700)

    def tearDown(self):
        self.temporary.cleanup()

    def cli(self, operation, *extra):
        output = io.StringIO()
        with contextlib.redirect_stdout(output):
            code = provision.main([operation, '--directory', str(self.keys), '--user', self.user, *extra])
        return code, json.loads(output.getvalue())

    def prepared(self):
        return provision.prepare(self.keys, self.owner)['key_id']

    def activation(self, key_id):
        return ['--key-id', key_id, '--ffmpeg', str(self.engine), '--ffprobe', str(self.probe),
                '--assignment-audit', str(self.audit), '--server-id', '1']

    def test_prepare_does_not_enable_or_print_material(self):
        code, result = self.cli('prepare')
        self.assertEqual(code, 0)
        key_id = result['key_id']
        data = (self.keys / (key_id + '.key')).read_bytes()
        self.assertEqual(len(data), 32)
        self.assertEqual(hashlib.sha256(data).hexdigest()[:16], key_id)
        self.assertEqual((self.keys / (key_id + '.key')).stat().st_mode & 0o777, 0o600)
        self.assertFalse((self.keys / 'active').exists())
        self.assertNotIn(data.hex(), json.dumps(result))

    def test_readiness_then_activate_deactivate_retains_old_keys(self):
        key_id = self.prepared()
        code, result = self.cli('check', *self.activation(key_id))
        self.assertEqual(code, 0)
        self.assertTrue(result['ready'])
        self.assertFalse((self.keys / 'active').exists())
        code, result = self.cli('activate', *self.activation(key_id))
        self.assertEqual(code, 0)
        self.assertTrue(result['enabled'])
        self.assertFalse(result['existing_producers_restarted'])
        self.assertEqual(self.cli('status')[1]['key_id'], key_id)
        code, result = self.cli('deactivate')
        self.assertEqual(code, 0)
        self.assertFalse(result['enabled'])
        self.assertTrue((self.keys / (key_id + '.key')).is_file())

    def test_rotation_preserves_old_key_and_changes_active_last(self):
        first = self.prepared()
        self.assertEqual(self.cli('activate', *self.activation(first))[0], 0)
        second = self.prepared()
        self.assertEqual(self.cli('status')[1]['key_id'], first)
        self.assertEqual(self.cli('activate', *self.activation(second))[0], 0)
        self.assertEqual(self.cli('status')[1]['key_id'], second)
        self.assertTrue((self.keys / (first + '.key')).exists())

    def test_missing_probe_capability_never_activates_or_changes_active(self):
        key_id = self.prepared()
        self.probe.write_text('#!/bin/sh\nprintf "Input:\\n  file\\nOutput:\\n  horus\\n"\n', encoding='utf-8')
        code, result = self.cli('activate', *self.activation(key_id))
        self.assertEqual(code, 1)
        self.assertEqual(result['reason'], 'Custom runtime does not support horus input')
        self.assertFalse((self.keys / 'active').exists())

    def test_unsafe_key_permissions_rejected(self):
        key_id = self.prepared()
        (self.keys / (key_id + '.key')).chmod(0o644)
        code, _ = self.cli('activate', *self.activation(key_id))
        self.assertEqual(code, 1)
        self.assertFalse((self.keys / 'active').exists())

    def test_symlink_key_and_ancestor_are_rejected(self):
        key_id = self.prepared()
        target = self.keys / (key_id + '.key')
        saved = self.root / 'saved-key'
        target.rename(saved)
        target.symlink_to(saved)
        self.assertEqual(self.cli('activate', *self.activation(key_id))[0], 1)
        linked = self.root / 'linked'
        linked.symlink_to(self.keys, target_is_directory=True)
        with self.assertRaises(provision.ProvisionError):
            provision.directory(str(linked / 'nested'), create=True, owner=self.owner)

    def test_active_symlink_not_replaced(self):
        key_id = self.prepared()
        outside = self.root / 'outside'
        outside.write_text('unchanged', encoding='utf-8')
        outside.chmod(0o600)
        (self.keys / 'active').symlink_to(outside)
        self.assertEqual(self.cli('activate', *self.activation(key_id))[0], 1)
        self.assertEqual(outside.read_text(encoding='utf-8'), 'unchanged')

    def test_import_is_owner_only_idempotent_and_never_enables(self):
        source = self.root / 'import-key'
        source.write_bytes(os.urandom(32))
        source.chmod(0o600)
        first = self.cli('install', '--key-file', str(source))
        second = self.cli('install', '--key-file', str(source))
        self.assertEqual(first, second)
        self.assertEqual(first[0], 0)
        self.assertFalse((self.keys / 'active').exists())
        source.chmod(0o644)
        self.assertEqual(self.cli('install', '--key-file', str(source))[0], 1)

    def test_wrong_id_and_short_key_are_rejected_without_secret_output(self):
        secret = os.urandom(31)
        source = self.root / 'bad-key'
        source.write_bytes(secret)
        source.chmod(0o600)
        code, result = self.cli('install', '--key-file', str(source))
        self.assertEqual(code, 1)
        self.assertNotIn(secret.hex(), json.dumps(result))
        self.assertEqual(self.cli('activate', *self.activation('../outside'))[0], 1)

    def test_directory_group_access_and_mutable_runtime_are_rejected(self):
        self.keys.chmod(0o750)
        self.assertEqual(self.cli('prepare')[0], 1)
        self.keys.chmod(0o700)
        key_id = self.prepared()
        self.engine.chmod(0o777)
        self.assertEqual(self.cli('activate', *self.activation(key_id))[0], 1)

    def test_direct_source_audit_never_activates_or_changes_original_mode(self):
        key_id = self.prepared()
        data = json.loads(self.audit.read_text(encoding='utf-8'))
        data['counts']['direct_redirect'] = 2
        self.audit.write_text(json.dumps(data), encoding='utf-8')
        self.assertEqual(self.cli('activate', *self.activation(key_id))[0], 1)
        self.assertFalse((self.keys / 'active').exists())
        self.assertTrue((self.keys / (key_id + '.key')).exists())

    def test_assignment_audit_is_required_and_bound_to_target(self):
        key_id = self.prepared()
        options = ['--key-id', key_id, '--ffmpeg', str(self.engine), '--ffprobe', str(self.probe)]
        self.assertEqual(self.cli('activate', *options)[0], 1)
        self.assertEqual(self.cli('activate', *options, '--assignment-audit', str(self.audit), '--server-id', '2')[0], 1)
        self.assertFalse((self.keys / 'active').exists())

    def test_stale_assignment_audit_cannot_activate(self):
        key_id = self.prepared()
        data = json.loads(self.audit.read_text(encoding='utf-8'))
        data['generated_at'] = int(time.time()) - 601
        self.audit.write_text(json.dumps(data), encoding='utf-8')
        code, result = self.cli('activate', *self.activation(key_id))
        self.assertEqual(code, 1)
        self.assertEqual(result['reason'], 'Assignment audit must be regenerated within ten minutes of activation')
        self.assertFalse((self.keys / 'active').exists())


if __name__ == '__main__':
    unittest.main()
