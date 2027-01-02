"""Isolated activation transport/runtime/installer tests. Only temporary fixtures are changed."""
import base64
import copy
import fcntl
import hashlib
import hmac
import http.client
import http.server
import io
import json
import os
import pathlib
import secrets
import shutil
import socket
import ssl
import subprocess
import tarfile
import tempfile
import threading
import time
import unittest
from unittest import mock

from activation_agent import Configuration, PURPOSE, RateLimit, Relay, Transport
from activation_config import MAX_ENVELOPE, MAX_RESPONSE, authority, fingerprint, validate, validate_installation
from build_activation_package import build
from install_activation import Installer, SERVICE, run_command, system_unit

REAL_TIME = time.time


def free_port():
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        return probe.getsockname()[1]


def config(port, certificate, key):
    return dict(schema=1, node_id=17, generation=3, revision='a' * 64, config_version=1,
        enabled=True, install_mode='existing', target_role='node', listen_host='127.0.0.1',
        http_ports=[], https_ports=[port], tls=dict(mode='provided', cert_file=str(certificate), key_file=str(key)),
        routes=[dict(route_id='b' * 24, host='activation.test', port=port, path='/native/rest', protocol='https',
                     revision='a' * 64, request_body_limit=16384)],
        limits=dict(max_concurrency=2, requests_per_second=100, burst=200, timeout_seconds=2))


class Main(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args): pass

    def do_POST(self):
        owner = self.server.owner
        raw = self.rfile.read(int(self.headers['Content-Length']))
        owner.requests.append((dict(self.headers), json.loads(raw)))
        header = self.headers.get('X-Horus-Activation-Auth', '').split('.')
        if len(header) != 3: return self.send_empty(403)
        stamp, nonce, mac = header
        expected = hmac.new(owner.key, (f'xcvm proxy req v1|17|{stamp}|{nonce}|' + hashlib.sha256(raw).hexdigest()).encode(), hashlib.sha256).hexdigest()
        if self.path != '/horus-activation/v1/relay' or self.headers.get('X-Horus-Activation-Node') != '17' or not hmac.compare_digest(mac, expected):
            return self.send_empty(403)
        if abs(int(stamp) - int(REAL_TIME() * 1000)) > 90000 or nonce in owner.nonces:
            return self.send_empty(409)
        owner.nonces.add(nonce)
        body = json.loads(raw)
        if owner.mode == 'unavailable': return self.send_empty(503)
        if owner.mode == 'redirect':
            self.send_response(302)
            self.send_header('Location', owner.enrollment['main_url'] + '/forbidden')
            self.send_header('Content-Length', '0')
            self.end_headers()
            return
        if owner.mode == 'oversized_envelope':
            self.send_response(200)
            self.send_header('Content-Length', str(MAX_ENVELOPE + 1))
            self.end_headers()
            return
        result = dict(schema=1, purpose=PURPOSE, operation=body['operation'])
        if body['operation'] == 'sync': result['config'] = owner.wire
        elif body['operation'] == 'relay':
            binary = owner.binary
            result.update(status=200 if body['revision'] == owner.wire['revision'] and owner.wire['enabled'] else 403,
                          content_type='application/octet-stream', headers={'Cache-Control': 'no-store'},
                          body_base64=base64.b64encode(binary).decode())
        payload = json.dumps(result, separators=(',', ':'))
        answer_mac = hmac.new(owner.key, (f'xcvm proxy resp v1|17|{nonce}|' + payload).encode(), hashlib.sha256).hexdigest()
        if owner.mode == 'tamper': answer_mac = '0' * 64
        envelope = json.dumps(dict(payload=payload, mac=answer_mac)).encode()
        if owner.mode == 'replay' and owner.previous: envelope = owner.previous
        else: owner.previous = envelope
        self.send_response(200)
        self.send_header('Content-Length', str(len(envelope)))
        self.end_headers()
        self.wfile.write(envelope)

    def send_empty(self, status):
        self.send_response(status)
        self.send_header('Content-Length', '0')
        self.end_headers()


