"""Exact HTTP activation nginx gate, using only disposable local configuration.

The integration fixture starts its own loopback nginx and echo backend. It never
reloads the host service or contacts an IPTV MAIN, customer, or external address.
"""
import copy
import http.client
import http.server
import json
import os
import pathlib
import shutil
import signal
import socket
import subprocess
import tempfile
import threading
import time
import unittest

from activation_http_nginx import ActivationHttpNginx, host as canonical_host
from setup_activation_http import setup, unit_files


class GateFixture(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='horus-activation-nginx-')
        self.addCleanup(self.temporary.cleanup)
        self.base = pathlib.Path(self.temporary.name)
        self.base.chmod(0o755)
        self.root = self.base / 'app'
        self.root.mkdir(mode=0o755)
        self.nginx = self.base / 'nginx'
        (self.nginx / 'sites-available').mkdir(parents=True)
        (self.nginx / 'conf.d').mkdir()
        self.port = 80
        self.calls = []
        self.write_installed()
        self.config = self.root / 'panel/src/config'
        self.registry = self.config / 'horus_activation/registry.json'
        self.registry.parent.mkdir(parents=True, mode=0o700)
        self.config.chmod(0o700)
        self.write_policy()
        self.site = self.nginx / 'sites-available/xcvm-independent'
        self.site.write_text(self.site_source(), encoding='utf-8')
        self.gate = self.make_gate()

    def write_installed(self, **overrides):
        value = dict(role='main', server_ip='127.0.0.1', http_port=self.port)
        value.update(overrides)
        (self.root / 'installed.json').write_text(json.dumps(value), encoding='utf-8')

    def route(self, path='/qa/activate', host='activation.test', **overrides):
        value = dict(host=host, port=self.port, path=path, protocol='http', enabled=True)
        value.update(overrides)
        return value

    def write_policy(self, routes=None, **node_fields):
        node = dict(target_role='main', server_ip='127.0.0.1', routes=routes if routes is not None else [self.route()], enabled=True)
        node.update(node_fields)
        self.policy_value = dict(schema=1, nodes={'main_fixture': node})
        self.save_policy()

    def save_policy(self):
        self.registry.write_text(json.dumps(self.policy_value), encoding='utf-8')
        self.registry.chmod(0o600)

    def site_source(self, code=308):
        return '''# Unrelated configuration and ACME remain unchanged.
server {
    listen PORT;
    server_name _;
    location ^~ /.well-known/acme-challenge/ { root WWW; }
    location / { return CODE https://$host$request_uri; }
}
'''.replace('PORT', str(self.port)).replace('CODE', str(code)).replace('WWW', str(self.base / 'www'))

    def runner(self, args):
        self.calls.append(list(args))
        return subprocess.CompletedProcess(args, 0)

    def make_gate(self, runner=None, backend_port=18080):
        return ActivationHttpNginx(self.root, self.nginx, runner or self.runner, backend_port=backend_port)

    def files(self):
        return {p: p.read_bytes() if p.exists() else None for p in [self.gate.map, self.gate.location, self.gate.site]}


