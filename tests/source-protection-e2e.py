"""Actual PHP -> protected FFmpeg/FFprobe interop on synthetic localhost media.

No application boot, external source, account, database, or production access.
The control inputs deliberately contain canaries; output contains counts only.
"""
import argparse
import collections
import hashlib
import http.server
from http.cookies import SimpleCookie
import json
import os
import pathlib
import secrets
import subprocess
import tempfile
import threading
import time
import urllib.parse

ROOT = pathlib.Path(__file__).resolve().parents[1]
PHP_SEAL = r'''
require $argv[1];
$data = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$token = \XcVm\Streaming\Codec\SourceProtection::seal($data['url'], $data['fetch'] ?? []);
echo json_encode(['token' => $token], JSON_THROW_ON_ERROR);
'''


def execute(arguments, *, env=None, stdin=None, timeout=45, cwd=None):
    result = subprocess.run(arguments, input=stdin, capture_output=True, env=env, timeout=timeout, cwd=cwd)
    if result.returncode:
        raise AssertionError('Synthetic media/tool command failed')
    return result


def seal(url, env, fetch):
    result = execute(['php', '-r', PHP_SEAL, str(ROOT / 'panel/src/Streaming/Codec/SourceProtection.php')],
                     env=env, stdin=json.dumps({'url': url, 'fetch': fetch}).encode('utf-8'))
    token = json.loads(result.stdout)['token']
    assert token.startswith('horus://v1/')
    assert url not in token
    return token


