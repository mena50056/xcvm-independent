"""Real HTTP cookies, multiworker PHP and native file-session race checks.

The actual hosted session helper, SessionStage, AdminScopeBootstrap, sanitizer,
and session-integrity guard run against synthetic, freshly read MAIN metadata.
No application server, database, SSH, or external network is contacted.
"""
import concurrent.futures
import http.client
import http.cookies
import json
import os
from pathlib import Path
import signal
import socket
import subprocess
import tempfile
import time
import unittest

ROOT=Path(__file__).resolve().parents[1]


class ReadSessionHTTP(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp=tempfile.TemporaryDirectory(prefix='horus-read-session-http-')
        cls.work=Path(cls.temp.name);(cls.work/'sessions').mkdir(mode=0o700)
        (cls.work/'bootstrap.php').write_text('<?php // Synthetic kernel is declared by the test router.\n')
        with socket.socket() as opened:
            opened.bind(('127.0.0.1',0));cls.port=opened.getsockname()[1]
        cls.log=(cls.work/'php.log').open('w')
        env=dict(os.environ,HORUS_SESSION_TEST_DIR=str(cls.work),PHP_CLI_SERVER_WORKERS='4')
        cls.process=subprocess.Popen(['php','-d','output_buffering=0','-d','display_errors=1','-S','127.0.0.1:'+str(cls.port),str(ROOT/'tests/read-only-admin-session-http-fixture.php')],env=env,stdout=cls.log,stderr=cls.log,start_new_session=True)
        for _ in range(50):
            try:
                with socket.create_connection(('127.0.0.1',cls.port),timeout=.1):break
            except OSError:time.sleep(.05)
        else:raise RuntimeError('LOOPBACK_PHP_NOT_READY')

    @classmethod
    def tearDownClass(cls):
        os.killpg(cls.process.pid,signal.SIGTERM);cls.process.wait(timeout=5);cls.log.close();cls.temp.cleanup()

    def setUp(self):
        self.tag='case-'+str(time.monotonic_ns());self.cookie=''
        status,data,headers,_=self.request('/seed')
        self.assertEqual(status,200);self.assertTrue(data['seeded'])
        jar=http.cookies.SimpleCookie()
        for key,value in headers:
            if key.lower()=='set-cookie':jar.load(value)
        self.sid=jar['PHPSESSID'].value
        self.cookie='PHPSESSID='+self.sid+'; lang=en; theme=0; hue=0'
        text=next(v.lower() for k,v in headers if k.lower()=='set-cookie' and v.startswith('PHPSESSID='))
        for expected in ['secure','httponly','samesite=strict']:self.assertIn(expected,text)

    def request(self,path,extra=None,method='GET',body=None,cookie=None):
        headers={'Cookie':self.cookie if cookie is None else cookie,'X-Fixture-Tag':self.tag,'X-Requested-With':'XMLHttpRequest'}
        headers.update(extra or {})
        if body is not None:headers['Content-Type']='application/x-www-form-urlencoded'
        start=time.monotonic();connection=http.client.HTTPConnection('127.0.0.1',self.port,timeout=8)
        connection.request(method,path,body=body,headers=headers);response=connection.getresponse();raw=response.read();elapsed=time.monotonic()-start
        output_headers=response.getheaders();status=response.status;connection.close()
        try:data=json.loads(raw) if raw else {}
        except json.JSONDecodeError:raise AssertionError('Unexpected fixture response: '+raw.decode(errors='replace'))
        return status,data,output_headers,elapsed

    def wait_ready(self,tag=None):
        marker=self.work/('ready-'+(tag or self.tag));deadline=time.monotonic()+3
        while not marker.exists():
            if time.monotonic()>deadline:raise AssertionError('READ_DID_NOT_REACH_KERNEL')
            time.sleep(.005)
        return json.loads(marker.read_text())

    def no_session_cookie(self,headers):
        self.assertFalse(any(k.lower()=='set-cookie' and v.startswith('PHPSESSID=') for k,v in headers))

    def inspect(self,cookie=None):return self.request('/inspect',cookie=cookie)[1]

    def race(self,operation,path='/streams',extra=None):
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            pending=pool.submit(self.request,path,dict({'X-Fixture-Delay':'650'},**(extra or {})))
            self.assertFalse(self.wait_ready()['locked'])
            status,written,write_headers,elapsed=self.request('/write?operation='+operation)
            self.assertEqual(status,200);self.assertLess(elapsed,.45,'Writer waited for the simulated WAN bootstrap')
            result=pending.result(timeout=5)
        self.no_session_cookie(result[2]);return result,written,write_headers

    def test_concurrent_preferences_csrf_and_module_writer_merge(self):
        (status,result,headers,_),_,_=self.race('prefs')
        self.assertEqual(status,200);self.assertTrue(result['accepted']);self.assertTrue(result['module_active']);self.assertTrue(result['managed'])
        self.assertEqual(result['csrf'],'new-token');self.assertEqual(result['prefs']['theme'],'dark')
        after=self.inspect();self.assertEqual(after['module_csrf'],'module-token');self.assertEqual(after['unrelated'],'retained')
        self.assertEqual(after['prefs']['nested'],'&#46;&#46;/newvalue');self.assertEqual(str(after['reseller']),'77');self.assertEqual(after['rverify'],'other-scope-proof')

    def test_two_overlapping_reads_survive_integer_to_string_sanitization(self):
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            a=pool.submit(self.request,'/streams',{'X-Fixture-Delay':'500','X-Fixture-Tag':self.tag+'-a'})
            b=pool.submit(self.request,'/streams',{'X-Fixture-Delay':'700','X-Fixture-Tag':self.tag+'-b'})
            self.assertFalse(self.wait_ready(self.tag+'-a')['locked']);self.assertFalse(self.wait_ready(self.tag+'-b')['locked'])
            for pending in [a,b]:
                status,result,headers,_=pending.result(timeout=5);self.assertEqual(status,200);self.assertTrue(result['accepted']);self.no_session_cookie(headers)
        self.assertEqual(self.inspect()['hash'],'9');self.assertEqual(self.inspect()['code'],'123')
        # Repeat once the stored tuple is already canonical strings.
        self.tag+='-strings';status,result,_,_=self.request('/streams');self.assertEqual(status,200);self.assertTrue(result['accepted'])

    def test_auth_revocation_and_expiry_are_fresh(self):
        for operation in ['password','disabled','permissions','missing','expired','strict-ip']:
            with self.subTest(operation=operation):
                self.setUp();(status,result,_,_),_,_=self.race(operation)
                self.assertFalse(result.get('accepted',False));self.assertIn(status,[200,302,401])
                after=self.inspect();self.assertNotIn('hash',after);self.assertEqual(after['csrf'],'new-token');self.assertEqual(str(after['reseller']),'77')
                reads=(self.work/('fresh-'+self.tag)).read_text();self.assertIn('user',reads)

    def test_logout_code_rotation_and_deleted_sid_never_resurrect(self):
        for operation in ['logout','code','rotate','delete']:
            with self.subTest(operation=operation):
                self.setUp();(status,result,headers,_),written,writer_headers=self.race(operation)
                self.assertFalse(result.get('accepted',False));self.no_session_cookie(headers)
                if operation in ['rotate','delete']:self.assertFalse((self.work/'sessions'/('sess_'+self.sid)).exists())
                if operation=='rotate':
                    current=self.inspect('PHPSESSID='+written['sid']);self.assertEqual(current['hash'],19);self.assertEqual(current['verify'],'new-login-proof')
                elif operation=='code':self.assertEqual(self.inspect()['code'],'new-code')
                elif operation=='logout':self.assertNotIn('hash',self.inspect())

    def test_relaxed_ip_preserves_newer_ip(self):
        (status,result,_,_),_,_=self.race('ip',extra={'X-Fixture-IP':'192.0.2.12'})
        self.assertEqual(status,200);self.assertEqual(result['ip'],'192.0.2.11');self.assertEqual(self.inspect()['ip'],'192.0.2.11')

    def test_flushed_late_clear_and_backend_expiry_persist_admin_keys_only(self):
        for mode in ['clear','backend']:
            with self.subTest(mode=mode):
                self.setUp();status,result,headers,_=self.request('/table?id=streams',{'X-Fixture-Late':mode})
                self.assertIn(status,[200,401]);self.no_session_cookie(headers)
                after=self.inspect();self.assertNotIn('hash',after);self.assertNotIn('verify',after)
                self.assertEqual(after['csrf'],'old-token');self.assertEqual(after['module_csrf'],'module-token');self.assertEqual(str(after['reseller']),'77')

    def test_delayed_old_response_cannot_clear_or_replace_new_login(self):
        for mode in ['clear','backend']:
            with self.subTest(mode=mode):
                self.setUp()
                with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                    pending=pool.submit(self.request,'/table?id=streams',{'X-Fixture-Late':mode,'X-Fixture-Late-Delay':'650'})
                    deadline=time.monotonic()+3;marker=self.work/('late-'+self.tag)
                    while not marker.exists():
                        self.assertLess(time.monotonic(),deadline);time.sleep(.005)
                    _,writer,_,elapsed=self.request('/write?operation=rotate');self.assertLess(elapsed,.45)
                    _,_,headers,_=pending.result(timeout=5);self.no_session_cookie(headers)
                self.assertFalse((self.work/'sessions'/('sess_'+self.sid)).exists())
                after=self.inspect('PHPSESSID='+writer['sid']);self.assertEqual(after['hash'],19);self.assertEqual(after['verify'],'new-login-proof');self.assertEqual(after['csrf'],'new-token')

    def test_reopen_preserves_existing_preference_cookie_headers(self):
        status,result,headers,_=self.request('/streams',cookie='PHPSESSID='+self.sid+'; lang=en; hue=0')
        self.assertEqual(status,200);self.assertTrue(result['managed']);self.no_session_cookie(headers)
        self.assertTrue(any(k.lower()=='set-cookie' and v.startswith('theme=0;') for k,v in headers))

    def test_legacy_native_and_mutable_requests_really_keep_file_lock(self):
        for extra,path,method,body in [({'X-Fixture-Native':'1'},'/streams','GET',None),
                ({'X-Fixture-Old-Router':'1'},'/streams','GET',None),({},'/table','POST','id=streams')]:
            with self.subTest(extra=extra,method=method):
                self.setUp()
                with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
                    pending=pool.submit(self.request,path,dict({'X-Fixture-Delay':'650'},**extra),method,body)
                    self.assertTrue(self.wait_ready()['locked'])
                    _,_,_,elapsed=self.request('/write?operation=prefs');self.assertGreater(elapsed,.4)
                    self.assertFalse(pending.result(timeout=5)[1]['managed'])

    def test_actual_background_request_shapes_release_bootstrap(self):
        paths=['/table?id=streams&draw=1&start=0&length=25&category=1&server=1&filter=1&resolution=720&video=h264&audio=aac',
            '/table?id=movies&category=1','/table?id=series&category=1','/table?id=reg_users&reseller=1&filter=1',
            '/table?id=failures_modal&stream_id=2&server_id=1',
            '/api?action=header_stats','/api?action=stats&server_id=1','/api?action=graph_stats&server_id=1',
            '/api?action=stream_events&latest=1','/api?action=server_view&server_id=1','/api?action=server_stats&id=1',
            '/resize?url=https%3A%2F%2Fexample.invalid%2Ffixture.png&maxw=32&maxh=48']
        for path in paths:
            with self.subTest(path=path):
                status,result,_,_=self.request(path);self.assertEqual(status,200);self.assertTrue(result['managed']);self.assertFalse(result['during_boot_active']);self.assertTrue(result['module_active'])

    def test_native_old_router_old_scope_unknown_mutations_retain_lock(self):
        cases=[('/streams',{'X-Fixture-Native':'1'},'GET',None),('/streams',{'X-Fixture-Old-Router':'1'},'GET',None),
            ('/streams',{'X-Fixture-Old-Scope':'1'},'GET',None),('/stream',{},'GET',None),('/table?id=streams&api_key=x',{},'GET',None),
            ('/table?id=streams&api_user_id=1',{},'GET',None),('/table?id=streams&scope=admin',{},'GET',None),
            ('/table?id=streams&server_id=1',{},'GET',None),('/table?id=custom_module_table',{},'GET',None),
            ('/api?action=restart_services',{},'GET',None),('/api?action=header_stats&sub=kill',{},'GET',None),
            ('/api?action=header_stats',{'X-Requested-With':''},'GET',None),('/table',{},'POST','id=streams')]
        for path,headers,method,body in cases:
            with self.subTest(path=path,headers=headers,method=method):
                status,result,_,_=self.request(path,headers,method,body);self.assertEqual(status,200);self.assertFalse(result['managed']);self.assertTrue(result['during_boot_active'])

    def test_exact_one_hour_idle_boundary_uses_original_scope_guard(self):
        for elapsed,accepted in [(3600,True),(3601,False)]:
            with self.subTest(elapsed=elapsed):
                self.setUp();status,result,headers,_=self.request('/streams',{'X-Fixture-Now':'2000000000','X-Fixture-Expire':str(elapsed)})
                self.assertEqual(bool(result.get('accepted')),accepted)
                if not accepted:self.assertNotIn('hash',self.inspect())


if __name__=='__main__':unittest.main()