class PolicyTests(GateFixture):
    def test_host_whitelist_accepts_domains_ipv4_and_bare_or_bracketed_ipv6(self):
        for value, expected in [('EDGE-1.Example.TEST.', 'edge-1.example.test'), ('192.0.2.10', '192.0.2.10'),
                                ('2001:db8::42', '2001:db8::42'), ('[2001:DB8::42]', '2001:db8::42'), ('::1', '::1')]:
            with self.subTest(value=value):
                self.assertEqual(canonical_host(value), expected)

    def test_host_whitelist_rejects_scoped_ipv6_controls_and_configuration_injection(self):
        for value in ['fe80::1%eth0', '[fe80::1%eth0]', 'fe80::1%25eth0', 'activation.test\r\nInjected: yes',
                      'activation.test\t', 'activation.test\x00', 'activation.test"; return 200;',
                      "activation.test'", '[::1]\"; include /tmp/owned;', 'activation.test\\other', 'éxample.test']:
            with self.subTest(value=value):
                with self.assertRaisesRegex(ValueError, 'INVALID_ACTIVATION_HOST'):
                    canonical_host(value)

    def test_only_explicit_http_main_tuples_are_sorted(self):
        legacy = self.route('/legacy', protocol='https'); legacy.pop('protocol')
        self.write_policy([self.route('/z', host='Z.TEST.'), legacy, self.route('/a', host='A.TEST'), self.route('/secure', protocol='https')], enabled=False, revision='ignored')
        self.policy_value['nodes']['edge'] = dict(target_role='activation', server_ip='192.0.2.5', routes=[self.route('/edge')])
        self.save_policy()
        self.assertEqual(self.gate.policy(), [('a.test', 80, '/a'), ('z.test', 80, '/z')])

    def test_disabled_routes_stay_mapped_to_fail_closed_in_application(self):
        self.write_policy([self.route(enabled=False)], enabled=False)
        self.assertEqual(self.gate.policy(), [('activation.test', 80, '/qa/activate')])

    def test_missing_registry_and_empty_registry_have_no_routes(self):
        self.registry.unlink()
        self.assertEqual(self.gate.policy(), [])
        self.policy_value = dict(schema=1, nodes=[]); self.save_policy()
        self.assertEqual(self.gate.policy(), [])

    def test_main_identity_and_actual_listener_port_are_required(self):
        for fields in [dict(server_ip='192.0.2.44'), dict(routes=[self.route(port=8081)]), dict(routes=[self.route(port=True)])]:
            with self.subTest(fields=fields):
                self.write_policy(**fields)
                with self.assertRaises(ValueError): self.gate.policy()

    def test_invalid_protocol_host_and_path_reject_entire_policy(self):
        for fields in [dict(protocol='both'), dict(host='bad; include x'), dict(host='a..test'), dict(path='/qa/../active'), dict(path='/qa//active'), dict(path='/qa/active?x=1')]:
            with self.subTest(fields=fields):
                self.write_policy([self.route(), self.route(**dict({'path':'/other'}, **fields))])
                with self.assertRaises(ValueError): self.gate.policy()

    def test_administration_media_and_internal_paths_cannot_be_added(self):
        for path in ['/horus_xc/login', '/horus-activation/v1/relay', '/horus-connect/rpc', '/cluster/status', '/play/token.ts', '/live/a/b/1.ts', '/movie/a/b/1.mkv', '/api/playlist', '/api/reseller', '/api/reseller/v1', '/get.php', '/player_api.php']:
            with self.subTest(path=path):
                self.write_policy([self.route(path)])
                with self.assertRaisesRegex(ValueError, 'RESERVED_ACTIVATION_PATH'): self.gate.policy()

    def test_builtin_client_activation_path_remains_configurable(self):
        self.write_policy([self.route('/api/active')])
        self.assertEqual(self.gate.policy(), [('activation.test', 80, '/api/active')])

    def test_duplicate_tuple_and_more_than_64_routes_rejected(self):
        for routes in [[self.route(), self.route()], [self.route('/qa/' + str(i)) for i in range(65)]]:
            self.write_policy(routes)
            with self.assertRaises(ValueError): self.gate.policy()

    def test_duplicate_main_and_duplicate_json_keys_are_rejected(self):
        self.policy_value['nodes']['second'] = copy.deepcopy(self.policy_value['nodes']['main_fixture']); self.save_policy()
        with self.assertRaisesRegex(ValueError, 'DUPLICATE_MAIN'): self.gate.policy()
        self.registry.write_text('{"schema":1,"schema":1,"nodes":{}}', encoding='utf-8')
        with self.assertRaisesRegex(ValueError, 'DUPLICATE_ACTIVATION_POLICY_KEY'): self.gate.policy()

    def test_registry_must_be_private_and_bounded(self):
        self.registry.chmod(0o644)
        with self.assertRaisesRegex(ValueError, 'PRIVATE_ACTIVATION_REGISTRY_REQUIRED'): self.gate.policy()
        self.registry.chmod(0o600)
        self.registry.write_bytes(b' ' * (4 * 1024 * 1024 + 1))
        with self.assertRaisesRegex(ValueError, 'PRIVATE_ACTIVATION_REGISTRY_REQUIRED'): self.gate.policy()

    def test_registry_owner_must_match_config_owner(self):
        if os.geteuid() != 0: self.skipTest('requires disposable fixture chown')
        os.chown(self.registry, 65534, 65534)
        with self.assertRaisesRegex(ValueError, 'PRIVATE_ACTIVATION_REGISTRY_REQUIRED'): self.gate.policy()

    def test_registry_symlink_and_dangling_symlink_are_rejected(self):
        real = self.registry.with_name('real.json'); self.registry.replace(real)
        for target in [real, real.with_name('missing.json')]:
            with self.subTest(dangling=not target.exists()):
                self.registry.symlink_to(target)
                try:
                    with self.assertRaisesRegex(ValueError, 'PRIVATE_ACTIVATION_REGISTRY_REQUIRED'): self.gate.policy()
                finally: self.registry.unlink()

    def test_wrong_role_and_invalid_installed_ports_are_rejected(self):
        for fields in [dict(role='load_balancer'), dict(http_port=0), dict(http_port=True), dict(http_port=65536)]:
            self.write_installed(**fields)
            with self.assertRaises(ValueError): self.make_gate()


