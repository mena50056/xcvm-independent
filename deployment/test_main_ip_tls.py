"""Isolated MAIN certificate validation, nginx changes, rollback and renewal policy."""
import os
import pathlib
import shutil
import socket
import subprocess
import tempfile
import unittest

from main_ip_tls import ACTIVATION_HTTP_INCLUDE, PublicMainIPTLS, challenge_config, certificate_config


class MainTLS(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory()
        cls.assets = pathlib.Path(cls.temp.name)
        for name, ip in [('good', '8.8.8.8'), ('other', '1.1.1.1')]:
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=fixture', '-addext', 'subjectAltName=IP:' + ip, '-keyout', str(cls.assets / (name + '.key')), '-out', str(cls.assets / (name + '.crt'))], check=True, capture_output=True)

    @classmethod
    def tearDownClass(cls):
        cls.temp.cleanup()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = pathlib.Path(self.tmp.name)
        self.config = self.root / 'nginx.conf'
        self.original = 'server {\nlisten 80;\nserver_name 8.8.8.8;\nreturn 308 https://$host$request_uri;\n}\nserver {\nlisten 443 ssl;\nssl_certificate ' + str(self.root / 'tls/server.crt') + ';\nssl_certificate_key ' + str(self.root / 'tls/server.key') + ';\nlocation / { return 200 "fixture"; }\n}\n'
        self.config.write_text(self.original)
        self.operation = PublicMainIPTLS(self.root, '8.8.8.8', self.config)
        self.operation.live.mkdir(parents=True)
        for source, destination in [('good.crt', 'cert.pem'), ('good.crt', 'chain.pem'), ('good.crt', 'fullchain.pem'), ('good.key', 'privkey.pem')]:
            shutil.copyfile(self.assets / source, self.operation.live / destination)
        self.operation.ca_path = self.root / 'ca'
        self.operation.ca_path.mkdir()
        shutil.copyfile(self.assets / 'good.crt', self.operation.ca_path / 'fixture.crt')
        subprocess.run(['openssl', 'rehash', str(self.operation.ca_path)], check=True, capture_output=True)
        self.calls = []
        original_run = self.operation.run
        def command(args, **kwargs):
            self.calls.append([str(v) for v in args])
            if str(args[0]) in ['nginx', 'systemctl']:
                return b''
            return original_run(args, **kwargs)
        self.operation.run = command

    def test_http_challenge_is_idempotent_and_other_paths_keep_https_redirect(self):
        changed = challenge_config(self.original, self.root, '8.8.8.8')
        self.assertEqual(challenge_config(changed, self.root, '8.8.8.8'), changed)
        self.assertIn('try_files $uri =404;', changed)
        self.assertIn('location / { return 308 https://$host$request_uri; }', changed)
        self.assertTrue(changed.endswith(self.original[self.original.index('server {', 8):]))

    def test_unrecognized_configuration_is_not_overwritten(self):
        with self.assertRaises(ValueError):
            challenge_config(self.original.replace('return 308', 'return 301'), self.root, '8.8.8.8')
        with self.assertRaises(ValueError):
            certificate_config(self.original.replace('/tls/server.crt', '/tls/custom.crt'), self.root, self.root / 'tls/public-ip' / ('a' * 64))

    def test_activation_gate_keeps_acme_and_repeated_prepare_unchanged(self):
        challenge = challenge_config(self.original, self.root, '8.8.8.8')
        gated = challenge.replace('location / { return 308 https://$host$request_uri; }', ACTIVATION_HTTP_INCLUDE)
        self.config.write_text(gated)
        for _ in range(2):
            self.operation.prepare()
            self.assertEqual(self.config.read_text(), gated)
        self.assertEqual(self.calls, [], 'idempotent prepare must not test/reload nginx or rerun certificate operations')
        self.assertIn('location ^~ /.well-known/acme-challenge/ {', gated)
        self.assertIn('root ' + str(self.operation.webroot) + ';', gated)
        self.assertIn('try_files $uri =404;', gated)

    def test_activation_gate_aliases_or_missing_acme_are_not_trusted(self):
        challenge = challenge_config(self.original, self.root, '8.8.8.8')
        gated = challenge.replace('location / { return 308 https://$host$request_uri; }', ACTIVATION_HTTP_INCLUDE)
        for changed in [gated.replace(ACTIVATION_HTTP_INCLUDE, ACTIVATION_HTTP_INCLUDE.replace('.conf', '-other.conf')),
                        gated.replace(ACTIVATION_HTTP_INCLUDE, 'include $activation_gate;'),
                        gated.replace('root ' + str(self.operation.webroot) + ';', 'root /some-other-webroot;')]:
            with self.subTest(configuration=changed), self.assertRaises(ValueError):
                challenge_config(changed, self.root, '8.8.8.8')

    def test_verified_certificate_deploy_keeps_activation_gate_and_acme_block(self):
        challenge = challenge_config(self.original, self.root, '8.8.8.8')
        gated = challenge.replace('location / { return 308 https://$host$request_uri; }', ACTIVATION_HTTP_INCLUDE)
        self.config.write_text(gated)
        http_before = gated.partition('server {\nlisten 443 ssl;')[0]
        self.operation.deploy()
        self.assertEqual(self.config.read_text().partition('server {\nlisten 443 ssl;')[0], http_before)
        verify = next(call for call in self.calls if call[:2] == ['openssl', 'verify'])
        self.assertIn('-verify_ip', verify)
        self.assertIn('8.8.8.8', verify)

    def test_deploy_keeps_enrollment_certificate_and_is_idempotent(self):
        (self.root / 'tls').mkdir()
        (self.root / 'tls/server.crt').write_text('existing enrollment anchor')
        (self.root / 'tls/server.key').write_text('existing private key')
        self.operation.deploy()
        self.assertEqual((self.root / 'tls/server.crt').read_text(), 'existing enrollment anchor')
        self.assertEqual((self.root / 'tls/server.key').read_text(), 'existing private key')
        self.assertIn('/tls/public-ip/', self.config.read_text())
        private = next((self.root / 'tls/public-ip').glob('*/privkey.pem'))
        self.assertEqual(private.stat().st_mode & 0o777, 0o600)
        reloads = self.calls.count(['systemctl', 'reload', 'nginx'])
        self.operation.deploy()
        self.assertEqual(self.calls.count(['systemctl', 'reload', 'nginx']), reloads)

    def test_wrong_ip_fails_before_nginx_or_files_change(self):
        self.operation.ip = '1.1.1.1'
        with self.assertRaises(subprocess.CalledProcessError):
            self.operation.deploy()
        self.assertEqual(self.config.read_text(), self.original)
        self.assertFalse(any(call[0] == 'nginx' for call in self.calls))

    def test_untrusted_chain_fails_before_activation(self):
        self.operation.ca_path = self.root / 'empty-ca'
        self.operation.ca_path.mkdir()
        with self.assertRaises(subprocess.CalledProcessError):
            self.operation.deploy()
        self.assertEqual(self.config.read_text(), self.original)

    def test_mismatched_key_fails_before_activation(self):
        shutil.copyfile(self.assets / 'other.key', self.operation.live / 'privkey.pem')
        with self.assertRaisesRegex(ValueError, 'KEY_MISMATCH'):
            self.operation.deploy()
        self.assertEqual(self.config.read_text(), self.original)

    def test_nginx_failure_restores_previous_configuration(self):
        original_run = self.operation.run
        failed = False
        def command(args, **kwargs):
            nonlocal failed
            if args == ['systemctl', 'reload', 'nginx'] and not failed:
                failed = True
                raise RuntimeError('fixture reload failure')
            return original_run(args, **kwargs)
        self.operation.run = command
        with self.assertRaisesRegex(RuntimeError, 'reload failure'):
            self.operation.deploy()
        self.assertEqual(self.config.read_text(), self.original)

    def test_renewal_runs_four_hourly_and_requires_short_profile(self):
        service, timer = self.operation.renewal_units()
        self.assertIn('renew --config-dir', service)
        self.assertIn('00,04,08,12,16,20', timer)
        self.assertIn('Persistent=true', timer)
        self.assertIn('RandomizedDelaySec=10m', timer)

    def test_actual_nginx_accepts_generated_challenge_and_certificate_paths(self):
        binary = os.environ.get('HORUS_TEST_NGINX') or shutil.which('nginx')
        if not binary:
            self.skipTest('nginx unavailable')
        self.operation.deploy()
        text = challenge_config(self.config.read_text(), self.root, '8.8.8.8')
        for original in ['listen 80;', 'listen 443 ssl;']:
            with socket.socket() as available:
                available.bind(('127.0.0.1', 0))
                port = available.getsockname()[1]
            text = text.replace(original, 'listen 127.0.0.1:' + str(port) + (' ssl;' if 'ssl' in original else ';'))
        outer = self.root / 'complete.conf'
        temporary_paths = ''.join(f'{name}_temp_path {self.root}/{name};\n' for name in ['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'])
        outer.write_text(f'pid {self.root}/nginx.pid;\nerror_log {self.root}/error.log;\nevents {{}}\nhttp {{ access_log off;\n' + temporary_paths + text + '\n}\n')
        result = subprocess.run([binary, '-p', str(self.root), '-t', '-c', str(outer)], capture_output=True)
        self.assertEqual(result.returncode, 0, result.stderr.decode())


if __name__ == '__main__':
    unittest.main()
