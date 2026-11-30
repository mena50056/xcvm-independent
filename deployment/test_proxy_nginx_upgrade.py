"""Opt-in real systemd live upgrade with an open streaming connection."""
import http.server
import json
import os
import pathlib
import shutil
import socket
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.request

from proxy_nginx_upgrade import upgrade


class Stream(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(200); self.end_headers()
        try:
            while True:
                self.wfile.write((b'G' + b'x' * 187) * 100); self.wfile.flush(); time.sleep(.05)
        except OSError:
            pass
    def log_message(self, *args):
        pass


@unittest.skipUnless(os.environ.get('HORUS_SYSTEMD_QA') == '1' and os.geteuid() == 0, 'Opt in on an isolated systemd test host')
class LiveUpgrade(unittest.TestCase):
    def test_systemd_handoff_keeps_existing_stream_and_serves_new_connections(self):
        with tempfile.TemporaryDirectory(prefix='horus-upgrade-') as temporary:
            root = pathlib.Path(temporary)
            for directory in ['run', 'legacy', 'bin']:
                (root / directory).mkdir()
            legacy = root / 'legacy/nginx'
            shutil.copy2(os.environ['HORUS_TEST_OLD_NGINX'], legacy)
            (root / 'bin/nginx').symlink_to(os.environ['HORUS_TEST_NEW_NGINX'])
            backend = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Stream)
            backend.daemon_threads = True
            threading.Thread(target=backend.serve_forever, daemon=True).start()
            with socket.socket() as available:
                available.bind(('127.0.0.1', 0)); port = available.getsockname()[1]
            paths = ''.join(f'{name}_temp_path {root}/{name};\n' for name in ['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'])
            config = root / 'nginx.conf'
            config.write_text(f'user root;\npid {root}/run/nginx.pid;\nerror_log {root}/error.log;\nevents {{}}\nhttp {{ access_log off;\n{paths}server {{ listen 127.0.0.1:{port}; location /version {{ return 200 "$nginx_version"; }} location /stream {{ proxy_buffering off; proxy_read_timeout 10s; proxy_pass http://127.0.0.1:{backend.server_port}; }} }} }}')
            unit = 'horus-tls-upgrade-qa-' + str(os.getpid()) + '.service'
            unitpath = pathlib.Path('/etc/systemd/system') / unit
            unitpath.write_text(f'[Unit]\nDescription=Isolated Horus nginx upgrade test\n[Service]\nType=forking\nPIDFile={root}/run/nginx.pid\nExecStart={legacy} -c {config}\nExecStop=/bin/kill -QUIT $MAINPID\nRestart=on-failure\nTimeoutStopSec=10\n')
            client = urllib.request.build_opener(urllib.request.ProxyHandler({}))
            response = None
            try:
                subprocess.run(['systemctl', 'daemon-reload'], check=True)
                subprocess.run(['systemctl', 'start', unit], check=True)
                response = client.open(f'http://127.0.0.1:{port}/stream', timeout=10)
                self.assertEqual(response.read(18800), (b'G' + b'x' * 187) * 100)
                result = upgrade(root, unit, legacy)
                self.assertEqual(response.read(18800), (b'G' + b'x' * 187) * 100)
                with client.open(f'http://127.0.0.1:{port}/version', timeout=5) as version:
                    self.assertEqual(version.read(), b'1.31.10')
                self.assertTrue(pathlib.Path('/proc/' + str(result['old_master'])).exists(), 'Old viewer must be allowed to drain')
                self.assertEqual(subprocess.check_output(['systemctl', 'show', unit, '-p', 'MainPID', '--value'], text=True).strip(), str(result['new_master']))
                response.close(); response = None
                self.assertEqual(subprocess.check_output(['systemctl', 'is-active', unit], text=True).strip(), 'active')
                self.assertTrue(result['distro_binary_preserved'])
                print(json.dumps({'continuous_stream_survived': True, 'new_connections_version': '1.31.10', 'systemd_handoff': True}), flush=True)
            finally:
                if response: response.close()
                backend.shutdown(); backend.server_close()
                subprocess.run(['systemctl', 'stop', unit], check=False)
                unitpath.unlink(missing_ok=True)
                dropin = pathlib.Path('/etc/systemd/system') / (unit + '.d/20-horus-managed-nginx.conf')
                dropin.unlink(missing_ok=True)
                if dropin.parent.exists(): dropin.parent.rmdir()
                subprocess.run(['systemctl', 'daemon-reload'], check=True)


if __name__ == '__main__':
    unittest.main()
