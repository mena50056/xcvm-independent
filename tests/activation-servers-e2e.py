"""Actual MySQL/PHP activation engines behind MAIN and the signed TLS sidecar.

Runs only in native-trend-mysql.py's owned disposable fixture. No SSH, external
network, production database, certificate trust store or service is changed.
"""
from __future__ import annotations
import base64
import copy
import http.client
import http.server
import json
import os
import pathlib
import re
import socket
import ssl
import subprocess
import sys
import threading
from unittest import mock

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'deployment'))
import activation_agent
checks = 0


def check(condition, label):
    global checks
    if not condition: raise RuntimeError('ACTIVATION_E2E: ' + label)
    checks += 1
    print('PASS ' + label, flush=True)


class TLSBridge(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.0'
    def log_message(self, *args): pass
    def do_GET(self): self.forward()
    def do_POST(self): self.forward()

    def forward(self):
        size = int(self.headers.get('Content-Length', '0'))
        if size > 98304: self.send_error(413); return
        raw = self.rfile.read(size)
        headers = {k: v for k, v in self.headers.items() if k.lower() not in
                   {'connection', 'content-length', 'x-forwarded-for', 'x-real-ip', 'x-horus-public-port', 'x-horus-public-scheme'}}
        # The owned local nginx equivalent overwrites every public-listener and
        # viewer-IP assertion using its real bound socket, never viewer headers.
        headers.update({'X-Horus-Public-Port': str(self.server.server_port), 'X-Horus-Public-Scheme': 'https',
                        'X-Real-IP': self.client_address[0], 'Connection': 'close'})
        client = http.client.HTTPConnection('127.0.0.1', self.server.php_port, timeout=20)
        try:
            client.request(self.command, self.path, raw if self.command == 'POST' else None, headers)
            response = client.getresponse(); body = response.read(6 * 1024 * 1024 + 1)
            with self.server.trace_lock:
                self.server.trace.append(dict(path=self.path, headers=headers, body=raw, status=response.status))
                if len(self.server.trace) > 128: self.server.trace.pop(0)
            self.send_response(response.status)
            for name in ('Content-Type', 'Cache-Control', 'X-Content-Type-Options'):
                if response.getheader(name): self.send_header(name, response.getheader(name))
            self.send_header('Content-Length', str(len(body))); self.end_headers(); self.wfile.write(body)
        finally: client.close()


def main():
    work = pathlib.Path(sys.argv[1])
    if not re.fullmatch(r'/tmp/horus-native-trend-[a-f0-9]{12}', str(work)) or work.resolve() != work:
        raise RuntimeError('OWNED_NATIVE_WORK_REQUIRED')
    manifest = json.loads((work / 'runtime.private.json').read_text())
    if (manifest.get('work') != str(work) or manifest.get('production_contacted') is not False
        or manifest.get('runtime_live') is not True or manifest['socket'] != str(work / 'mysql.sock')
        or os.environ.get('HORUS_NATIVE_TREND_WORK') != str(work)):
        raise RuntimeError('OWNED_LIVE_FIXTURE_REQUIRED')
    directory = work / 'activation-e2e'; directory.mkdir(mode=0o700)
    ca, ca_key = directory / 'ca.crt', directory / 'ca.key'
    certificate, private = directory / 'server.crt', directory / 'server.key'
    csr, extensions = directory / 'server.csr', directory / 'server.ext'
    commands = [
        ['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '3', '-subj', '/CN=Owned E2E CA', '-addext', 'basicConstraints=critical,CA:TRUE', '-keyout', str(ca_key), '-out', str(ca)],
        ['openssl', 'req', '-new', '-newkey', 'rsa:2048', '-nodes', '-subj', '/CN=activation.test', '-keyout', str(private), '-out', str(csr)]]
    for command in commands: subprocess.run(command, capture_output=True, check=True, timeout=20)
    extensions.write_text('subjectAltName=DNS:activation.test,DNS:selected.test,DNS:imported.test,DNS:edge.test,IP:127.0.0.1\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n')
    subprocess.run(['openssl', 'x509', '-req', '-in', str(csr), '-CA', str(ca), '-CAkey', str(ca_key), '-CAcreateserial', '-days', '2', '-sha256', '-extfile', str(extensions), '-out', str(certificate)], capture_output=True, check=True, timeout=20)
    private.chmod(0o600); ca_key.chmod(0o600)
    server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), TLSBridge)
    server.daemon_threads = True; server.php_port = manifest['http_port']; server.trace = []; server.trace_lock = threading.Lock()
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); context.load_cert_chain(certificate, private)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    with socket.socket() as probe: probe.bind(('127.0.0.1', 0)); edge_port = probe.getsockname()[1]
    relay, calls = None, 0

    def seed(command, data=None):
        nonlocal calls
        calls += 1
        result = subprocess.run(['php', '-d', 'openssl.cafile=' + str(ca), str(ROOT / 'tests/activation-servers-e2e-seed.php'), command],
            input=json.dumps(data or {}).encode(), env=os.environ, capture_output=True, timeout=45)
        for stream in ('stdout', 'stderr'): (directory / f'{calls}-{command}.{stream}.private.log').write_bytes(getattr(result, stream))
        try: receipt = json.loads(result.stdout.decode().splitlines()[-1])
        except (ValueError, IndexError): receipt = {}
        if result.returncode or receipt.get('activation_e2e_ok') is not True: raise RuntimeError('OWNED_ACTIVATION_SEED_FAILED:' + command)
        return receipt

    def request(port, host, path, data=None, extra=None, source='127.0.0.1'):
        client = http.client.HTTPSConnection('127.0.0.1', port, timeout=20, context=ssl.create_default_context(cafile=str(ca)), source_address=(source, 0))
        headers = {'Host': host + ':' + str(port), 'User-Agent': 'OwnedActivationE2E'}
        if data is not None: headers['Content-Type'] = 'application/json'
        headers.update(extra or {})
        raw = json.dumps(data, separators=(',', ':')).encode() if isinstance(data, dict) else data
        client.request('POST' if data is not None else 'GET', path, raw, headers)
        response = client.getresponse(); output = response.status, response.read(6 * 1024 * 1024 + 1), dict(response.getheaders())
        client.close(); return output

    def rest(port, host, path, code, action='check', **fields):
        status, body, headers = request(port, host, path, dict(action=action, code=code, **fields))
        try: answer = json.loads(body)
        except ValueError: answer = {}
        return status, answer, headers

    def wire(port, host, path, code, backend='native', serial='E2E-SHARED', mac='02:75:00:00:00:01'):
        # Both request framing and expected binary replies use the existing
        # known-key library. This test implements no key discovery or cipher.
        frame = seed('wire_request', dict(backend=backend, params=dict(mode='active', code=code, mac=mac, sn=serial)))['frame']
        return request(port, host, path, {'json': frame})

    def active(body, backend, code, label):
        expected = seed('expected_active', dict(backend=backend, code=code))
        check(body == base64.b64decode(expected['binary_base64']), label)
        return expected

    def relay_trace():
        return [r for r in server.trace if r['path'] == '/horus-activation/v1/relay' and json.loads(r['body']).get('operation') == 'relay']

    try:
        helper = str(ROOT / 'runtime/ActivationPublicListener.php')
        code = "require $argv[1];$s=['REMOTE_ADDR'=>'198.51.100.9','SERVER_PORT'=>18080,'HTTP_X_HORUS_PUBLIC_PORT'=>'443','HTTP_X_HORUS_PUBLIC_SCHEME'=>'https'];echo json_encode(HorusActivationPublicListener::resolve($s));"
        public = json.loads(subprocess.run(['php', '-r', code, helper], capture_output=True, check=True, timeout=5).stdout)
        check(public['HORUS_ACTIVATION_PUBLIC_PORT'] == 18080 and public['HORUS_ACTIVATION_PUBLIC_SCHEME'] == 'http', 'A non-loopback peer cannot spoof trusted public TLS port metadata')
        fixture = seed('seed', dict(main_port=server.server_port, edge_port=edge_port)); initial = seed('snapshot')
        check(initial['states'] == [], 'New imported fixture begins without runtime grants')
        diagnosis = seed('apply_local')['diagnosis']
        check(diagnosis['ready'] and diagnosis['applied_revision'] == diagnosis['desired_revision'], 'MAIN acknowledges only after strict TLS and signed route probes')
        check(all('/horus_xc/' not in r['path'] for r in server.trace), 'Activation and probes work without management UI sessions')
        status, answer, _ = rest(server.server_port, 'activation.test', '/device/all', '7728000002')
        check(status == 200 and answer.get('valid') is True, 'MAIN ALL includes eligible codes from another native group')
        status, answer, _ = rest(server.server_port, 'selected.test', '/device/selected', '7728000001')
        check(status == 200 and answer.get('valid') is True, 'MAIN selected scope includes its native group')
        seed('guards', {'enabled': True}); before = seed('snapshot')
        status, answer, _ = rest(server.server_port, 'selected.test', '/device/selected', '7728000002', 'auth', mac='027500000002', device_id='denied')
        check(status == 200 and answer.get('error_code') == 'INVALID_CODE', 'Selected native scope rejects a different group before redemption')
        status, answer, _ = rest(server.server_port, 'activation.test', '/device/all', '7728000003', 'auth', mac='027500000003', device_id='denied')
        check(status == 200 and answer.get('error_code') == 'INVALID_CODE', 'Native ALL never falls back to imported-only stock')
        denied = base64.b64decode(seed('expected_denial', dict(backend='imported', error='NOT_FOUND'))['binary_base64'])
        for value, label in [('7728000003', 'Imported selected scope rejects a different eligible pool'), ('7728000002', 'Imported context never falls back to native-only stock')]:
            status, body, _ = wire(server.server_port, 'imported.test', '/device/imported', value, 'imported')
            check(status == 200 and body == denied, label)
        for host, path in [('unknown.test', '/device/all'), ('activation.test', '/device/missing')]:
            status, body, _ = request(server.server_port, host, path, {'action': 'auth', 'code': '7728000001'})
            check(status >= 300 and b'"auth":1' not in body and b'"valid":true' not in body, 'Unknown custom host or path has no activation fallback')
        after = seed('snapshot'); guard = seed('guards', {'enabled': False})
        check(guard['attempts'] == 0 and before['native_hash'] == after['native_hash'] and before['lines_hash'] == after['lines_hash'] and after['states'] == [], 'Scope and unknown-route refusals attempt no subscriber, code or runtime-state DML')
        check(request(server.server_port, 'activation.test', '/device/all', b'x' * 16385)[0] == 413, 'MAIN custom native REST preserves its 16 KiB cap')
        status, body, _ = wire(server.server_port, 'activation.test', '/device/trend', '7728000001')
        check(status == 200, 'Actual native V1 engine returns binary HTTP success')
        native = active(body, 'native', '7728000001', 'Native V1 binary exactly matches the existing protocol library')
        status, body, _ = wire(server.server_port, 'imported.test', '/device/imported', '7728000001', 'imported')
        imported = active(body, 'imported', '7728000001', 'Same-code imported V1 route selects its explicit context and independent key')
        check(status == 200 and imported['line_id'] != native['line_id'] and imported['username'] != native['username'], 'Same-code native and imported backends yield distinct intended accounts')
        bound = seed('snapshot')
        for backend, host, path in [('native', 'activation.test', '/device/trend'), ('imported', 'imported.test', '/device/imported')]:
            status, body, _ = wire(server.server_port, host, path, '7728000001', backend)
            active(body, backend, '7728000001', 'Repeated ' + backend + ' V1 retains account identity and expiry')
        repeated = seed('snapshot')
        check(bound['native_hash'] == repeated['native_hash'] and bound['lines_hash'] == repeated['lines_hash'] and bound['states'] == repeated['states'], 'Repeat requests preserve countdowns and device binding bytes')
        status, body, _ = wire(server.server_port, 'imported.test', '/device/import-all', '7728000003', 'imported', 'E2E-POOL-EIGHT', '02:75:00:00:00:03')
        active(body, 'imported', '7728000003', 'Imported ALL permits the second eligible pool')
        runtime = directory / 'edge'; runtime.mkdir(mode=0o700)
        configuration = fixture['edge_config']; installation = copy.deepcopy(configuration)
        installation['tls_runtime'] = dict(cert_file=str(certificate), key_file=str(private))
        for name, value in (('enrollment.json', fixture['edge_enrollment']), ('config.json', configuration), ('installation.json', installation)):
            (runtime / name).write_text(json.dumps(value)); (runtime / name).chmod(0o600)
        relay = activation_agent.Relay(runtime); real_server = activation_agent.BoundedServer
        # Test binding is constrained to loopback while signed DTOs stay intact.
        with mock.patch.object(activation_agent, 'BoundedServer', side_effect=lambda address, agent, tls: real_server(('127.0.0.1', address[1]), agent, tls)):
            relay.start()
        relay.sync(); disabled = seed('snapshot')['edge']
        check(disabled['ready'] and not disabled['enabled'] and relay.configuration.report()['ready'] and rest(edge_port, 'edge.test', '/edge/rest', '7728000004')[0] == 404, 'A new default-disabled edge is operational and acknowledged while every client route stays closed')
        seed('mutate', dict(target='edge', action='enable')); relay.sync()
        status, answer, _ = rest(edge_port, 'edge.test', '/edge/rest', '7728000004')
        check(status == 200 and answer.get('valid') is True and seed('snapshot')['edge']['ready'], 'Signed edge sync, actual PHP engine and current-version ACK work end to end')
        count = len(relay_trace())
        status, body, _ = request(edge_port, 'edge.test', '/edge/rest', dict(action='auth', code='7728000004', mac='02:75:00:00:00:04', device_id='E2E-EDGE'), {'X-Forwarded-For': '198.51.100.99', 'X-Real-IP': '198.51.100.98'}, '127.0.0.3')
        sent = json.loads(relay_trace()[-1]['body'])
        check(status == 200 and json.loads(body).get('status') == 'SUCCESS' and sent['client_ip'] == '127.0.0.3' and len(relay_trace()) == count + 1, 'Real PHP redemption receives the signed actual peer and ignores forged forwarding IPs')
        edge_bound = seed('snapshot')['native']['7728000004']
        status, answer, _ = rest(edge_port, 'edge.test', '/edge/rest', '7728000004', 'auth', mac='02:75:00:00:00:04', device_id='E2E-EDGE')
        check(status == 200 and answer.get('status') == 'SUCCESS' and seed('snapshot')['native']['7728000004']['exp_date'] == edge_bound['exp_date'], 'Edge repeat preserves the existing native expiry')
        seed('guards', {'enabled': True}); before = seed('snapshot')
        status, answer, _ = rest(edge_port, 'edge.test', '/edge/rest', '7728000004', 'auth', mac='02:75:00:00:00:05', device_id='WRONG-DEVICE')
        check(status == 200 and answer.get('error_code') == 'DEVICE_MISMATCH', 'Actual edge engine rejects another bound device')
        count = len(relay_trace())
        for host, path, headers in [('unknown.test', '/edge/rest', {}), ('edge.test', '/edge/missing', {}), ('edge.test', '/edge/rest', {'Authorization': 'management-intent'})]:
            check(request(edge_port, host, path, {'action': 'auth', 'code': '7728000004'}, headers)[0] in (403, 404), 'Edge rejects unknown routes and management headers locally')
        check(len(relay_trace()) == count, 'Local edge refusals never reach MAIN')
        check(request(edge_port, 'edge.test', '/edge/rest', b'x' * 16385)[0] == 413 and len(relay_trace()) == count, 'Edge native 16 KiB cap runs before signed forwarding')
        replay = relay_trace()[-1]; headers = {k: v for k, v in replay['headers'].items() if k.lower() in ('content-type', 'x-horus-activation-node', 'x-horus-activation-auth')}
        check(request(server.server_port, '127.0.0.1', '/horus-activation/v1/relay', replay['body'], headers)[0] == 409, 'The real MAIN nonce store refuses an authentic signed request replay')
        after = seed('snapshot'); guard = seed('guards', {'enabled': False})
        check(guard['attempts'] == 0 and before['native_hash'] == after['native_hash'] and before['lines_hash'] == after['lines_hash'], 'Device, route and signed-replay refusals attempt no activation DML')
        for backend, path in [('native', '/edge/trend'), ('imported', '/edge/imported')]:
            status, body, _ = wire(edge_port, 'edge.test', path, '7728000001', backend)
            active(body, backend, '7728000001', 'Signed edge preserves actual ' + backend + ' V1 binary bytes')
        original = relay.configuration.snapshot(); seed('mutate', dict(target='edge', action='disable')); count = len(relay_trace())
        check(rest(edge_port, 'edge.test', '/edge/rest', '7728000004')[0] == 503 and len(relay_trace()) == count + 1, 'MAIN disables stale edge grants without an automatic activation retry')
        relay.sync(); check(relay.configuration.report()['ready'] and not relay.configuration.report()['enabled'] and relay.configuration.snapshot()['revision'] != original['revision'], 'Signed disabled configuration keeps the daemon operational while closing routes at its current revision')
        count = len(relay_trace()); check(rest(edge_port, 'edge.test', '/edge/rest', '7728000004')[0] == 404 and len(relay_trace()) == count, 'Disabled edge has no offline authorization cache')
        seed('mutate', dict(target='edge', action='enable')); relay.sync()
        check(rest(edge_port, 'edge.test', '/edge/rest', '7728000004')[0] == 200, 'Signed configuration re-enables existing listeners without root or UI access')
        try: relay.configuration.apply(original); stale_rejected = False
        except ValueError: stale_rejected = True
        check(stale_rejected, 'An older signed configuration cannot replace the monotonic last-good revision')
        seed('mutate', dict(target='main', action='disable_route', path='/device/all'))
        status, answer, _ = rest(server.server_port, 'activation.test', '/device/all', '7728000002', 'auth', mac='027500000002', device_id='denied')
        check(status == 403 and answer.get('error_code') == 'ACTIVATION_DISABLED', 'A registered disabled MAIN route never falls through to a built-in endpoint')
        seed('mutate', dict(target='edge', action='rotate'))
        check(rest(edge_port, 'edge.test', '/edge/rest', '7728000004')[0] == 503, 'Activation-only key rotation revokes the previous edge identity immediately')
        final = seed('snapshot')
        check(all(initial[key] == final[key] for key in ('historical_codes', 'historical_lines', 'source_records', 'source_bindings', 'source_contracts')), 'Historical native records and immutable source and contract bytes remain unchanged')
        check(len(final['states']) == 2, 'Only the two selected imported records acquired runtime accounts')
        print(json.dumps(dict(activation_servers_e2e_passed=True, checks=checks, real_mysql=True, real_php_router=True, real_native_and_imported_engines=True, real_signed_tls_edge=True, production_contacted=False)), flush=True)
    finally:
        try: seed('guards', {'enabled': False})
        except Exception: pass
        if relay: relay.stop()
        server.shutdown(); server.server_close()


if __name__ == '__main__': main()
