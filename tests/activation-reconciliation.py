"""Execute the actual fixed read-only probe against isolated files and a fake systemctl."""
import hashlib
import json
import os
import pathlib
import shlex
import subprocess
import tempfile
import unittest


PROJECT = pathlib.Path(__file__).resolve().parents[1]
HELPER = PROJECT / 'panel/src/Domain/Assistant/ActivationReconciliation.php'


@unittest.skipUnless(hasattr(os, 'geteuid') and os.geteuid() == 0, 'SSH probe is root-only; run this isolated fixture as root')
class ReconciliationProbe(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='activation-readonly-probe-')
        self.directory = pathlib.Path(self.temporary.name)
        self.root = self.directory / 'target'
        self.root.mkdir(mode=0o700)
        state = self.root / 'state'
        state.mkdir(mode=0o700)
        self.machine = self.directory / 'machine-id'
        self.machine.write_text('e' * 32)
        self.bin = self.directory / 'bin'
        self.bin.mkdir()
        self.service('loaded', 'active')
        digests = {}
        for name in ('activation_agent.py', 'activation_config.py', 'install_activation.py', 'build_activation_package.py'):
            file = self.root / name
            file.write_text('# public code fixture\n')
            file.chmod(0o644)
            digests[name] = hashlib.sha256(file.read_bytes()).hexdigest()
        digest = hashlib.sha256(json.dumps(digests, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
        self.private(self.root / 'installation-owner.json', dict(managed_by='horus-activation-installer-v1', node_id=1, main_origin='https://main.example.test', machine_id='e' * 32, code_sha256=digest))
        self.private(state / 'config.json', dict(node_id=1, config_version=2, revision='a' * 64, https_ports=[8444]))
        self.private(state / 'enrollment.json', dict(key='NEVER_READ_OR_RETURN_ENROLLMENT'))
        (state / 'tls').mkdir(mode=0o700)
        self.private(state / 'tls/server.key', dict(key='NEVER_READ_OR_RETURN_PRIVATE_TLS_KEY'))
        (state / 'tls/server.crt').write_text('PUBLIC_CERTIFICATE_FIXTURE')
        command = json.loads(subprocess.check_output(['php', '-r', 'require $argv[1]; echo json_encode(\\XcVm\\Domain\\Assistant\\ActivationReconciliation::command());', str(HELPER)], text=True))
        arguments = shlex.split(command)
        self.source = arguments[arguments.index('-c') + 1]
        # Only the two absolute filesystem roots are substituted. The whole
        # security/status algorithm is executed from the shipped PHP literal.
        self.source = self.source.replace("pathlib.Path('/opt/horus_activation')", 'pathlib.Path(sys.argv[1])').replace("pathlib.Path('/etc/machine-id')", 'pathlib.Path(sys.argv[2])')

    def tearDown(self):
        self.temporary.cleanup()

    def private(self, path, value):
        path.write_text(json.dumps(value))
        path.chmod(0o600)

    def service(self, load, active):
        script = self.bin / 'systemctl'
        script.write_text('#!/bin/sh\nprintf "LoadState=' + load + '\\nActiveState=' + active + '\\n"\n')
        script.chmod(0o700)

    def execute(self):
        before = {str(p): (hashlib.sha256(p.read_bytes()).hexdigest(), p.stat().st_mtime_ns) for p in self.root.rglob('*') if p.is_file()}
        wrapper = "import sys,json\nopened=[]\ndef audit(event,args):\n if event=='open' and isinstance(args[0],str): opened.append(args[0])\nsys.addaudithook(audit)\ntry:\n exec(" + repr(self.source) + ")\nfinally:\n print(json.dumps(opened),file=sys.stderr)\n"
        result = subprocess.run(['python3', '-c', wrapper, str(self.root), str(self.machine)], env=dict(os.environ, PATH=str(self.bin) + os.pathsep + os.environ.get('PATH', '')), capture_output=True, text=True, check=True)
        answer = json.loads(result.stdout)
        reads = json.loads(result.stderr.splitlines()[-1])
        self.assertFalse(any(p.endswith('/enrollment.json') or p.endswith('/server.key') for p in reads), reads)
        self.assertNotIn('NEVER_READ_OR_RETURN', result.stdout)
        after = {str(p): (hashlib.sha256(p.read_bytes()).hexdigest(), p.stat().st_mtime_ns) for p in self.root.rglob('*') if p.is_file()}
        self.assertEqual(before, after, 'read-only inspection changed target files')
        return answer

    def test_owned_installation_metadata(self):
        answer = self.execute()
        self.assertTrue(answer['safe_to_close'])
        self.assertEqual(answer['install_state'], 'owned')
        self.assertEqual(answer['configured_revision'], 'a' * 64)
        self.assertEqual(answer['listeners'], [8444])
        self.assertEqual(answer['http_listeners'], [])
        self.assertEqual(answer['https_listeners'], [8444])
        self.assertEqual(answer['public_certificate_sha256'], hashlib.sha256(b'PUBLIC_CERTIFICATE_FIXTURE').hexdigest())

    def test_http_only_installation_needs_no_certificate_evidence(self):
        self.private(self.root / 'state/config.json', dict(node_id=1, config_version=2, revision='a' * 64, http_ports=[8081], https_ports=[]))
        (self.root / 'state/tls/server.crt').unlink()
        answer = self.execute()
        self.assertTrue(answer['safe_to_close'])
        self.assertEqual(answer['listeners'], [8081])
        self.assertEqual(answer['http_listeners'], [8081])
        self.assertEqual(answer['https_listeners'], [])
        self.assertNotIn('public_certificate_sha256', answer)

    def test_mixed_protocols_preserve_separate_listener_evidence(self):
        self.private(self.root / 'state/config.json', dict(node_id=1, config_version=2, revision='a' * 64, http_ports=[8081], https_ports=[8444]))
        answer = self.execute()
        self.assertTrue(answer['safe_to_close'])
        self.assertEqual(answer['listeners'], [8081, 8444])
        self.assertEqual(answer['http_listeners'], [8081])
        self.assertEqual(answer['https_listeners'], [8444])

    def test_conflicting_or_excessive_listener_evidence_is_refused(self):
        for http_ports, https_ports in [([8081], [8081]), (list(range(8081, 8089)), [8444])]:
            with self.subTest(http_ports=http_ports, https_ports=https_ports):
                self.private(self.root / 'state/config.json', dict(node_id=1, config_version=2, revision='a' * 64, http_ports=http_ports, https_ports=https_ports))
                answer = self.execute()
                self.assertFalse(answer['safe_to_close'])
                self.assertEqual(answer['error'], 'INVALID_STATUS_PORTS')

    def test_modified_public_code_refused(self):
        (self.root / 'activation_agent.py').write_text('modified after install')
        answer = self.execute()
        self.assertFalse(answer['safe_to_close'])
        self.assertEqual(answer['error'], 'INSTALLED_CODE_MISMATCH')

    def test_writable_public_code_refused(self):
        (self.root / 'activation_agent.py').chmod(0o666)
        self.assertFalse(self.execute()['safe_to_close'])

    def test_unknown_service_not_acknowledged(self):
        self.service('loaded', 'mystery')
        self.assertFalse(self.execute()['safe_to_close'])

    def test_symlink_state_refused(self):
        (self.root / 'state').rename(self.root / 'original-state')
        (self.root / 'state').symlink_to(self.root / 'original-state', target_is_directory=True)
        self.assertFalse(self.execute()['safe_to_close'])

    def test_absent_installation_and_unit_can_be_reviewed(self):
        self.root.rename(self.directory / 'old-owned-fixture')
        self.service('not-found', 'inactive')
        answer = self.execute()
        self.assertEqual(answer['install_state'], 'absent')
        self.assertTrue(answer['safe_to_close'])


if __name__ == '__main__':
    unittest.main(verbosity=2)
