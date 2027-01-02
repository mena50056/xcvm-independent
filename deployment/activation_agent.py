"""Unprivileged activation-only relay; MAIN evaluates every request afresh.

No client query, body, activation code, or authentication header is logged.
The established ProxyKey frame is used with a dedicated activation-only key.
"""
import argparse
import base64
import collections
import copy
import hashlib
import hmac
import http.server
import ipaddress
import json
import os
import pathlib
import re
import secrets
import socket
import socketserver
import ssl
import subprocess
import threading
import time
import urllib.request

from activation_config import (MAX_ENVELOPE, MAX_REQUEST, MAX_RESPONSE, authority,
                               fingerprint, validate, validate_enrollment,
                               validate_installation)

MAIN_PATH = '/horus-activation/v1/relay'
PURPOSE = 'activation-relay-v1'


def atomic(path, content, mode=0o600):
    path = pathlib.Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_name('.' + path.name + '.' + secrets.token_hex(8))
    try:
        with open(temporary, 'x', encoding='utf-8') as output:
            os.chmod(temporary, mode)
            output.write(content)
            output.flush()
            os.fsync(output.fileno())
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result: raise ValueError('DUPLICATE_JSON_FIELD')
        result[key] = value
    return result


def decode_json(raw):
    return json.loads(raw, object_pairs_hook=unique_object)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs): return None


class Transport:
    def __init__(self, enrollment, timeout=20):
        self.enrollment = validate_enrollment(enrollment)
        self.key = bytes.fromhex(enrollment['key'])
        self.timeout = max(1, min(timeout, 30))
        context = ssl.create_default_context()
        if enrollment.get('main_ca'): context.load_verify_locations(cadata=enrollment['main_ca'])
        self.http = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=context), NoRedirect())

    def send(self, body):
        timeout = self.timeout
        sid = self.enrollment['node_id']
        nonce, stamp = secrets.token_hex(16), int(time.time() * 1000)
        raw = json.dumps(body, separators=(',', ':'), ensure_ascii=True).encode()
        if len(raw) > 65536: raise ValueError('MAIN_REQUEST_TOO_LARGE')
        message = f'xcvm proxy req v1|{sid}|{stamp}|{nonce}|' + hashlib.sha256(raw).hexdigest()
        signature = hmac.new(self.key, message.encode(), hashlib.sha256).hexdigest()
        request = urllib.request.Request(self.enrollment['main_url'].rstrip('/') + MAIN_PATH, raw,
            headers={'Content-Type': 'application/json', 'X-Horus-Activation-Node': str(sid),
                     'X-Horus-Activation-Auth': f'{stamp}.{nonce}.{signature}'}, method='POST')
        started = time.monotonic()
        with self.http.open(request, timeout=timeout) as response:
            if response.status != 200: raise ValueError('MAIN_HTTP_ERROR')
            declared = response.headers.get('Content-Length')
            if declared is not None and (not declared.isdigit() or int(declared) > MAX_ENVELOPE):
                raise ValueError('MAIN_RESPONSE_TOO_LARGE')
            raw_response = response.read(MAX_ENVELOPE + 1)
        if len(raw_response) > MAX_ENVELOPE: raise ValueError('MAIN_RESPONSE_TOO_LARGE')
        if time.monotonic() - started > timeout + 1: raise ValueError('MAIN_RESPONSE_EXPIRED')
        envelope = decode_json(raw_response)
        if not isinstance(envelope, dict) or not isinstance(envelope.get('payload'), str): raise ValueError('INVALID_MAIN_ENVELOPE')
        payload = envelope['payload']
        expected = hmac.new(self.key, (f'xcvm proxy resp v1|{sid}|{nonce}|' + payload).encode(), hashlib.sha256).hexdigest()
        if not hmac.compare_digest(expected, str(envelope.get('mac', ''))): raise ValueError('INVALID_MAIN_SIGNATURE')
        result = decode_json(payload)
        if not isinstance(result, dict) or result.get('schema') != 1 or result.get('purpose') != PURPOSE or result.get('operation') != body['operation']:
            raise ValueError('INVALID_MAIN_PAYLOAD')
        return result


