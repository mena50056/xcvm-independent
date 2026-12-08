"""Actual generated MAIN nginx: private file handover, HTTPS and viewer ranges.

No system configuration, panel database, real manifest or public listener is used.
The installer expression is evaluated alone; synthetic upstreams stand in for
PHP's X-Accel-Redirect and the fanout Unix socket.
"""
import ast
import http.server
import pathlib
import shutil
import socket
import socketserver
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request

from cache_profile import nginx_static_location


def generated_site(root):
    tree = ast.parse(pathlib.Path(__file__).with_name('configure.py').read_text())
    call = next(node for node in ast.walk(tree) if isinstance(node, ast.Call)
                and isinstance(node.func, ast.Name) and node.func.id == 'write'
                and node.args and isinstance(node.args[0], ast.Constant)
                and node.args[0].value == '/etc/nginx/sites-available/xcvm-independent')
    captured = {}
    scope = {'ROOT': root, 'SRC': root / 'panel/src',
             'fan': root / 'panel/src/bin/xc_fanout',
             'options': {'server_ip': '127.0.0.1'},
             'nginx_static_location': nginx_static_location,
             'write': lambda path, text: captured.update({str(path): text})}
    eval(compile(ast.Expression(call), '<actual MAIN nginx generator>', 'eval'), scope)
    return captured['/etc/nginx/sites-available/xcvm-independent']


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, message, headers, new_url):
        return None


