"""Real cURL/TLS HTTP/1.1 reuse on loopback, with no provider/Internet access.

Run: sudo unshare --net -- python3 tests/catalog-mirror-keepalive.py
The production resolver has no transport hook. Test-only namespaced wrappers add
the fixture CA/CONNECT_TO/empty proxy; all normal TLS/security options stay real.
"""
import http.server
import json
import os
from pathlib import Path
import socket
import ssl
import subprocess
import tempfile
import threading
import urllib.parse

ROOT = Path(__file__).resolve().parents[1]
PHP = r'''<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror {
    final class LocalTLS {
        public static int $inits = 0;
        public static int $resets = 0;
        public static int $closes = 0;
        public static array $handles = [];
        public static array $connections = [];
        public static array $callbacks = [];
    }
    function curl_init(): \CurlHandle|false { LocalTLS::$inits++; return \curl_init(); }
    function curl_setopt_array(\CurlHandle $handle, array $options): bool {
        if ($options === [CURLOPT_HEADERFUNCTION => null, CURLOPT_WRITEFUNCTION => null]) {
            return \curl_setopt_array($handle, $options);
        }
        $url = parse_url($options[CURLOPT_URL]);
        if (($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== 'api.themoviedb.org'
            || ($url['port'] ?? 443) !== 443 || !str_starts_with($url['path'] ?? '', '/3/movie/')
            || ($options[CURLOPT_PROTOCOLS] ?? null) !== CURLPROTO_HTTPS || ($options[CURLOPT_SSL_VERIFYPEER] ?? null) !== true
            || ($options[CURLOPT_SSL_VERIFYHOST] ?? null) !== 2 || ($options[CURLOPT_FOLLOWLOCATION] ?? null) !== false) {
            throw new \RuntimeException('PRODUCTION_TLS_POLICY_CHANGED');
        }
        LocalTLS::$callbacks = [\WeakReference::create($options[CURLOPT_HEADERFUNCTION]), \WeakReference::create($options[CURLOPT_WRITEFUNCTION])];
        // Only the test process routes the unmodified production URL to its
        // own private namespace listener and trusts the fixture certificate.
        $options[CURLOPT_CAINFO] = getenv('HORUS_TMDB_TLS_FIXTURE_CA');
        $options[CURLOPT_CONNECT_TO] = ['api.themoviedb.org:443:127.0.0.1:' . getenv('HORUS_TMDB_TLS_FIXTURE_PORT')];
        $options[CURLOPT_PROXY] = '';
        return \curl_setopt_array($handle, $options);
    }
    function curl_exec(\CurlHandle $handle): bool|string {
        LocalTLS::$handles[] = spl_object_id($handle);
        $result = \curl_exec($handle);
        LocalTLS::$connections[] = \curl_getinfo($handle, CURLINFO_NUM_CONNECTS);
        return $result;
    }
    function curl_getinfo(\CurlHandle $handle, int $option): mixed { return \curl_getinfo($handle, $option); }
    function curl_reset(\CurlHandle $handle): void { LocalTLS::$resets++; \curl_reset($handle); }
    function curl_close(\CurlHandle $handle): void { LocalTLS::$closes++; \curl_close($handle); }
}
namespace {
    require $argv[1] . '/panel/src/Domain/External/Mirror/TmdbArtwork.php';
    use XcVm\Domain\External\Mirror\TmdbArtwork;
    use XcVm\Domain\External\Mirror\LocalTLS;
    function need(bool $ok, string $code): void { if (!$ok) throw new RuntimeException($code); }
    $resolver = new TmdbArtwork(null, ['tmdb_api_key' => 'LOCAL_FIXTURE_ONLY', 'tmdb_language' => 'en-US']);
    $first = $resolver->resolve('movie', ['name' => 'Fixture One', 'tmdb_id' => 11]);
    $second = $resolver->resolve('movie', ['name' => 'Fixture Two', 'tmdb_id' => 12]);
    need($first['state'] === 'matched' && $second['state'] === 'matched'
        && $first['poster'] === 'https://image.tmdb.org/t/p/w500/fixture11.jpg'
        && $second['poster'] === 'https://image.tmdb.org/t/p/w500/fixture12.jpg', 'REAL_TLS_DISTINCT_RESPONSE_FAILED');
    need(LocalTLS::$inits === 1 && count(array_unique(LocalTLS::$handles)) === 1
        && LocalTLS::$connections === [1, 0] && LocalTLS::$resets === 2, 'REAL_TLS_CONNECTION_NOT_REUSED');
    need(LocalTLS::$callbacks[0]->get() === null && LocalTLS::$callbacks[1]->get() === null, 'CALLBACKS_NOT_RELEASED');
    need($resolver->deferredUntil() === null && !$resolver->authenticationFailed(), 'RESPONSE_STATE_LEAK');
    need($resolver->resolve('movie', ['name' => 'Fixture One', 'tmdb_id' => 11]) === $first
        && count(LocalTLS::$connections) === 2, 'CACHE_HIT_MADE_NETWORK_REQUEST');
    unset($resolver);gc_collect_cycles();need(LocalTLS::$closes === 1, 'OWNED_HANDLE_NOT_RELEASED');
    echo json_encode(['accepted' => true, 'real_TLS_verified' => true, 'HTTP_requests' => 2,
        'distinct_uncached_paths' => 2, 'handle_initializations' => LocalTLS::$inits,
        'new_connections_per_request' => LocalTLS::$connections, 'resets' => LocalTLS::$resets,
        'closes' => LocalTLS::$closes, 'cache_hit_no_request' => true, 'callback_references_released' => true], JSON_THROW_ON_ERROR);
}
'''