class Configuration:
    def __init__(self, root, enrollment, initial=None):
        self.root, self.enrollment = pathlib.Path(root), enrollment
        self.lock = threading.RLock()
        self.error, self.bound, self.available = '', False, False
        self.certificate_hosts, self.certificate_digest = set(), ''
        self.installation = decode_json((self.root / 'installation.json').read_text(encoding='utf-8'))
        current = initial or decode_json((self.root / 'config.json').read_text(encoding='utf-8'))
        self.config = validate(current, enrollment)
        validate_installation(self.installation, self.config)

    def verify_listener_certificate(self, wire):
        names = {r['host'] for r in wire['routes'] if r.get('protocol', 'https') == 'https'}
        if not names: return
        tls = self.installation.get('tls_runtime', self.installation['tls'])
        certificate = pathlib.Path(tls['cert_file'])
        if certificate.stat().st_size > 1048576: raise ValueError('TLS_FILES_TOO_LARGE')
        decoded = ssl._ssl._test_decode_cert(str(certificate))
        if ssl.cert_time_to_seconds(decoded['notAfter']) <= time.time(): raise ValueError('TLS_CERTIFICATE_EXPIRED')
        digest = hashlib.sha256(certificate.read_bytes()).hexdigest()
        if digest != self.certificate_digest: self.certificate_hosts = set()
        deadline = time.monotonic() + 10
        for name in names - self.certificate_hosts:
            if time.monotonic() >= deadline: raise ValueError('TLS_VALIDATION_TIMEOUT')
            try: ipaddress.ip_address(name); flag = '-verify_ip'
            except ValueError: flag = '-verify_hostname'
            # Public trust was checked by the privileged installer. Here only the
            # immutable selected certificate's hostname, purpose and dates are checked.
            check = subprocess.run(['openssl', 'verify', '-trusted', str(certificate), '-partial_chain',
                '-purpose', 'sslserver', flag, name, str(certificate)], capture_output=True, timeout=2)
            if check.returncode: raise ValueError('TLS_CERTIFICATE_HOST_MISMATCH')
            self.certificate_hosts.add(name)
        self.certificate_digest = digest

    def snapshot(self):
        with self.lock: return copy.deepcopy(self.config)

    def apply(self, wire):
        validate(wire, self.enrollment)
        with self.lock:
            previous = self.config
            if wire['config_version'] < previous['config_version']: raise ValueError('STALE_CONFIG')
            if wire['config_version'] == previous['config_version'] and fingerprint(wire) != fingerprint(previous):
                raise ValueError('CONFIG_VERSION_COLLISION')
            # Bindings and certificate locations are pinned by the reviewed installation.
            # Route/enable changes apply without root access; listener changes need a new plan.
            if wire['enabled']:
                for field in ('listen_host', 'tls'):
                    if wire.get(field) != self.installation.get(field): raise ValueError('LISTENER_CHANGE_REQUIRES_INSTALL')
                for field in ('http_ports', 'https_ports'):
                    if not set(wire.get(field, [])).issubset(self.installation.get(field, [])):
                        raise ValueError('LISTENER_CHANGE_REQUIRES_INSTALL')
                validate_installation(self.installation, wire)
                self.verify_listener_certificate(wire)
            atomic(self.root / 'config.json', json.dumps(wire, separators=(',', ':')))
            self.config = copy.deepcopy(wire)
            self.error, self.available = '', True
            self.write_health()

    def report(self):
        with self.lock:
            return {'applied_revision': self.config['revision'], 'revision': self.config['revision'],
                    'config_version': self.config['config_version'],
                    'ready': bool(self.bound and self.available), 'enabled': self.config['enabled'], 'error': self.error}

    def write_health(self):
        atomic(self.root / 'health.json', json.dumps(dict(self.report(), listener_ready=self.bound, main_available=self.available,
            config_version=self.config['config_version'], checked_at=int(time.time()))), 0o600)

    def failed(self, error='MAIN_UNAVAILABLE'):
        with self.lock:
            self.error, self.available = error, False
            self.write_health()