class RenderAndApplyTests(GateFixture):
    def test_map_keys_exact_host_port_path_and_ipv6(self):
        rendered = self.gate.map_text([('activation.test', 80, '/api/active'), ('::1', 80, '/qa/activate')])
        self.assertIn('map "$host|$server_port|$uri"', rendered)
        self.assertIn('default 0;', rendered)
        self.assertIn(r'"~\\Aactivation\\.test\\|80\\|/api/active\\z" 1;', rendered)
        self.assertIn(r'"~\\A::1\\|80\\|/qa/activate\\z" 1;', rendered)
        self.assertIn(r'"~\\A\\[::1\\]\\|80\\|/qa/activate\\z" 1;', rendered)
        self.assertNotIn('map_hash_', rendered)

    def test_patch_preserves_acme_tls_server_and_existing_redirect_code(self):
        source = self.site_source(301) + '\nserver { listen 443 ssl; location / { return 404; } }\n'
        patched = self.gate.patch_site(source)
        self.assertIn('location ^~ /.well-known/acme-challenge/ { root', patched)
        self.assertIn('server { listen 443 ssl; location / { return 404; } }', patched)
        self.assertIn('include ' + str(self.gate.location) + ';', patched)
        self.assertEqual(self.gate.redirect_code, 301)
        self.assertEqual(self.gate.patch_site(patched), patched)

    def test_unknown_or_ambiguous_http_configuration_is_rejected(self):
        for source in [self.site_source().replace('return 308', 'return 302'), self.site_source() + self.site_source(), self.site_source().replace('listen 80;', 'listen 80 ssl;'), self.site_source().replace('location / { return', 'location /other { return')]:
            with self.subTest(source=source):
                with self.assertRaises(ValueError): self.gate.patch_site(source)

    def test_apply_is_idempotent_and_ignores_enabled_revision_and_scope(self):
        self.assertEqual(self.gate.apply(), dict(changed=True, entries=1))
        self.assertEqual(self.calls, [['nginx', '-t'], ['systemctl', 'reload', 'nginx']])
        self.calls.clear()
        node = self.policy_value['nodes']['main_fixture']
        node.update(enabled=False, revision='new', group_ids=[4], backend='native_rest')
        node['routes'][0].update(enabled=False, group_ids=[5], revision='another')
        self.save_policy()
        before = self.files()
        self.assertEqual(self.make_gate().apply(), dict(changed=False, entries=1))
        self.assertEqual(self.files(), before)
        self.assertEqual(self.calls, [])

    def test_only_normalized_tuple_changes_test_and_reload(self):
        self.gate.apply(); self.calls.clear()
        self.write_policy([self.route(), self.route('/qa/second')])
        self.assertEqual(self.gate.apply(), dict(changed=True, entries=2))
        self.assertEqual(len(self.calls), 2)
        self.calls.clear(); self.write_policy([])
        self.assertEqual(self.gate.apply(), dict(changed=True, entries=0))
        self.assertEqual(len(self.calls), 2)

    def test_failed_nginx_test_restores_existing_files_without_reload(self):
        self.gate.apply(); before = self.files(); self.calls.clear()
        self.write_policy([self.route('/qa/new')])
        def failing(args):
            self.calls.append(args)
            return subprocess.CompletedProcess(args, 1)
        with self.assertRaisesRegex(ValueError, 'NGINX_ACTIVATION_TEST_FAILED'): self.make_gate(failing).apply()
        self.assertEqual(self.files(), before)
        self.assertEqual(self.calls, [['nginx', '-t']])

    def test_first_install_failure_removes_new_files_and_restores_site(self):
        before = self.files()
        def failing(args): raise subprocess.CalledProcessError(1, args)
        with self.assertRaises(subprocess.CalledProcessError): self.make_gate(failing).apply()
        self.assertEqual(self.files(), before)

    def test_failed_reload_rolls_back_and_reloads_previous_configuration(self):
        self.gate.apply(); before = self.files(); self.calls.clear()
        self.write_policy([self.route('/qa/new')])
        def failing(args):
            self.calls.append(args)
            return subprocess.CompletedProcess(args, 1 if len(self.calls) == 2 else 0)
        with self.assertRaisesRegex(ValueError, 'NGINX_ACTIVATION_RELOAD_FAILED'): self.make_gate(failing).apply()
        self.assertEqual(self.files(), before)
        self.assertEqual(self.calls, [['nginx', '-t'], ['systemctl', 'reload', 'nginx'], ['nginx', '-t'], ['systemctl', 'reload', 'nginx']])

    def test_invalid_policy_never_changes_files_or_runs_nginx(self):
        before = self.files(); self.write_policy([self.route('/play/private.ts')])
        with self.assertRaises(ValueError): self.gate.apply()
        self.assertEqual(self.files(), before)
        self.assertEqual(self.calls, [])

    def test_symlink_configuration_target_rejected_before_any_changes(self):
        for target_name in ['map', 'location', 'site']:
            with self.subTest(target=target_name):
                self.gate.apply(); self.calls.clear()
                target = getattr(self.gate, target_name)
                real = target.with_name(target.name + '.real')
                target.replace(real); target.symlink_to(real)
                before = self.files(); self.write_policy([self.route('/qa/changed')])
                try:
                    with self.assertRaises(ValueError): self.gate.apply()
                    self.assertEqual(self.files(), before)
                    self.assertEqual(self.calls, [])
                finally:
                    target.unlink(); real.replace(target)
                    self.write_policy()