def need(ok, code):
    if not ok:
        raise RuntimeError(code)


def main():
    need(os.geteuid() == 0, 'PRIVATE_NETWORK_NAMESPACE_ROOT_REQUIRED')
    need(os.readlink('/proc/self/ns/net') != os.readlink('/proc/1/ns/net'), 'EXPLICIT_PRIVATE_NETWORK_NAMESPACE_REQUIRED')
    need({name for _, name in socket.if_nameindex()} == {'lo'}, 'ONLY_LOOPBACK_INTERFACE_ALLOWED')
    subprocess.run(['ip', 'link', 'set', 'lo', 'up'], check=True, capture_output=True, timeout=5)
    accepted = []
    requests = []
    server_names = []

    class Server(http.server.ThreadingHTTPServer):
        daemon_threads = True
        block_on_close = False

        def get_request(self):
            connection, address = super().get_request()
            need(address[0] == '127.0.0.1', 'NON_LOOPBACK_CONNECTION')
            accepted.append(True)
            return connection, address

    class Handler(http.server.BaseHTTPRequestHandler):
        protocol_version = 'HTTP/1.1'

        def log_message(self, *_args):
            pass

        def do_GET(self):
            path = urllib.parse.urlsplit(self.path).path
            requests.append(path)
            identity = {'/3/movie/11': (11, 'Fixture One'), '/3/movie/12': (12, 'Fixture Two')}.get(path)
            if identity is None:
                self.send_error(404)
                return
            identity, title = identity
            body = json.dumps({'id': identity, 'title': title, 'release_date': '2020-01-01',
                               'poster_path': '/fixture' + str(identity) + '.jpg'}).encode()
            self.send_response(200)
            self.send_header('Content-Type', 'application/json')
            self.send_header('Content-Length', str(len(body)))
            self.send_header('Connection', 'keep-alive')
            if identity == 11:
                self.send_header('Retry-After', '111')
            self.end_headers()
            self.wfile.write(body)

    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix='tmdb-keepalive-', dir='/dev/shm') as directory:
        work = Path(directory)
        key, certificate = work / 'fixture.key', work / 'fixture.crt'
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                        '-subj', '/CN=api.themoviedb.org', '-addext', 'subjectAltName=DNS:api.themoviedb.org',
                        '-keyout', str(key), '-out', str(certificate)], check=True, capture_output=True, timeout=15)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(str(certificate), str(key))
        context.set_alpn_protocols(['http/1.1'])
        context.set_servername_callback(lambda _socket, name, _context: server_names.append(name))
        server = Server(('127.0.0.1', 0), Handler)
        server.socket = context.wrap_socket(server.socket, server_side=True)
        port = server.server_address[1]
        thread = threading.Thread(target=server.serve_forever, kwargs={'poll_interval': .05}, daemon=True)
        script = work / 'fixture.php'
        script.write_text(PHP, encoding='utf-8')
        env = dict(os.environ, HORUS_TMDB_TLS_FIXTURE_CA=str(certificate), HORUS_TMDB_TLS_FIXTURE_PORT=str(port))
        thread.start()
        try:
            result = subprocess.run(['php', '-d', 'auto_prepend_file=', '-d', 'auto_append_file=',
                                     str(script), str(ROOT)], env=env, text=True, capture_output=True, timeout=20)
            need(result.returncode == 0, 'REAL_TLS_RESOLVER_FIXTURE_FAILED')
            report = json.loads(result.stdout)
            need(report['accepted'] is True, 'REAL_TLS_FIXTURE_NOT_ACCEPTED')
            need(requests == ['/3/movie/11', '/3/movie/12'] and len(accepted) == 1, 'SERVER_TCP_CONNECTION_COUNT_MISMATCH')
            need(server_names == ['api.themoviedb.org'], 'ORIGINAL_HOST_TLS_SNI_REQUIRED')
            need({name for _, name in socket.if_nameindex()} == {'lo'}, 'PRIVATE_NETWORK_INTERFACE_CHANGED')
            report.update({'server_accepted_TCP_connections': len(accepted), 'server_distinct_paths': requests,
                           'private_network_namespace': True, 'loopback_only': True,
                           'provider_or_external_requests': 0, 'database_or_production_access': False})
            print(json.dumps(report))
        finally:
            server.shutdown()
            server.server_close()
            thread.join(timeout=2)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print(json.dumps({'accepted': False, 'code': str(error) if isinstance(error, RuntimeError) else type(error).__name__,
                          'provider_or_external_requests': 0}))
        raise SystemExit(1)