def packet_fingerprints(probe, media):
    result = execute([probe, '-v', 'quiet', '-show_packets', '-show_data_hash', 'sha256',
                      '-show_entries', 'packet=stream_index,data_hash', '-of', 'json', str(media)])
    packets = json.loads(result.stdout)['packets']
    return collections.Counter((p['stream_index'], p['data_hash']) for p in packets)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ffmpeg', required=True)
    parser.add_argument('--ffprobe', required=True)
    parser.add_argument('--baseline-ffmpeg', default='/usr/bin/ffmpeg')
    parser.add_argument('--baseline-ffprobe', default='/usr/bin/ffprobe')
    parser.add_argument('--receipt')
    parser.add_argument('--go', help='Optional Go executable for actual PHP -> native descriptor authentication')
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix='horus-interop-') as temporary:
        work = pathlib.Path(temporary)
        media = work / 'fixture.ts'
        execute([args.baseline_ffmpeg, '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=160x96:rate=12',
                 '-f', 'lavfi', '-i', 'sine=frequency=700:sample_rate=48000', '-t', '3',
                 '-c:v', 'mpeg2video', '-c:a', 'mp2', '-f', 'mpegts', str(media)])
        source_bytes = media.read_bytes()
        marker = 'ORIGIN_FIXTURE_' + secrets.token_hex(12)
        header_marker = 'HEADER_FIXTURE_' + secrets.token_hex(12)
        cookie_marker = 'COOKIE_FIXTURE_' + secrets.token_hex(12)
        agent_marker = 'AGENT_FIXTURE_' + secrets.token_hex(12)
        requests = []
        authentication_checks = []

        class Origin(http.server.BaseHTTPRequestHandler):
            protocol_version = 'HTTP/1.1'

            def log_message(self, *unused):
                pass

            def do_GET(self):
                query = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
                cookies = SimpleCookie(self.headers.get('Cookie', ''))
                cookie = cookies.get('horus_fixture_cookie')
                authentication_checks.append({'query': query.get('secret') == [marker],
                    'header': self.headers.get('X-Origin-Secret') == header_marker,
                    'cookie': bool(cookie and cookie.value == cookie_marker), 'agent': self.headers.get('User-Agent') == agent_marker})
                if (query.get('secret') != [marker] or self.headers.get('X-Origin-Secret') != header_marker
                        or not cookie or cookie.value != cookie_marker or self.headers.get('User-Agent') != agent_marker):
                    self.send_response(403)
                    self.send_header('Content-Length', '0')
                    self.end_headers()
                    return
                requests.append('authorized')
                data = source_bytes
                range_header = self.headers.get('Range', '')
                start = 0
                if range_header.startswith('bytes='):
                    start = int(range_header[6:].split('-', 1)[0])
                    if start >= len(data):
                        self.send_response(416)
                        self.send_header('Content-Length', '0')
                        self.end_headers()
                        return
                self.send_response(206 if range_header else 200)
                self.send_header('Content-Type', 'video/mp2t')
                self.send_header('Accept-Ranges', 'bytes')
                if range_header:
                    self.send_header('Content-Range', f'bytes {start}-{len(data)-1}/{len(data)}')
                self.send_header('Content-Length', str(len(data)-start))
                self.end_headers()
                try:
                    self.wfile.write(data[start:])
                except (BrokenPipeError, ConnectionResetError):
                    pass

        server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Origin)
        server.daemon_threads = True
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        authority = '127.0.0.1:' + str(server.server_port)
        url = 'http://' + authority + '/private-provider/fixture.ts?secret=' + marker
        fetch = {'headers': 'X-Origin-Secret: ' + header_marker + '\r\n', 'user_agent': agent_marker,
                 'cookies': 'horus_fixture_cookie=' + cookie_marker + '; path=/; domain=;'}
        canaries = [url.encode(), authority.encode(), marker.encode(), header_marker.encode(), cookie_marker.encode(), agent_marker.encode(), b'/private-provider/']
        checks = []
        tokens = []
        expected_packets = packet_fingerprints(args.baseline_ffprobe, media)
        try:
            for node in ['MAIN', 'LB']:
                keys = work / (node.lower() + '-keys')
                keys.mkdir(mode=0o700)
                value = secrets.token_bytes(32)
                kid = hashlib.sha256(value).hexdigest()[:16]
                (keys / (kid + '.key')).write_bytes(value)
                (keys / (kid + '.key')).chmod(0o600)
                (keys / 'active').write_text(kid + '\n', encoding='ascii')
                (keys / 'active').chmod(0o600)
                env = dict(os.environ, HORUS_SOURCE_KEY_DIR=str(keys))
                token = seal(url, env, fetch)
                tokens.append(token)
                assert seal(url, env, fetch) == token, 'Unchanged source must not create resync churn'
                if args.go:
                    vectors = work / (node.lower() + '-interop.json')
                    vectors.write_text(json.dumps([{'Token': token, 'URL': url, 'Headers': fetch['headers'],
                        'UserAgent': fetch['user_agent'], 'Cookie': fetch['cookies'], 'Proxy': ''}]), encoding='utf-8')
                    vectors.chmod(0o600)
                    native = execute([args.go, 'test', './internal/horussource', '-run', '^TestExternalProtectedDescriptor$', '-count=1'],
                        cwd=ROOT / 'native/fanout', env=dict(env, HORUS_INTEROP_FILE=str(vectors)), timeout=120)
                    assert all(secret not in native.stdout + native.stderr for secret in canaries)
                report = work / (node.lower() + '-ffprobe.log')
                probe_env = dict(env, FFREPORT='file=' + str(report) + ':level=48')
                try:
                    result = execute([args.ffprobe, '-report', '-loglevel', 'debug', '-show_format', '-show_streams', '-of', 'json', token], env=probe_env)
                except AssertionError as error:
                    raise AssertionError('Protected probe authentication failed: ' + json.dumps(authentication_checks)) from error
                document = json.loads(result.stdout)
                assert len(document['streams']) >= 2
                assert document['format'].get('filename') == token
                probe_output = result.stdout + result.stderr + (report.read_bytes() if report.exists() else b'')
                assert all(secret not in probe_output for secret in canaries), 'FFprobe output/report revealed protected input'

                target = work / (node.lower() + '-copy.ts')
                report = work / (node.lower() + '-ffmpeg.log')
                run_env = dict(env, FFREPORT='file=' + str(report) + ':level=48')
                command = [args.ffmpeg, '-report', '-loglevel', 'debug', '-re', '-i', token, '-map', '0', '-c', 'copy', '-f', 'mpegts', str(target)]
                process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=run_env)
                observed = False
                deadline = time.monotonic() + 8
                while process.poll() is None and time.monotonic() < deadline:
                    try:
                        argv = pathlib.Path(f'/proc/{process.pid}/cmdline').read_bytes()
                    except FileNotFoundError:
                        continue
                    assert all(secret not in argv for secret in canaries), 'Protected process arguments revealed source'
                    if b'horus://' in argv:
                        observed = True
                        break
                stdout, stderr = process.communicate(timeout=30)
                assert process.returncode == 0 and observed
                logs = stdout + stderr + (report.read_bytes() if report.exists() else b'')
                assert all(secret not in logs for secret in canaries), 'FFmpeg output/report revealed source'
                assert packet_fingerprints(args.baseline_ffprobe, target) == expected_packets, 'Copied media packets changed'

                token_parts = token.split('/')
                cipher = token_parts[4]
                token_parts[4] = ('A' if cipher[0] != 'A' else 'B') + cipher[1:]
                rejected = subprocess.run([args.ffprobe, '-loglevel', 'debug', '-show_format', '/'.join(token_parts)], env=env, capture_output=True, timeout=15)
                assert rejected.returncode != 0
                assert all(secret not in rejected.stdout + rejected.stderr for secret in canaries)
                checks.append({'node': node, 'PHP_engine_interop': True, 'opaque_process_arguments': True,
                               'FFprobe_metadata_safe': True, 'FFREPORT_safe': True,
                               'media_packets_unchanged': True, 'tampered_token_rejected': True,
                               'stable_ciphertext_cache': True, 'PHP_native_interop': bool(args.go)})
            assert tokens[0] != tokens[1], 'Nodes must use independent keys'
        finally:
            server.shutdown()
            server.server_close()
        receipt = {'accepted': True, 'production_access': False, 'checks': checks,
                   'independent_node_keys': True, 'authorized_local_origin_requests': len(requests)}
        if args.receipt:
            pathlib.Path(args.receipt).write_text(json.dumps(receipt, indent=2) + '\n', encoding='utf-8')
        print(json.dumps(receipt))


if __name__ == '__main__':
    main()