@unittest.skipUnless(os.geteuid() == 0, 'requires owned root installation fixture')
class WatcherSetupTests(GateFixture):
    def setUp(self):
        super().setUp()
        self.deployment = self.root / 'deployment'; self.deployment.mkdir(mode=0o755)
        self.units = self.base / 'units'
        for name in ['activation_http_nginx.py', 'setup_activation_http.py']:
            path = self.deployment / name; path.write_text('# owned test source\n', encoding='utf-8'); path.chmod(0o644)

    def test_watcher_unit_is_bounded_and_only_observes_activation_registry(self):
        values = unit_files(self.root, self.units)
        service = values[self.units / 'horus-activation-http.service']
        watcher = values[self.units / 'horus-activation-http.path']
        self.assertIn('ExecStart=/usr/bin/python3 ' + str(self.root) + '/deployment/setup_activation_http.py --root ' + str(self.root) + ' --sync', service)
        for value in ['UMask=0077', 'CPUQuota=10%', 'MemoryMax=128M', 'TimeoutStartSec=30', 'NoNewPrivileges=true']:
            self.assertIn(value, service)
        self.assertIn('PathChanged=' + str(self.registry), watcher)
        self.assertNotIn('password', service.lower() + watcher.lower())

    def test_setup_uses_nginx_test_before_enabling_only_owned_watcher(self):
        result = setup(self.root, self.nginx, self.units, self.runner)
        self.assertEqual(result, dict(changed=True, entries=1))
        self.assertEqual(self.calls, [['nginx', '-t'], ['systemctl', 'reload', 'nginx'], ['systemctl', 'daemon-reload'], ['systemctl', 'enable', '--now', 'horus-activation-http.path'], ['systemctl', 'start', 'horus-activation-http.service']])
        self.assertEqual((self.units / 'horus-activation-http.path').stat().st_mode & 0o777, 0o644)

    def test_nginx_failure_never_enables_watcher(self):
        def failure(args):
            self.calls.append(args); return subprocess.CompletedProcess(args, 1)
        with self.assertRaises(ValueError): setup(self.root, self.nginx, self.units, failure)
        self.assertEqual(self.calls, [['nginx', '-t']])
        self.assertFalse(self.units.exists())

    def test_untrusted_source_mode_or_symlink_rejected(self):
        source = self.deployment / 'activation_http_nginx.py'; source.chmod(0o666)
        with self.assertRaisesRegex(ValueError, 'TRUSTED_HTTP_SETUP_SOURCE_REQUIRED'): setup(self.root, self.nginx, self.units, self.runner)
        source.chmod(0o644); real = source.with_name('real.py'); source.replace(real); source.symlink_to(real)
        with self.assertRaisesRegex(ValueError, 'TRUSTED_HTTP_SETUP_SOURCE_REQUIRED'): setup(self.root, self.nginx, self.units, self.runner)
        self.assertEqual(self.calls, [])