class RateLimit:
    def __init__(self, rate, burst, maximum=4096):
        self.rate, self.burst, self.maximum = rate, burst, maximum
        self.peers, self.lock = collections.OrderedDict(), threading.Lock()

    def allow(self, ip):
        now = time.monotonic()
        with self.lock:
            # Bounded state; idle entries expire, active full tables reject new peers.
            while self.peers and now - next(iter(self.peers.values()))[1] > 60:
                self.peers.popitem(last=False)
            if ip not in self.peers and len(self.peers) >= self.maximum: return False
            tokens, last = self.peers.pop(ip, (self.burst, now))
            tokens = min(self.burst, tokens + (now - last) * self.rate)
            allowed = tokens >= 1
            self.peers[ip] = (tokens - 1 if allowed else tokens, now)
            return allowed

    def configure(self, rate, burst):
        with self.lock:
            self.rate, self.burst = rate, burst


class WorkerBudget:
    def __init__(self, maximum):
        self.maximum, self.active = maximum, 0
        self.lock = threading.Lock()

    @property
    def _value(self):
        with self.lock: return max(0, self.maximum - self.active)

    def acquire(self, blocking=False):
        with self.lock:
            if self.active >= self.maximum: return False
            self.active += 1
            return True

    def release(self):
        with self.lock: self.active -= 1

    def configure(self, maximum):
        with self.lock: self.maximum = maximum


class BoundedServer(socketserver.ThreadingMixIn, http.server.HTTPServer):
    daemon_threads = True
    request_queue_size = 32
    allow_reuse_address = True

    def __init__(self, address, relay, tls_context=None):
        if ':' in address[0]: self.address_family = socket.AF_INET6
        self.relay, self.tls_context = relay, tls_context
        self.slots = relay.slots
        super().__init__(address, Handler)

    def get_request(self):
        connection, address = super().get_request()
        connection.settimeout(5)
        if self.tls_context:
            connection = self.tls_context.wrap_socket(connection, server_side=True, do_handshake_on_connect=False)
        return connection, address

    def process_request(self, request, client_address):
        if not self.slots.acquire(blocking=False):
            self.shutdown_request(request)
            return
        try: super().process_request(request, client_address)
        except Exception:
            self.slots.release()
            raise

    def process_request_thread(self, request, client_address):
        try:
            if isinstance(request, ssl.SSLSocket): request.do_handshake()
            super().process_request_thread(request, client_address)
        except (OSError, ssl.SSLError): self.shutdown_request(request)
        finally: self.slots.release()

    def handle_error(self, request, client_address): pass


