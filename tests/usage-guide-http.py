"""Exercise the real contextual-manual HTTP routes with isolated session fixtures.

No production connection, database, account or business mutation is involved.
The harness supplies the globals normally established by each scope bootstrap;
the real router, permission classes, reader and controller enforce the boundary.
"""
import http.cookiejar
import json
import pathlib
import re
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parents[1]
HARNESS = r'''<?php
declare(strict_types=1);
session_save_path(__DIR__.'/sessions');
session_start();
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/signin') {
    $_SESSION = ['fixture_role' => (string)($_GET['role'] ?? '')];
    session_regenerate_id(true);
    echo 'fixture session';
    exit;
}
$source = __SOURCE__;
foreach (['Core/Http/RequestManager.php', 'Core/Http/Router.php',
          'Core/Auth/Authorization.php', 'Core/Auth/PageAuthorization.php',
          'Core/Documentation/GuideAccess.php', 'Core/Documentation/UsageGuide.php',
          'Public/Controllers/UsageGuideController.php'] as $file) {
    require $source.'/'.$file;
}
if (str_starts_with($path, '/assets/')) {
    require __STATIC_ASSETS__;
    HorusStaticAssets::serve($source.'/Public/assets/admin', substr($path, strlen('/assets/')));
    exit;
}
if (!preg_match('~^/(admin|reseller|player|player_v2)/usage_guide(?:\.php)?$~D', $path, $match)) {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}
$scope = $match[1]; // Fixed entry point, never a query-supplied scope or role.
$role = $_SESSION['fixture_role'] ?? '';
unset($_SESSION['hash'], $_SESSION['reseller'], $_SESSION['phash']);
$rUserInfo = [];
$rPermissions = [];
$rAdminUserInfo = [];
$db = new class {
    public function __call(string $name, array $arguments): never {
        file_put_contents(__DIR__.'/unexpected-database-call', $name);
        throw new RuntimeException('A usage-guide request must never query a database');
    }
};
if (in_array($role, ['full-admin', 'movies-admin', 'edit-movies-admin', 'admin-without-session'], true)) {
    $rUserInfo = ['id' => 7, 'member_group_id' => $role === 'full-admin' ? 1 : 2];
    $advanced = $role === 'full-admin' ? [] : ['movies'];
    if ($role === 'edit-movies-admin') $advanced[] = 'edit_movie';
    $rPermissions = ['is_admin' => 1, 'is_reseller' => 0, 'advanced' => $advanced];
    if ($role !== 'admin-without-session') $_SESSION['hash'] = 'fixture-admin-session';
} elseif ($role === 'limited-reseller') {
    $rUserInfo = ['id' => 8, 'member_group_id' => 3];
    $rPermissions = ['is_admin' => 0, 'is_reseller' => 1, 'create_line' => 1,
        'create_sub_resellers' => 0, 'create_mag' => 0, 'create_enigma' => 0,
        'can_view_vod' => 0, 'reseller_client_connection_logs' => 0];
    $_SESSION['reseller'] = 'fixture-reseller-session';
} elseif (in_array($role, ['player', 'expired-player', 'disabled-player',
                         'admin-disabled-player', 'player-without-session'], true)) {
    $rUserInfo = ['id' => 9, 'enabled' => $role === 'disabled-player' ? 0 : 1,
        'admin_enabled' => $role === 'admin-disabled-player' ? 0 : 1,
        'exp_date' => $role === 'expired-player' ? time() - 60 : time() + 3600];
    if ($role !== 'player-without-session') $_SESSION['phash'] = 'fixture-player-session';
}
\XcVm\Core\Http\RequestManager::set($_GET);
$router = \XcVm\Core\Http\Router::getInstance();
require $source.'/Public/routes/'.$scope.'.php';
if (!$router->dispatch('usage_guide', $_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
}
'''


