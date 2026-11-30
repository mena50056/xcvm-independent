"""Real nginx upstream handshakes: IP-only SAN works and wrong identity/trust fail."""
import http.server
import os
import pathlib
import pwd
import socket
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.request
import urllib.error


class Backend(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(200); self.end_headers(); self.wfile.write(b'verified IP backend')
    def log_message(self, *args):
        pass


class IPSAN(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.binary = os.environ.get('HORUS_TEST_NEW_NGINX')
        if not cls.binary:
            raise unittest.SkipTest('Set HORUS_TEST_NEW_NGINX to the pinned official binary')
        cls.temp = tempfile.TemporaryDirectory(); cls.root = pathlib.Path(cls.temp.name)
        for name, ip in [('good', '127.0.0.1'), ('wrong', '127.0.0.2')]:
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=unrelated.example', '-addext', 'subjectAltName=IP:' + ip, '-keyout', str(cls.root / (name + '.key')), '-out', str(cls.root / (name + '.crt'))], check=True, capture_output=True)

    @classmethod
    def tearDownClass(cls):
        cls.temp.cleanup()

    def proxy(self, certificate='good', trust='good'):
        server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Backend)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(str(self.root / (certificate + '.crt')), str(self.root / (certificate + '.key')))
        server.socket = context.wrap_socket(server.socket, server_side=True)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        self.addCleanup(server.server_close); self.addCleanup(server.shutdown)
        with socket.socket() as available:
            available.bind(('127.0.0.1', 0)); port = available.getsockname()[1]
        folder = self.root / self._testMethodName; folder.mkdir()
        paths = ''.join(f'{key}_temp_path {folder}/{key};\n' for key in ['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'])
        config = folder / 'nginx.conf'
        config.write_text(f'user {pwd.getpwuid(os.geteuid()).pw_name};\ndaemon off;\npid {folder}/pid;\nerror_log {folder}/error.log;\nevents {{}}\nhttp {{ access_log off;\n{paths}server {{ listen 127.0.0.1:{port}; location / {{ proxy_pass https://127.0.0.1:{server.server_port}; proxy_ssl_verify on; proxy_ssl_name 127.0.0.1; proxy_ssl_trusted_certificate {self.root}/{trust}.crt; }} }} }}')
        process = subprocess.Popen([self.binary, '-p', str(folder), '-c', str(config)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(process.wait); self.addCleanup(process.terminate)
        client = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        for _ in range(80):
            try:
                with client.open(f'http://127.0.0.1:{port}/', timeout=2) as response:
                    return response.status, response.read()
            except urllib.error.HTTPError as error:
                return error.code, error.read()
            except urllib.error.URLError:
                if process.poll() is not None:
                    self.fail((folder / 'error.log').read_text())
                time.sleep(.05)
        self.fail('nginx did not start')

    def test_ip_san_without_matching_common_name(self):
        self.assertEqual(self.proxy(), (200, b'verified IP backend'))

    def test_wrong_ip_is_refused(self):
        self.assertEqual(self.proxy('wrong', 'wrong')[0], 502)

    def test_untrusted_certificate_is_refused(self):
        self.assertEqual(self.proxy('good', 'wrong')[0], 502)


if __name__ == '__main__':
    unittest.main()