class BaseFixtures(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.directory = tempfile.TemporaryDirectory(prefix='horus-activation-fixtures-')
        cls.base = pathlib.Path(cls.directory.name)
        cls.cert, cls.keyfile = cls.base / 'fixture.crt', cls.base / 'fixture.key'
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '3',
            '-subj', '/CN=activation.test', '-addext', 'subjectAltName=DNS:activation.test,IP:127.0.0.1',
            '-addext', 'basicConstraints=critical,CA:TRUE', '-keyout', str(cls.keyfile), '-out', str(cls.cert)],
            check=True, capture_output=True)
        cls.keyfile.chmod(0o600)

    @classmethod
    def tearDownClass(cls): cls.directory.cleanup()

    def setUp(self):
        self.work = tempfile.TemporaryDirectory(prefix='horus-activation-case-')
        self.root = pathlib.Path(self.work.name)
        self.wire = config(free_port(), self.cert, self.keyfile)
        self.edge_port = self.wire['https_ports'][0]
        self.key = bytes.fromhex('c' * 64)
        self.mode, self.previous, self.requests, self.nonces = '', None, [], set()
        self.binary = b'\x00\xffactivation-fixture'
        self.server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Main)
        self.server.owner = self
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(self.cert, self.keyfile)
        self.server.socket = context.wrap_socket(self.server.socket, server_side=True)
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()
        self.enrollment = dict(schema=1, node_id=17, generation=3, key=self.key.hex(),
            main_url='https://127.0.0.1:' + str(self.server.server_port), main_ca=self.cert.read_text())
        self.payload = dict(enrollment=self.enrollment, config=self.wire)
        self.relay = None

    def tearDown(self):
        if self.relay: self.relay.stop()
        self.server.shutdown()
        self.server.server_close()
        self.work.cleanup()

    def transport(self, enrollment=None): return Transport(enrollment or self.enrollment, timeout=2)

    def body(self, operation='sync'):
        return dict(schema=1, purpose=PURPOSE, operation=operation, node_id=17, generation=3, revision=self.wire['revision'])

    def start(self):
        for name, value in (('enrollment.json', self.enrollment), ('installation.json', self.wire), ('config.json', self.wire)):
            (self.root / name).write_text(json.dumps(value))
        self.relay = Relay(self.root)
        self.relay.start()
        self.relay.sync()

    def request(self, method='GET', path='/native/rest', host=None, body=None, headers=None, protocol='https', port=None):
        port = port or self.edge_port
        client = (http.client.HTTPSConnection('127.0.0.1', port,
            context=ssl.create_default_context(cafile=str(self.cert)), timeout=5) if protocol == 'https'
            else http.client.HTTPConnection('127.0.0.1', port, timeout=5))
        client.request(method, path, body=body, headers={'Host': host or 'activation.test:' + str(port), **(headers or {})})
        response = client.getresponse()
        result = response.status, response.read(), dict(response.getheaders())
        client.close()
        return result