class VodIngress(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.nginx = shutil.which('nginx')
        if not cls.nginx or not shutil.which('openssl'):
            raise unittest.SkipTest('nginx and openssl required for real ingress integration')
        cls.tmp = tempfile.TemporaryDirectory(prefix='vod-ingress-')
        cls.root = pathlib.Path(cls.tmp.name)
        cls.root.chmod(0o755)
        cls.payload = bytes.fromhex('1a45dfa3') + b'SYNTHETIC-MATROSKA-FIXTURE'
        cls.calls = []

        class App(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                self.send_response(200)
                self.send_header('X-Accel-Redirect', '/xc_fanout_file/53?c=fixture-viewer&m=fixture-manifest')
                self.send_header('Content-Length', '0')
                self.end_headers()

            def log_message(self, *_):
                pass

        class Fanout(http.server.BaseHTTPRequestHandler):
            protocol_version = 'HTTP/1.1'

            def do_GET(self):
                cls.calls.append({'path': self.path, 'range': self.headers.get('Range'),
                                  'protocol': self.request_version})
                path = urllib.parse.urlsplit(self.path)
                if path.path != '/file/53' or urllib.parse.parse_qs(path.query) != {
                        'c': ['fixture-viewer'], 'm': ['fixture-manifest']}:
                    self.send_error(404)
                    return
                body = cls.payload
                partial = self.headers.get('Range') == 'bytes=0-3'
                if partial:
                    body = body[:4]
                self.send_response(206 if partial else 200)
                self.send_header('Content-Type', 'video/x-matroska')
                self.send_header('Accept-Ranges', 'bytes')
                self.send_header('Content-Length', str(len(body)))
                if partial:
                    self.send_header('Content-Range', 'bytes 0-3/' + str(len(cls.payload)))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_):
                pass

        class UnixServer(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
            daemon_threads = True

        socket_path = cls.root / 'panel/src/bin/xc_fanout/sockets/http.sock'
        socket_path.parent.mkdir(parents=True)
        cls.fanout = UnixServer(str(socket_path), Fanout)
        socket_path.chmod(0o777)
        cls.app = http.server.ThreadingHTTPServer(('127.0.0.1', 0), App)
        for server in [cls.app, cls.fanout]:
            threading.Thread(target=server.serve_forever, daemon=True).start()
        (cls.root / 'tls').mkdir()
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                        '-subj', '/CN=fixture', '-keyout', str(cls.root / 'tls/server.key'),
                        '-out', str(cls.root / 'tls/server.crt')], check=True, capture_output=True)
        listeners = []
        for _ in range(2):
            with socket.socket() as available:
                available.bind(('127.0.0.1', 0))
                listeners.append(available.getsockname()[1])
        cls.http, cls.https = listeners
        text = generated_site(cls.root)
        text = text.replace('listen 80;', f'listen 127.0.0.1:{cls.http};')
        text = text.replace('listen 443 ssl;', f'listen 127.0.0.1:{cls.https} ssl;')
        text = text.replace('http://127.0.0.1:18080', f'http://127.0.0.1:{cls.app.server_port}')
        cls.config = cls.root / 'nginx.conf'
        temporary_paths = ''.join(f'{name}_temp_path {cls.root}/{name};\n'
                                  for name in ['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'])
        cls.config.write_text(f'pid {cls.root}/nginx.pid;\nerror_log {cls.root}/error.log;\n'
                              'events {}\nhttp { access_log off;\n' + temporary_paths + text + '\n}\n')
        checked = subprocess.run([cls.nginx, '-p', str(cls.root), '-t', '-c', str(cls.config)], capture_output=True)
        if checked.returncode:
            raise AssertionError(checked.stderr.decode())
        cls.process = subprocess.Popen([cls.nginx, '-p', str(cls.root), '-c', str(cls.config),
                                        '-g', 'daemon off;'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        cls.opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPSHandler(context=ssl._create_unverified_context()))
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', cls.https), timeout=.2):
                    break
            except OSError:
                if cls.process.poll() is not None:
                    raise AssertionError('Private fixture nginx failed to start')
                time.sleep(.05)
        else:
            raise AssertionError('Private fixture nginx did not listen')

    @classmethod
    def tearDownClass(cls):
        if hasattr(cls, 'process'):
            cls.process.terminate()
            cls.process.wait(timeout=10)
        for server in [cls.app, cls.fanout]:
            server.shutdown()
            server.server_close()
        cls.tmp.cleanup()

    def request(self, path, *, secure=True, headers=None):
        url = ('https' if secure else 'http') + '://127.0.0.1:' + str(self.https if secure else self.http) + path
        try:
            response = self.opener.open(urllib.request.Request(url, headers=headers or {}), timeout=5)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, response.headers, response.read()

    def test_http_redirect_keeps_the_admission_path_and_token(self):
        status, headers, _ = self.request('/vauth/fixture-token.mkv?viewer=fixture', secure=False)
        self.assertEqual(status, 308)
        self.assertEqual(headers['Location'], 'https://127.0.0.1/vauth/fixture-token.mkv?viewer=fixture')

    def test_https_handover_serves_media_through_the_private_file_socket(self):
        status, headers, body = self.request('/vauth/fixture-token.mkv')
        self.assertEqual(status, 200)
        self.assertEqual(headers['Content-Type'], 'video/x-matroska')
        self.assertEqual(body, self.payload)
        self.assertNotIn('Location', headers)
        self.assertNotIn('X-Accel-Redirect', headers)
        self.assertEqual(self.calls[-1]['protocol'], 'HTTP/1.1')

    def test_viewer_range_survives_internal_rewrite_with_manifest_arguments(self):
        status, headers, body = self.request('/vauth/fixture-token.mkv', headers={'Range': 'bytes=0-3'})
        self.assertEqual(status, 206)
        self.assertEqual(body, bytes.fromhex('1a45dfa3'))
        self.assertEqual(headers['Content-Length'], '4')
        self.assertEqual(headers['Content-Range'], 'bytes 0-3/' + str(len(self.payload)))
        self.assertEqual(self.calls[-1]['range'], 'bytes=0-3')
        self.assertNotIn('Location', headers)

    def test_private_manifest_endpoint_cannot_be_requested_externally(self):
        before = len(self.calls)
        path = '/xc_fanout_file/53?c=fixture-viewer&m=fixture-manifest'
        for secure, expected in [(True, 404), (False, 308)]:
            with self.subTest(secure=secure):
                self.assertEqual(self.request(path, secure=secure)[0], expected)
        self.assertEqual(len(self.calls), before)


if __name__ == '__main__':
    unittest.main()