class Echo(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args): pass
    def do_GET(self): self.reply()
    def do_POST(self): self.reply()
    def reply(self):
        body = self.rfile.read(int(self.headers.get('Content-Length', '0')))
        value = dict(path=self.path, body=body.decode(), headers={k.lower(): v for k, v in self.headers.items()})
        self.server.seen.append(value)
        raw = json.dumps(value).encode()
        self.send_response(200); self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(raw))); self.end_headers(); self.wfile.write(raw)


@unittest.skipUnless(shutil.which('nginx'), 'nginx is unavailable')
class ActualNginxTests(GateFixture):
    def setUp(self):
        super().setUp()
        self.backend = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Echo)
        self.backend.daemon_threads = True; self.backend.seen = []
        threading.Thread(target=self.backend.serve_forever, daemon=True).start()
        self.addCleanup(self.backend.server_close); self.addCleanup(self.backend.shutdown)
        with socket.socket() as probe: probe.bind(('127.0.0.1', 0)); self.port = probe.getsockname()[1]
        self.write_installed(); self.write_policy(); self.site.write_text(self.site_source(), encoding='utf-8')
        self.process = None
        self.configuration = self.nginx / 'nginx.conf'
        self.configuration.write_text('''worker_processes 1;
pid PID;
error_log ERROR warn;
events { worker_connections 64; }
http {
    access_log off;
    include MAP;
    include SITE;
}
'''.replace('PID', str(self.nginx / 'test.pid')).replace('ERROR', str(self.nginx / 'error.log')).replace('MAP', str(self.nginx / 'conf.d/horus-activation-http-map.conf')).replace('SITE', str(self.site)), encoding='utf-8')
        self.command = [shutil.which('nginx'), '-p', str(self.nginx) + '/', '-c', str(self.configuration)]
        self.gate = self.make_gate(self.local_runner, self.backend.server_port)
        acme = self.base / 'www/.well-known/acme-challenge'; acme.mkdir(parents=True)
        (acme / 'owned-proof').write_text('owned-acme-proof', encoding='utf-8')
        self.gate.apply()
        self.process = subprocess.Popen(self.command + ['-g', 'daemon off;'], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        self.addCleanup(self.stop_nginx)
        deadline = time.monotonic() + 5
        while time.monotonic() < deadline:
            try:
                with socket.create_connection(('127.0.0.1', self.port), timeout=.2): break
            except OSError:
                if self.process.poll() is not None: self.fail('Owned nginx failed: ' + self.process.stderr.read().decode())
                time.sleep(.02)
        else: self.fail('Owned nginx listener did not start')

    def stop_nginx(self):
        if self.process is not None:
            self.process.terminate()
            try: self.process.communicate(timeout=5)
            except subprocess.TimeoutExpired: self.process.kill(); self.process.communicate(timeout=5)

    def local_runner(self, args):
        self.calls.append(args)
        if args == ['nginx', '-t']:
            return subprocess.run(self.command + ['-t'], capture_output=True, check=True, timeout=5)
        if args == ['systemctl', 'reload', 'nginx']:
            if self.process is not None:
                children = pathlib.Path('/proc/' + str(self.process.pid) + '/task/' + str(self.process.pid) + '/children')
                previous = children.read_text().split()
                os.kill(self.process.pid, signal.SIGHUP)
                deadline = time.monotonic() + 3
                while any(pathlib.Path('/proc/' + pid).exists() for pid in previous) and time.monotonic() < deadline: time.sleep(.02)
                self.assertFalse(any(pathlib.Path('/proc/' + pid).exists() for pid in previous), 'Owned nginx must finish replacing its previous worker')
            return subprocess.CompletedProcess(args, 0)
        raise AssertionError('Unexpected service command')

    def request(self, path, host='activation.test', body=None, headers=None):
        client = http.client.HTTPConnection('127.0.0.1', self.port, timeout=5)
        values = {'Host': host + ':' + str(self.port), 'Connection': 'close'}; values.update(headers or {})
        client.request('POST' if body is not None else 'GET', path, body=body, headers=values)
        response = client.getresponse(); result = response.status, response.read(), dict(response.getheaders())
        client.close(); return result

    def test_real_http_route_overwrites_trusted_headers_and_forwards_body(self):
        status, raw, _ = self.request('/qa/activate?keep=1', body='owned-fixture', headers={'X-Horus-Public-Scheme':'https','X-Horus-Public-Port':'443','X-Horus-Activation-HTTP-Entry':'0','X-Forwarded-Proto':'https','X-Real-IP':'198.51.100.7'})
        self.assertEqual(status, 200)
        value = json.loads(raw); headers = value['headers']
        self.assertEqual((value['path'], value['body']), ('/qa/activate?keep=1', 'owned-fixture'))
        self.assertEqual(headers['x-horus-public-scheme'], 'http')
        self.assertEqual(headers['x-horus-public-port'], str(self.port))
        self.assertEqual(headers['x-horus-activation-http-entry'], '1')
        self.assertEqual(headers['x-forwarded-proto'], 'http')
        self.assertEqual(headers['x-real-ip'], '127.0.0.1')

    def test_real_unknown_urls_redirect_acme_works_and_disabled_tuple_does_not_reload(self):
        count = len(self.backend.seen)
        for host, path in [('unknown.test','/qa/activate'), ('activation.test','/qa/activate/extra'), ('activation.test','/play/secret.ts'), ('activation.test','/horus_xc/login')]:
            with self.subTest(host=host, path=path):
                status, _, headers = self.request(path, host=host)
                self.assertEqual(status, 308)
                self.assertEqual(headers['Location'], 'https://' + host + path)
        self.assertEqual(len(self.backend.seen), count)
        status, body, _ = self.request('/.well-known/acme-challenge/owned-proof')
        self.assertEqual((status, body), (200, b'owned-acme-proof'))
        self.assertEqual(len(self.backend.seen), count)
        self.calls.clear()
        self.write_policy([self.route(enabled=False)], enabled=False, revision='new')
        self.assertEqual(self.gate.apply(), dict(changed=False, entries=1))
        self.assertEqual(self.calls, [])
        self.assertEqual(self.request('/qa/activate')[0], 200)

    def test_real_maximum_host_and_path_compile_and_match_only_the_exact_tuple(self):
        hostname = '.'.join(['a' * 63, 'b' * 63, 'c' * 63, 'd' * 61])
        path = '/qa/' + 'x' * 196
        self.assertEqual((len(hostname), len(path)), (253, 200))
        self.write_policy([self.route(path, host=hostname)])
        try: self.gate.apply()
        except subprocess.CalledProcessError as error:
            self.fail('Owned nginx rejected the bounded maximum tuple: ' + error.stderr.decode())
        deadline = time.monotonic() + 3
        while time.monotonic() < deadline and self.request(path, hostname)[0] != 200: time.sleep(.02)
        self.assertEqual(self.request(path, hostname)[0], 200)
        count = len(self.backend.seen)
        for host, target in [('z' + hostname[1:], path), (hostname, path[:-1] + 'y'), (hostname, path + '/extra')]:
            self.assertEqual(self.request(target, host)[0], 308)
        self.assertEqual(len(self.backend.seen), count)

    def test_real_map_regex_metacharacters_cannot_match_neighboring_urls(self):
        self.write_policy([self.route('/qa/a.b_c-d', host='edge-1.activation.test')])
        self.gate.apply()
        deadline = time.monotonic() + 3
        while time.monotonic() < deadline and self.request('/qa/a.b_c-d', 'edge-1.activation.test')[0] != 200: time.sleep(.02)
        self.assertEqual(self.request('/qa/a.b_c-d', 'edge-1.activation.test')[0], 200)
        count = len(self.backend.seen)
        for host, target in [('edge-1xactivation.test', '/qa/a.b_c-d'), ('edge-1.activation.test', '/qa/axb_c-d'),
                             ('edge-1.activation.test', '/qa/a.b_c-d/extra'), ('edge-1.activation.test', '/qa/a.b_c-d-other')]:
            self.assertEqual(self.request(target, host)[0], 308)
        self.assertIn(self.request('/qa/a.b_c-d%0A', 'edge-1.activation.test')[0], [308, 400])
        self.assertEqual(len(self.backend.seen), count)

    def test_real_bare_and_bracketed_ipv6_map_aliases_are_exact(self):
        # A standard IPv6 Host supplies the bracketed nginx $host form. An
        # HTTP/1.0 request without Host uses this server_name as the bare form.
        self.site.write_text(self.site.read_text(encoding='utf-8').replace('server_name _;', 'server_name ::1;'), encoding='utf-8')
        self.write_policy([self.route('/qa/ipv6', host='[::1]')])
        self.gate.apply()
        self.assertEqual(self.request('/qa/ipv6', '[::1]')[0], 200)
        with socket.create_connection(('127.0.0.1', self.port), timeout=5) as stream:
            stream.sendall(b'GET /qa/ipv6 HTTP/1.0\r\nConnection: close\r\n\r\n')
            response = http.client.HTTPResponse(stream); response.begin()
            self.assertEqual(response.status, 200); response.read()
        count = len(self.backend.seen)
        self.assertEqual(self.request('/qa/ipv6', '[::2]')[0], 308)
        self.assertEqual(self.request('/qa/ipv6/extra', '[::1]')[0], 308)
        self.assertEqual(len(self.backend.seen), count)


if __name__ == '__main__': unittest.main()