class UsageGuideHTTP(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not shutil.which('php'):
            raise unittest.SkipTest('PHP CLI is required')
        cls.temporary = tempfile.TemporaryDirectory(prefix='usage-guide-http-')
        cls.path = pathlib.Path(cls.temporary.name)
        (cls.path / 'sessions').mkdir(mode=0o700)
        code = HARNESS.replace('__SOURCE__', json.dumps(str(ROOT / 'panel/src')))
        code = code.replace('__STATIC_ASSETS__', json.dumps(str(ROOT / 'runtime/StaticAssets.php')))
        router = cls.path / 'router.php'
        router.write_text(code, encoding='utf-8')
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', 0))
            port = listener.getsockname()[1]
        cls.base = f'http://127.0.0.1:{port}'
        cls.log = (cls.path / 'php.log').open('wb')
        cls.process = subprocess.Popen(
            ['php', '-d', 'display_errors=0', '-d', 'log_errors=1',
             '-S', f'127.0.0.1:{port}', str(router)], stdout=cls.log, stderr=cls.log,
        )
        cls.addClassCleanup(cls.cleanup_server)
        for _ in range(80):
            if cls.process.poll() is not None:
                raise AssertionError('Fixture PHP server exited before starting')
            try:
                with socket.create_connection(('127.0.0.1', port), timeout=.1):
                    break
            except OSError:
                time.sleep(.05)
        else:
            raise AssertionError('Fixture PHP server did not start')

    @classmethod
    def cleanup_server(cls):
        cls.process.terminate()
        cls.process.wait(timeout=5)
        cls.log.close()
        cls.temporary.cleanup()

    def tearDown(self):
        self.assertFalse((self.path / 'unexpected-database-call').exists(),
                         'A manual request touched the database sentinel')

    def client(self, role=None):
        client = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        if role is not None:
            with client.open(self.base + '/signin?' + urllib.parse.urlencode({'role': role}), timeout=5) as response:
                response.read()
        return client

    def request(self, scope='admin', role='full-admin', query=None, expected=200, client=None):
        address = self.base + '/' + scope + '/usage_guide'
        if query:
            address += '?' + urllib.parse.urlencode(query)
        try:
            response = (client or self.client(role)).open(address, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            self.assertEqual(response.status, expected, address)
            self.assertIn('no-store', response.headers.get('Cache-Control', ''))
            self.assertEqual(response.headers.get_content_type(), 'application/json')
            self.assertEqual(response.headers.get('X-Content-Type-Options'), 'nosniff')
            payload = json.load(response)
        return payload

    def assert_catalog(self, payload, scope):
        pages = payload['pages']
        self.assertGreater(len(pages), 0, 'Generate the protected manual catalog before running this test')
        ids = {page['id'] for page in pages}
        self.assertEqual(len(ids), len(pages))
        for page in pages:
            self.assertEqual(page['scope'], scope)
            self.assertTrue(page['id'].startswith(scope + ':'))
            self.assertNotIn('sources', page)
            self.assertTrue(set(page.get('related', [])) <= ids)
        return ids

    def test_full_admin_receives_only_admin_articles_with_procedures(self):
        payload = self.request()
        ids = self.assert_catalog(payload, 'admin')
        self.assertTrue({'admin:dashboard', 'admin:movies', 'admin:movie', 'admin:settings', 'admin:catalog_mirror'} <= ids)
        movie = next(page for page in payload['pages'] if page['id'] == 'admin:movie')
        self.assertGreater(len(movie['fields']), 0)
        self.assertGreater(len(movie['actions']), 0)
        self.assertNotIn('restricted', movie)
        settings = next(page for page in payload['pages'] if page['id'] == 'admin:settings')
        self.assertGreaterEqual(len(settings['fields']), 382)
        keep = next(field for field in settings['fields'] if field['name'].startswith('keep_activity '))
        self.assertIn('الافتراضي الفعلي', keep['description'])
        self.assertIn('المقترح لنمط تشغيلك', keep['description'])
        self.assertNotIn('panel/src/', keep['description'])

    def test_limited_admin_list_permission_does_not_publish_mutation_or_settings_articles(self):
        payload = self.request(role='movies-admin')
        ids = self.assert_catalog(payload, 'admin')
        self.assertIn('admin:movies', ids)
        self.assertTrue({'admin:movie', 'admin:movie_mass', 'admin:settings', 'admin:catalog_mirror', 'admin:independent_updates'}.isdisjoint(ids))
        for page in payload['pages']:
            self.assertTrue(page['restricted'])
            self.assertEqual(page['fields'], [])
            self.assertEqual(page['actions'], [])
        for topic in ['admin:movie', 'admin:settings', 'admin:catalog_mirror', 'manager:security', 'client:main']:
            payload = self.request(role='movies-admin', query={'topic': topic}, expected=404)
            self.assertEqual(payload, {'error': 'GUIDE_NOT_FOUND'})

    def test_edit_only_admin_cannot_increase_permission_via_import_or_id_parameters(self):
        plain = self.request(role='edit-movies-admin')
        forged = self.request(role='edit-movies-admin', query={'scope': 'manager', 'id': 1, 'import': 1, 'role': 'full-admin'})
        self.assertEqual(plain, forged)
        self.assertIn('admin:movie', self.assert_catalog(plain, 'admin'))
        movie = next(page for page in plain['pages'] if page['id'] == 'admin:movie')
        self.assertEqual(movie['fields'], [])
        self.assertEqual(movie['actions'], [])

    def test_reseller_uses_its_flags_and_cannot_read_another_scope(self):
        payload = self.request(scope='reseller', role='limited-reseller', query={'scope': 'admin'})
        ids = self.assert_catalog(payload, 'reseller')
        self.assertTrue({'reseller:lines', 'reseller:line'} <= ids)
        self.assertTrue({'reseller:users', 'reseller:mags', 'reseller:enigmas', 'reseller:movies', 'reseller:live_connections'}.isdisjoint(ids))
        for page in payload['pages']:
            self.assertTrue(page['restricted'])
            self.assertEqual(page['actions'], [])
        for topic in ['admin:movies', 'reseller:users', 'reseller:movies', 'manager:panels']:
            self.request(scope='reseller', role='limited-reseller', query={'topic': topic}, expected=404)
        self.request(scope='admin', role='limited-reseller', expected=401)

    def test_both_players_receive_only_their_own_viewer_guide(self):
        for scope in ['player', 'player_v2']:
            payload = self.request(scope=scope, role='player', query={'scope': 'admin'})
            ids = self.assert_catalog(payload, scope)
            self.assertTrue({scope + ':live', scope + ':movies', scope + ':profile'} <= ids)
            self.assertNotIn(scope + ':login', ids)
            for topic in ['admin:settings', 'reseller:lines', 'client:main', 'manager:security']:
                self.request(scope=scope, role='player', query={'topic': topic}, expected=404)
        self.request(scope='admin', role='player', expected=401)
        self.request(scope='reseller', role='player', expected=401)

    def test_expired_disabled_missing_session_and_anonymous_are_rejected_without_content(self):
        cases = [(scope, role) for scope in ['player', 'player_v2']
                 for role in [None, 'expired-player', 'disabled-player', 'admin-disabled-player', 'player-without-session']]
        cases += [('admin', None), ('admin', 'admin-without-session'), ('reseller', None)]
        for scope, role in cases:
            with self.subTest(scope=scope, role=role):
                payload = self.request(scope=scope, role=role, expected=401)
                self.assertEqual(payload, {'error': 'AUTH_REQUIRED'})

    def test_unknown_and_malformed_topics_fail_without_returning_the_catalog(self):
        for query in [{'topic': 'admin:unknown'}, {'topic[]': 'admin:movies'},
                      {'topic': '../../resources/manual/pages/admin-content.json'},
                      {'topic': 'player_v2:movies'}]:
            with self.subTest(query=query):
                self.assertEqual(self.request(query=query, expected=404), {'error': 'GUIDE_NOT_FOUND'})

    def test_protected_catalog_cannot_be_downloaded_through_public_static_assets(self):
        filename = 'admin-content.json'
        self.assertTrue((ROOT / 'panel/src/resources/manual/pages' / filename).is_file())
        for relative in [
            '/resources/manual/pages/' + filename,
            '/assets/%2e%2e/%2e%2e/%2e%2e/resources/manual/pages/' + filename,
            '/assets/%2f..%2f..%2f..%2fresources%2fmanual%2fpages%2f' + filename,
            '/assets/xcvm/manual/pages/' + filename,
        ]:
            with self.subTest(relative=relative):
                with self.assertRaises(urllib.error.HTTPError) as error:
                    self.client().open(self.base + relative, timeout=5)
                self.assertEqual(error.exception.code, 404)
                self.assertNotIn(b'"pages"', error.exception.read())

    def test_all_four_GET_routes_use_the_normal_authenticated_scope_bootstrap(self):
        index = (ROOT / 'panel/src/Public/index.php').read_text(encoding='utf-8')
        bypasses = re.findall(r'\$noBootstrapPages\s*=\s*\[(.*?)\];', index, re.S)
        self.assertGreater(len(bypasses), 0)
        for bypass in bypasses:
            self.assertNotIn('usage_guide', re.findall(r"'([^']+)'", bypass))
        self.assertIn('ScopeBootstrapFactory::create($scope)->boot();', index)
        for scope, method in [('admin', 'admin'), ('reseller', 'reseller'),
                              ('player', 'player'), ('player_v2', 'playerV2')]:
            routes = (ROOT / 'panel/src/Public/routes' / (scope + '.php')).read_text(encoding='utf-8')
            self.assertRegex(routes, r"\$router->get\('usage_guide',\s*\[\\XcVm\\Public\\Controllers\\UsageGuideController::class,\s*'" + method + r"'\]\)")


if __name__ == '__main__':
    unittest.main()