class RuntimeTests(BaseFixtures):
    def test_verified_tls_signed_sync_and_ack(self):
        self.start()
        self.assertTrue(self.relay.configuration.report()['ready'])
        self.assertEqual([r[1]['operation'] for r in self.requests], ['sync', 'ack'])
        self.assertEqual(self.requests[-1][1]['config_version'], 1)
        untrusted = dict(self.enrollment, main_ca='')
        with self.assertRaises(Exception): self.transport(untrusted).send(self.body())

    def test_explicit_http_client_uses_actual_protocol_and_signed_https_to_main(self):
        self.wire.update(http_ports=[self.edge_port], https_ports=[])
        self.wire['routes'][0]['protocol'] = 'http'
        self.wire.pop('tls')
        self.start()
        status, body, _ = self.request('POST', body=b'{"code":"http-fixture"}', protocol='http',
            headers={'Content-Type': 'application/json', 'X-Forwarded-Proto': 'https',
                     'X-Horus-Public-Scheme': 'https', 'X-Forwarded-For': '192.0.2.9'})
        self.assertEqual((status, body), (200, self.binary))
        sent = self.requests[-1][1]
        self.assertEqual(sent['protocol'], 'http')
        self.assertEqual(sent['client_ip'], '127.0.0.1')
        self.assertEqual(base64.b64decode(sent['body_base64']), b'{"code":"http-fixture"}')
        self.assertIsInstance(self.server.socket, ssl.SSLSocket)
        self.assertIn('X-Horus-Activation-Auth', self.requests[-1][0])
        before = len(self.requests)
        wrong_route = copy.deepcopy(self.relay.configuration.snapshot())
        wrong_route['routes'][0]['protocol'] = 'https'
        with mock.patch.object(self.relay.configuration, 'snapshot', return_value=wrong_route):
            self.assertEqual(self.request(protocol='http')[0], 404)
        self.assertEqual(len(self.requests), before)
        bad_enrollment = dict(self.enrollment, main_url=self.enrollment['main_url'].replace('https://', 'http://'))
        with self.assertRaisesRegex(ValueError, 'MAIN_REQUIRES_HTTPS_ORIGIN'):
            self.transport(bad_enrollment)
        self.assertEqual(len(self.requests), before)

    def test_mixed_listeners_keep_scheme_and_certificate_hosts_separate(self):
        plain_port = free_port()
        self.wire['http_ports'] = [plain_port]
        self.wire['routes'].append(dict(self.wire['routes'][0], route_id='e' * 24,
            host='plain-only.test', port=plain_port, protocol='http'))
        self.start()
        self.assertEqual(self.request()[0], 200)
        self.assertEqual(self.requests[-1][1]['protocol'], 'https')
        self.assertEqual(self.request(protocol='http', port=plain_port,
            host='plain-only.test:' + str(plain_port))[0], 200)
        self.assertEqual(self.requests[-1][1]['protocol'], 'http')
        self.assertEqual(self.relay.configuration.certificate_hosts, {'activation.test'})
        before = len(self.requests)
        self.assertEqual(self.request(port=self.edge_port, host='plain-only.test:' + str(self.edge_port))[0], 404)
        self.assertEqual(len(self.requests), before)

    def test_legacy_missing_protocol_is_https_and_never_plaintext(self):
        self.wire['routes'][0].pop('protocol')
        validate(self.wire, self.enrollment)
        validate_installation(self.wire, self.wire)
        self.start()
        self.assertEqual(self.request()[0], 200)
        self.assertEqual(self.requests[-1][1]['protocol'], 'https')
        unsafe = copy.deepcopy(self.wire)
        unsafe.update(http_ports=[self.edge_port], https_ports=[])
        with self.assertRaisesRegex(ValueError, 'ROUTE_PROTOCOL_MISMATCH'):
            validate_installation(unsafe, unsafe)

    def test_tamper_replay_expired_and_redirect_never_retry(self):
        self.transport().send(self.body())
        for mode in ('tamper', 'replay', 'redirect', 'oversized_envelope'):
            before = len(self.requests)
            self.mode = mode
            with self.assertRaises(Exception): self.transport().send(self.body())
            self.assertEqual(len(self.requests), before + 1)
        self.mode = ''
        with mock.patch('activation_agent.time.time', return_value=1):
            with self.assertRaises(Exception): self.transport().send(self.body())

    def test_exact_authority_and_peer_ip_only(self):
        self.start()
        before = len(self.requests)
        for hostname, path in [('unknown.test', '/native/rest'), ('activation.test', '/wrong'),
                               ('activation.test:443', '/native/rest'), ('activation.test', '/native/rest/extra')]:
            self.assertEqual(self.request(host=hostname, path=path)[0], 404)
        self.assertEqual(len(self.requests), before)
        status, body, headers = self.request('POST', '/native/rest?code=fixture%2Bvalue', body=b'{"code":"fixture"}',
            headers={'Content-Type': 'application/json', 'User-Agent': 'fixture-device', 'X-Forwarded-For': '192.0.2.9'})
        self.assertEqual((status, body), (200, self.binary))
        sent = self.requests[-1][1]
        self.assertEqual(sent['client_ip'], '127.0.0.1')
        self.assertEqual(sent['query'], 'code=fixture%2Bvalue')
        self.assertEqual(sent['user_agent'], 'fixture-device')
        self.assertNotIn('Authorization', sent)
        self.assertNotIn('X-Forwarded-For', sent)
        self.assertEqual(headers['Cache-Control'], 'no-store')
        before = len(self.requests)
        for header in ('Authorization', 'X-Api-Key', 'Proxy-Authorization'):
            self.assertEqual(self.request(headers={header: 'management-intent'})[0], 403)
        self.assertEqual(len(self.requests), before)

    def test_request_limits_unknown_encoding_and_binary_response_caps(self):
        self.start()
        before = len(self.requests)
        self.assertEqual(self.request('POST', body=b'x' * 16385)[0], 413)
        self.assertEqual(self.request('POST', body=b'x', headers={'Content-Type': 'multipart/form-data'})[0], 415)
        self.assertEqual(len(self.requests), before)
        self.binary = b'\x00\xff' * (MAX_RESPONSE // 2)
        self.assertEqual(len(self.request()[1]), MAX_RESPONSE)
        self.binary += b'x'
        self.assertEqual(self.request()[0], 503)

    def test_no_offline_cache_scope_revoked_and_new_routes(self):
        self.start()
        self.assertEqual(self.request()[0], 200)
        self.mode = 'unavailable'
        before = len(self.requests)
        self.assertEqual(self.request()[0], 503)
        self.assertEqual(self.request()[0], 503)
        self.assertEqual(len(self.requests), before + 2)
        self.mode = ''
        self.wire = dict(self.wire, enabled=False, routes=[], revision='d' * 64, config_version=2, https_ports=[])
        self.relay.sync()
        self.assertEqual(self.request()[0], 404)
        self.assertTrue(self.relay.configuration.report()['ready'])
        self.assertFalse(self.relay.configuration.report()['enabled'])

    def test_atomic_last_good_rejects_stale_and_tampered_config(self):
        self.start()
        original = (self.root / 'config.json').read_bytes()
        bad = dict(self.wire, config_version=0)
        with self.assertRaises(ValueError): self.relay.configuration.apply(bad)
        collision = dict(self.wire, revision='e' * 64)
        with self.assertRaises(ValueError): self.relay.configuration.apply(collision)
        self.mode = 'tamper'
        with self.assertRaises(ValueError): self.relay.sync()
        self.assertEqual((self.root / 'config.json').read_bytes(), original)

    def test_route_changes_apply_without_root_and_stale_request_is_not_retried(self):
        self.start()
        self.wire = copy.deepcopy(self.wire)
        self.wire.update(revision='d' * 64, config_version=2)
        self.wire['routes'][0].update(path='/new/activation', revision='d' * 64, request_body_limit=32768)
        before = len(self.requests)
        self.assertEqual(self.request()[0], 403)
        self.assertEqual(len(self.requests), before + 1)
        self.relay.sync()
        self.assertEqual(self.request()[0], 404)
        self.assertEqual(self.request('POST', path='/new/activation', body=b'x' * 32768)[0], 200)

    def test_shared_worker_budget_bounds_idle_tls_connections(self):
        self.start()
        clients = [socket.create_connection(('127.0.0.1', self.edge_port), timeout=2) for _ in range(2)]
        try:
            deadline = time.monotonic() + 2
            while self.relay.slots._value and time.monotonic() < deadline: time.sleep(.01)
            self.assertEqual(self.relay.slots._value, 0)
            with socket.create_connection(('127.0.0.1', self.edge_port), timeout=2) as rejected:
                self.assertEqual(rejected.recv(1), b'')
        finally:
            for client in clients: client.close()

    def test_uncovered_new_host_is_rejected_with_last_good_failure_ack(self):
        self.start()
        self.wire = copy.deepcopy(self.wire)
        self.wire.update(revision='d' * 64, config_version=2)
        self.wire['routes'][0].update(host='uncovered.test', revision='d' * 64)
        with self.assertRaisesRegex(ValueError, 'TLS_CERTIFICATE_HOST_MISMATCH'): self.relay.sync()
        self.assertEqual(self.relay.configuration.snapshot()['revision'], 'a' * 64)
        report = self.requests[-1][1]['report']
        self.assertEqual(self.requests[-1][1]['operation'], 'ack')
        self.assertEqual(report['revision'], 'd' * 64)
        self.assertEqual(report['applied_revision'], 'a' * 64)
        self.assertFalse(report['ready'])
        self.assertEqual(report['error'], 'TLS_CERTIFICATE_HOST_MISMATCH')


class InstallerTests(BaseFixtures):
    def installer(self, command=None):
        self.commands = []
        def fake(arguments):
            self.commands.append(arguments)
            if command: return command(arguments)
            if arguments[1:2] == ['restart']:
                state = self.root / 'installed/state'
                wire = json.loads((state / 'config.json').read_text())
                (state / 'health.json').write_text(json.dumps(dict(applied_revision=wire['revision'], ready=True, checked_at=int(time.time()))))
        return Installer(self.root / 'installed', unit_dir=self.root / 'units', command=fake, machine='f' * 32,
                         markers=[], owner=(os.getuid(), os.getgid()), health_timeout=.3, trust_ca=self.cert)

    def test_inspect_is_read_only_pinned_install_idempotent_service_allowlist(self):
        installer = self.installer()
        first = installer.inspect(self.payload)
        self.assertFalse(installer.root.exists())
        self.assertFalse(installer.unit_dir.exists())
        self.assertEqual(self.commands, [])
        with self.assertRaisesRegex(ValueError, 'PINNED_PLAN_CHANGED'):
            installer.apply(self.payload, '0' * 64, 'f' * 32)
        with self.assertRaisesRegex(ValueError, 'PINNED_MACHINE_MISMATCH'):
            installer.apply(self.payload, first['plan_sha256'], '0' * 32)
        applied = installer.apply(self.payload, first['plan_sha256'], 'f' * 32)
        self.assertTrue(applied['health'])
        second = installer.inspect(self.payload)
        repeat = installer.apply(self.payload, second['plan_sha256'], 'f' * 32)
        self.assertEqual(repeat['state'], 'already_applied')
        self.assertEqual(sum(c == ['systemctl', 'restart', SERVICE] for c in self.commands), 1)
        for command in self.commands:
            self.assertEqual(command[0], 'systemctl')
            self.assertTrue(command[1] == 'daemon-reload' or command[-1] == SERVICE)
        self.assertNotIn(self.enrollment['key'], json.dumps(first))
        self.assertEqual((installer.root / 'state/enrollment.json').stat().st_mode & 0o777, 0o600)

    def test_port_conflict_existing_443_and_fresh_existing_host_refused(self):
        installer = self.installer()
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', self.wire['https_ports'][0])); listener.listen()
            result = installer.inspect(self.payload)
            self.assertFalse(result['ok'])
            self.assertTrue(result['conflicts'][0].startswith('LISTENER_PORT_IN_USE:'))
        unsafe = copy.deepcopy(self.payload)
        unsafe['config']['https_ports'] = [443]
        unsafe['config']['routes'][0]['port'] = 443
        with self.assertRaisesRegex(ValueError, 'DEDICATED_PORT'): installer.inspect(unsafe)
        fresh = copy.deepcopy(self.payload)
        fresh['config'].update(install_mode='fresh', target_role='activation')
        marker = self.root / 'existing-main'; marker.mkdir()
        installer.markers = [marker]
        self.assertFalse(installer.inspect(fresh)['ok'])

    def test_failed_install_rolls_back_owned_files_and_unit(self):
        installer = self.installer()
        plan = installer.inspect(self.payload)
        installer.apply(self.payload, plan['plan_sha256'], 'f' * 32)
        previous = (installer.root / 'state/config.json').read_bytes()
        unit = (installer.unit_dir / SERVICE).read_bytes()
        changed = copy.deepcopy(self.payload)
        changed['config'].update(config_version=2, revision='d' * 64)
        changed['config']['routes'][0]['revision'] = 'd' * 64
        def failure(arguments):
            if arguments == ['systemctl', 'restart', SERVICE]: raise RuntimeError('FIXTURE_START_FAILED')
        installer.command = failure
        plan = installer.inspect(changed)
        with self.assertRaises(RuntimeError): installer.apply(changed, plan['plan_sha256'], 'f' * 32)
        self.assertEqual((installer.root / 'state/config.json').read_bytes(), previous)
        self.assertEqual((installer.unit_dir / SERVICE).read_bytes(), unit)
        self.assertFalse(installer.root.with_name('.installed.rollback').exists())

    def test_stage_failure_never_removes_previous_install(self):
        installer = self.installer()
        plan = installer.inspect(self.payload)
        installer.apply(self.payload, plan['plan_sha256'], 'f' * 32)
        previous = (installer.root / 'state/config.json').read_bytes()
        changed = copy.deepcopy(self.payload)
        changed['config'].update(config_version=2, revision='d' * 64)
        changed['config']['routes'][0]['revision'] = 'd' * 64
        plan = installer.inspect(changed)
        with mock.patch('install_activation.shutil.copyfile', side_effect=RuntimeError('FIXTURE_COPY_FAILED')):
            with self.assertRaisesRegex(RuntimeError, 'FIXTURE_COPY_FAILED'):
                installer.apply(changed, plan['plan_sha256'], 'f' * 32)
        self.assertEqual((installer.root / 'state/config.json').read_bytes(), previous)

    def test_injection_collision_permission_and_command_rejection(self):
        installer = self.installer()
        for field, value in [('host', 'activation.test; bad'), ('path', '/ok\nexecute'), ('path', '/x/../admin'), ('path', '/admin/api')]:
            bad = copy.deepcopy(self.payload)
            bad['config']['routes'][0][field] = value
            with self.assertRaises(ValueError): installer.inspect(bad)
        collision = copy.deepcopy(self.payload)
        route = dict(collision['config']['routes'][0], route_id='e' * 24)
        collision['config']['routes'].append(route)
        with self.assertRaisesRegex(ValueError, 'COLLISION'): installer.inspect(collision)
        for command in (['systemctl', 'restart', 'horus.service'], ['sh', '-c', 'anything'], ['apt-get', 'install', 'mysql']):
            with self.assertRaisesRegex(ValueError, 'COMMAND_NOT_ALLOWED'): run_command(command)

    def test_main_direct_has_no_listener_or_service_changes(self):
        installer = self.installer()
        direct = copy.deepcopy(self.payload)
        direct['config'].update(target_role='main', https_ports=[443])
        direct['config']['routes'][0]['port'] = 443
        plan = installer.inspect(direct)
        answer = installer.apply(direct, plan['plan_sha256'], 'f' * 32)
        self.assertEqual(answer['state'], 'direct_main_no_sidecar')
        self.assertEqual(answer['impact'], [])
        self.assertEqual(self.commands, [])
        self.assertFalse(installer.root.exists())

    def test_local_tls_override_preserves_wire_and_auto_reuse_is_validated(self):
        installer = self.installer()
        payload = copy.deepcopy(self.payload)
        payload['config']['tls'] = dict(mode='provided', cert_file='/opt/horus_activation/tls/server.crt', key_file='/opt/horus_activation/tls/server.key')
        payload['tls'] = dict(mode='provided', cert_file=str(self.cert), key_file=str(self.keyfile))
        plan = installer.inspect(payload)
        installer.apply(payload, plan['plan_sha256'], 'f' * 32)
        saved = json.loads((installer.root / 'state/config.json').read_text())
        installation = json.loads((installer.root / 'state/installation.json').read_text())
        self.assertEqual(saved, payload['config'])
        self.assertEqual(installation['tls'], payload['config']['tls'])
        self.assertEqual(installation['tls_runtime']['key_file'], str(installer.root / 'state/tls/server.key'))
        installer.reuse_candidates = [(self.cert, self.keyfile)]
        payload.pop('tls')
        reused = installer.inspect(payload)
        self.assertEqual(reused['plan']['public_tls'], 'reused_existing_certificate')
        payload['config']['routes'][0]['host'] = 'uncovered.test'
        with self.assertRaisesRegex(ValueError, 'HOST_MISMATCH'): installer.inspect(payload)

    def test_mixed_installation_certificate_covers_only_https_hosts(self):
        installer = self.installer()
        payload = copy.deepcopy(self.payload)
        port = free_port()
        payload['config']['http_ports'] = [port]
        payload['config']['routes'].append(dict(payload['config']['routes'][0],
            route_id='e' * 24, protocol='http', host='plain-only.test', port=port))
        plan = installer.inspect(payload)
        self.assertTrue(plan['ok'])
        self.assertEqual(set(plan['plan']['listeners']), {port, self.edge_port})
        payload['config']['routes'][0]['host'] = 'uncovered-tls.test'
        with self.assertRaisesRegex(ValueError, 'HOST_MISMATCH'):
            installer.inspect(payload)

    def test_http_only_installer_runs_real_listener_and_tls_main_without_certificate(self):
        self.wire.update(http_ports=[self.edge_port], https_ports=[])
        self.wire['routes'][0]['protocol'] = 'http'
        self.wire.pop('tls')
        self.payload = dict(enrollment=self.enrollment, config=self.wire)
        installer = self.installer()
        def command(arguments):
            self.commands.append(arguments)
            if arguments == ['systemctl', 'restart', SERVICE]:
                self.relay = Relay(installer.root / 'state')
                self.relay.start()
                self.relay.sync()
        installer.command = command
        plan = installer.inspect(self.payload)
        self.assertEqual(plan['plan']['public_tls'], 'not_applicable')
        self.assertEqual(plan['plan']['certificate_file'], '')
        applied = installer.apply(self.payload, plan['plan_sha256'], 'f' * 32)
        self.assertTrue(applied['health'])
        self.assertFalse((installer.root / 'state/tls').exists())
        self.assertEqual(self.request(protocol='http')[:2], (200, self.binary))
        self.assertEqual(self.requests[-1][1]['protocol'], 'http')
        self.assertIsInstance(self.server.socket, ssl.SSLSocket)
        self.assertEqual(self.commands.count(['systemctl', 'restart', SERVICE]), 1)

    def test_port_budget_counts_both_protocols_and_existing_privileged_ports_are_refused(self):
        wire = copy.deepcopy(self.wire)
        wire['http_ports'] = list(range(21000, 21007))
        self.assertIs(validate_installation(wire, wire), wire)
        wire['http_ports'].append(21007)
        with self.assertRaisesRegex(ValueError, 'INVALID_LISTEN_PORTS'):
            validate_installation(wire, wire)
        wire['http_ports'] = [wire['https_ports'][0]]
        with self.assertRaisesRegex(ValueError, 'INVALID_LISTEN_PORTS'):
            validate_installation(wire, wire)
        wire.update(http_ports=[80], https_ports=[])
        wire['routes'][0].update(protocol='http', port=80)
        with self.assertRaisesRegex(ValueError, 'DEDICATED_PORT'):
            validate_installation(wire, wire)
        wire.update(install_mode='fresh', target_role='activation')
        self.assertIs(validate_installation(wire, wire), wire)

    def test_self_signed_cert_is_not_accepted_as_public_trust(self):
        installer = self.installer()
        installer.trust_ca = None
        with self.assertRaisesRegex(ValueError, 'UNTRUSTED_OR_HOST_MISMATCH'): installer.inspect(self.payload)
        disabled = copy.deepcopy(self.payload)
        disabled['config'].update(enabled=False, routes=[])
        with self.assertRaisesRegex(ValueError, 'UNTRUSTED_OR_HOST_MISMATCH'): installer.inspect(disabled)

    def test_disabled_install_uses_real_listener_sync_health_then_enables_without_reinstall(self):
        active_route = copy.deepcopy(self.wire['routes'][0])
        self.wire = dict(self.wire, enabled=False, routes=[])
        self.payload = dict(enrollment=self.enrollment, config=self.wire)
        installer = self.installer()
        def command(arguments):
            self.commands.append(arguments)
            if arguments == ['systemctl', 'restart', SERVICE]:
                self.relay = Relay(installer.root / 'state')
                self.relay.start()
                self.relay.sync()
        installer.command = command
        plan = installer.inspect(self.payload)
        result = installer.apply(self.payload, plan['plan_sha256'], 'f' * 32)
        self.assertTrue(result['health'])
        self.assertEqual(result['state'], 'applied')
        self.assertTrue((installer.root / 'installation-owner.json').is_file())
        self.assertEqual(installer.health(self.wire['revision'])['enabled'], False)
        self.assertEqual(self.request()[0], 404)
        self.assertEqual([r[1]['operation'] for r in self.requests], ['sync', 'ack'])
        self.assertTrue(self.requests[-1][1]['report']['ready'])
        self.assertFalse(self.requests[-1][1]['report']['enabled'])
        active_route['revision'] = 'd' * 64
        self.wire = dict(self.wire, enabled=True, routes=[active_route], revision='d' * 64, config_version=2)
        self.relay.sync()
        self.assertTrue(installer.health(self.wire['revision'])['enabled'])
        self.assertEqual(self.request()[:2], (200, self.binary))
        self.assertEqual(self.commands.count(['systemctl', 'restart', SERVICE]), 1)

    def test_concurrent_installation_is_rejected_before_any_service_change(self):
        installer = self.installer()
        plan = installer.inspect(self.payload)
        lock = self.root / '.installed.install.lock'
        with open(lock, 'w') as active:
            lock.chmod(0o600)
            fcntl.flock(active, fcntl.LOCK_EX | fcntl.LOCK_NB)
            with self.assertRaisesRegex(ValueError, 'ACTIVATION_INSTALL_BUSY'):
                installer.apply(self.payload, plan['plan_sha256'], 'f' * 32)
            self.assertEqual(self.commands, [])
            self.assertFalse(installer.root.exists())


class SmallTests(unittest.TestCase):
    def test_php_proxykey_frames_interoperate_with_dedicated_key(self):
        if not shutil.which('php'): self.skipTest('PHP CLI unavailable')
        php = pathlib.Path(__file__).resolve().parents[1] / 'panel/src/Domain/Server/ProxyKey.php'
        key, nonce, stamp, node = secrets.token_bytes(32), secrets.token_hex(16), int(time.time() * 1000), 17
        body = json.dumps(dict(schema=1, purpose=PURPOSE, operation='sync', node_id=node, generation=3), separators=(',', ':'))
        message = f'xcvm proxy req v1|{node}|{stamp}|{nonce}|' + hashlib.sha256(body.encode()).hexdigest()
        auth = f'{stamp}.{nonce}.' + hmac.new(key, message.encode(), hashlib.sha256).hexdigest()
        code = '''require $argv[1];$r=json_decode(stream_get_contents(STDIN),true);$k=hex2bin($r['key']);
        $v=\\XcVm\\Domain\\Server\\ProxyKey::verifyRequest($k,$r['node'],$r['auth'],$r['body'],$r['stamp']);
        echo json_encode(['verified'=>$v!==null,'answer'=>\\XcVm\\Domain\\Server\\ProxyKey::answer($k,$r['node'],$r['nonce'],['schema'=>1,'purpose'=>'activation-relay-v1','operation'=>'sync'])]);'''
        result = subprocess.run(['php', '-r', code, str(php)], input=json.dumps(dict(key=key.hex(), node=node, auth=auth,
            body=body, stamp=stamp, nonce=nonce)).encode(), capture_output=True, check=True, timeout=5)
        response = json.loads(result.stdout)
        self.assertTrue(response['verified'])
        answer = json.loads(response['answer'])
        expected = hmac.new(key, (f'xcvm proxy resp v1|{node}|{nonce}|' + answer['payload']).encode(), hashlib.sha256).hexdigest()
        self.assertTrue(hmac.compare_digest(answer['mac'], expected))

    def test_rate_state_and_authority_are_bounded(self):
        limiter = RateLimit(1, 1, maximum=2)
        self.assertTrue(limiter.allow('1'))
        self.assertFalse(limiter.allow('1'))
        self.assertTrue(limiter.allow('2'))
        self.assertFalse(limiter.allow('3'))
        self.assertEqual(len(limiter.peers), 2)
        self.assertEqual(authority('[::1]:8444', 443), ('::1', 8444))
        for value in ('host:443:1', 'a,b', 'host@other', 'host\n', 'example.test/evil'):
            with self.assertRaises(ValueError): authority(value, 443)

    def test_code_only_package_manifest_and_unprivileged_unit(self):
        raw = build()
        self.assertEqual(raw, build())
        with tarfile.open(fileobj=io.BytesIO(raw), mode='r:gz') as archive:
            self.assertEqual(set(archive.getnames()), {'activation_agent.py', 'activation_config.py', 'install_activation.py', 'build_activation_package.py', 'README.txt', 'manifest.json'})
            manifest = json.load(archive.extractfile('manifest.json'))
            for name, digest in manifest['files'].items():
                self.assertEqual(hashlib.sha256(archive.extractfile(name).read()).hexdigest(), digest)
            self.assertFalse(any(m.issym() or m.islnk() for m in archive.getmembers()))
        unit = system_unit('/opt/horus_activation')
        self.assertIn('User=horus-activation', unit)
        self.assertIn('ProtectSystem=strict', unit)
        for forbidden in ('php', 'mysql', 'ffmpeg', 'proxy-agent', 'horus.service'):
            self.assertNotIn(forbidden, unit.lower())


if __name__ == '__main__': unittest.main()