class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.0'
    server_version = 'HorusActivation'
    sys_version = ''

    def log_message(self, *args): pass
    def log_error(self, *args): pass

    def answer(self, status, raw=b'', content_type='application/octet-stream'):
        self.send_response(status)
        self.send_header('Content-Type', content_type)
        self.send_header('Content-Length', str(len(raw)))
        self.send_header('Cache-Control', 'no-store')
        self.send_header('X-Content-Type-Options', 'nosniff')
        self.send_header('Connection', 'close')
        self.end_headers()
        if self.command != 'HEAD': self.wfile.write(raw)

    def send_error(self, code, message=None, explain=None):
        self.answer(code)

    def do_GET(self): self.handle_relay()
    def do_POST(self): self.handle_relay()
    def do_HEAD(self): self.answer(405)
    def do_OPTIONS(self): self.answer(405)

    def handle_relay(self):
        relay = self.server.relay
        if not relay.limiter.allow(self.client_address[0]): return self.answer(429)
        try:
            if any(self.headers.get_all(name, []) for name in ('Authorization', 'Proxy-Authorization', 'X-Api-Key', 'X-Horus-Key', 'X-Admin-Token')):
                return self.answer(403)
            if len(self.headers.get_all('Host', [])) != 1: return self.answer(400)
            local_port = self.server.server_port
            protocol = 'https' if self.server.tls_context is not None else 'http'
            host, port = authority(self.headers['Host'], 443 if self.server.tls_context else 80)
            if port != local_port: return self.answer(404)
            if not self.path.startswith('/') or self.path.startswith('//') or '#' in self.path or len(self.path) > 16900:
                return self.answer(400)
            request_path, separator, query = self.path.partition('?')
            if len(query.encode('ascii')) > 16384: return self.answer(413)
            config = relay.configuration.snapshot()
            route = next((r for r in config['routes'] if (r['host'], r['port'], r['path'], r.get('protocol', 'https')) == (host, port, request_path, protocol) and r.get('enabled', True)), None)
            if not config['enabled'] or route is None: return self.answer(404)
            if self.headers.get('Transfer-Encoding') or len(self.headers.get_all('Content-Length', [])) > 1:
                return self.answer(400)
            length = self.headers.get('Content-Length', '0')
            if not re.fullmatch('[0-9]{1,8}', length): return self.answer(400)
            length = int(length)
            if length > route.get('request_body_limit', MAX_REQUEST): return self.answer(413)
            if len(self.headers.get_all('Content-Type', [])) > 1 or len(self.headers.get_all('User-Agent', [])) > 1:
                return self.answer(400)
            content_type, user_agent = self.headers.get('Content-Type', ''), self.headers.get('User-Agent', '')
            if len(content_type) > 128 or content_type.split(';')[0].lower() not in ('', 'application/json', 'application/x-www-form-urlencoded', 'application/octet-stream', 'text/plain'):
                return self.answer(415)
            if len(user_agent) > 512 or any(ord(c) < 32 or ord(c) == 127 for c in content_type + user_agent):
                return self.answer(400)
            raw = self.rfile.read(length)
            if len(raw) != length: return self.answer(400)
            body = relay.identity('relay', config)
            body.update(route_id=route.get('route_id', route.get('id')), host=host, port=port, protocol=protocol,
                        path=request_path, method=self.command, query=query, content_type=content_type,
                        user_agent=user_agent, client_ip=str(ipaddress.ip_address(self.client_address[0])),
                        body_base64=base64.b64encode(raw).decode('ascii'))
            result = relay.transport.send(body)
            status = result.get('status')
            if type(status) is not int or not 200 <= status <= 599 or 300 <= status <= 399:
                raise ValueError('INVALID_MAIN_STATUS')
            encoded = result.get('body_base64')
            if not isinstance(encoded, str) or len(encoded) > 4 * ((MAX_RESPONSE + 2) // 3): raise ValueError('MAIN_RESPONSE_TOO_LARGE')
            response_body = base64.b64decode(encoded, validate=True)
            if len(response_body) > MAX_RESPONSE or base64.b64encode(response_body).decode() != encoded:
                raise ValueError('INVALID_MAIN_BODY')
            response_type = result.get('content_type', 'application/octet-stream')
            if not isinstance(response_type, str) or len(response_type) > 128 or not re.fullmatch(r'[A-Za-z0-9!#$&^_.+/-]+(?:;[ A-Za-z0-9=._-]+)?', response_type):
                raise ValueError('INVALID_MAIN_CONTENT_TYPE')
            self.answer(status, response_body, response_type)
        except (UnicodeError, ValueError, TypeError, KeyError): self.answer(503)
        except Exception: self.answer(503)


class Relay:
    def __init__(self, root, transport=None):
        self.root = pathlib.Path(root)
        self.enrollment = validate_enrollment(decode_json((self.root / 'enrollment.json').read_text(encoding='utf-8')))
        self.configuration = Configuration(self.root, self.enrollment)
        limits = self.configuration.config.get('limits', {})
        concurrency = limits.get('max_concurrency', 16)
        rate, burst = limits.get('requests_per_second', 20), limits.get('burst', 40)
        if type(concurrency) is not int or not 1 <= concurrency <= 64 or type(rate) is not int or not 1 <= rate <= 100 or type(burst) is not int or not 1 <= burst <= 200:
            raise ValueError('INVALID_LIMITS')
        self.slots = WorkerBudget(concurrency)
        self.limiter = RateLimit(rate, burst)
        self.transport = transport or Transport(self.enrollment, limits.get('timeout_seconds', 20))
        self.servers, self.threads = [], []
        self.stopped = threading.Event()

    def identity(self, operation, config=None):
        config = config or self.configuration.snapshot()
        return dict(schema=1, purpose=PURPOSE, operation=operation,
                    node_id=self.enrollment['node_id'], generation=self.enrollment['generation'], revision=config['revision'])

    def sync(self):
        answer = None
        try:
            body = self.identity('sync')
            body['report'] = self.configuration.report()
            answer = self.transport.send(body)
            self.configuration.apply(answer['config'])
            limits = self.configuration.config['limits']
            self.slots.configure(limits['max_concurrency'])
            self.limiter.configure(limits['requests_per_second'], limits['burst'])
            self.transport.timeout = limits['timeout_seconds']
            self.ack()
        except Exception as error:
            code = str(error) if re.fullmatch('[A-Z_]{1,100}', str(error)) else 'MAIN_UNAVAILABLE'
            self.configuration.failed(code)
            # Report a rejected, authenticated desired configuration while preserving
            # the real last-good applied revision. Never retry an activation request.
            if isinstance(answer, dict) and isinstance(answer.get('config'), dict):
                desired = answer['config']
                if (desired.get('node_id') == self.enrollment['node_id'] and desired.get('generation') == self.enrollment['generation']
                    and re.fullmatch('[a-f0-9]{64}', str(desired.get('revision', '')))
                    and type(desired.get('config_version')) is int and desired['config_version'] >= self.configuration.config['config_version']):
                    try: self.ack(desired)
                    except Exception: pass
            raise

    def ack(self, desired=None):
        config = desired or self.configuration.snapshot()
        body = self.identity('ack', config)
        report = self.configuration.report()
        report.update(revision=config['revision'], config_version=config['config_version'])
        body.update(config_version=config['config_version'], report=report)
        self.transport.send(body)

    def start(self):
        installation = self.configuration.installation
        context = None
        if installation.get('https_ports'):
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.minimum_version = ssl.TLSVersion.TLSv1_2
            tls = installation.get('tls_runtime', installation['tls'])
            context.load_cert_chain(tls['cert_file'], tls['key_file'])
            self.configuration.verify_listener_certificate(self.configuration.config)
        try:
            for secure in (False, True):
                for port in installation.get('https_ports' if secure else 'http_ports', []):
                    server = BoundedServer((installation['listen_host'], port), self, context if secure else None)
                    self.servers.append(server)
            for server in self.servers:
                thread = threading.Thread(target=server.serve_forever, daemon=True)
                thread.start()
                self.threads.append(thread)
            self.configuration.bound = True
            self.configuration.write_health()
        except Exception:
            self.stop()
            raise

    def stop(self):
        self.stopped.set()
        self.configuration.bound = False
        for server in self.servers:
            if self.threads: server.shutdown()
            server.server_close()
        self.configuration.write_health()

    def run(self):
        self.start()
        try:
            while not self.stopped.is_set():
                try: self.sync()
                except Exception: pass
                self.stopped.wait(15)
        finally: self.stop()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--root', default='/opt/horus_activation')
    args = parser.parse_args()
    Relay(args.root).run()


if __name__ == '__main__': main()
