"""Tenant bootstrap preserves other pools, private state and rollback boundaries."""
import hashlib
import json
import os
import pathlib
import re
import shutil
import socket
import struct
import subprocess
import tempfile
import threading
import time
import unittest
import http.client
from unittest.mock import patch

import setup_full_ui
import tenant_ui


class RenderTests(unittest.TestCase):
    def configuration(self):
        return setup_full_ui.configuration('MNT1','/opt/horus-ui/full-app','/var/lib/horus-ui/panels',fpm_binary='/opt/php/sbin/php-fpm')

    def test_only_app_root_changes_while_socket_state_security_and_timeouts_are_retained(self):
        current=self.configuration();rendered=tenant_ui.render('MNT1','/opt/horus-ui/full-app',current['pool'],current['nginx_location'],'/opt/php/sbin/php-fpm','/etc/horus-ui/php.ini')
        target='/opt/horus-ui/tenants/MNT1/app'
        self.assertIn(target+':/var/lib/horus-ui/panels/MNT1',rendered['pool']);self.assertIn('disable_functions',rendered['pool'])
        self.assertIn('/run/horus-ui/MNT1.sock',rendered['pool']);self.assertIn('/run/horus-ui/MNT1.sock',rendered['fragment']);self.assertIn(target+'/hosted-ui/full/router.php',rendered['fragment'])
        self.assertIn('fastcgi_next_upstream off;',rendered['fragment']);self.assertIn('310s',rendered['fragment'])
        self.assertEqual(rendered['service'],'horus-ui-tenant-mnt1');self.assertNotIn('*.conf',rendered['master']);self.assertNotIn('ollama',rendered['unit'])
        self.assertIn('listen.mode = 0600',rendered['idle']);self.assertNotIn('HORUS_UI_STATE',rendered['idle'])

    def test_operator_control_kernel_has_only_the_own_tenant_prefix_and_state(self):
        current=self.configuration();rendered=tenant_ui.render('MNT1','/opt/horus-ui/full-app',current['pool'],current['nginx_location'],'/opt/php/sbin/php-fpm','/etc/horus-ui/php.ini',control_root='/opt/horus-ui/operator-kernel')
        self.assertIn('location = /MNT1/control { return 308 /MNT1/control/; }',rendered['fragment'])
        self.assertIn('location ^~ /MNT1/control/',rendered['fragment']);self.assertIn('SCRIPT_FILENAME /opt/horus-ui/operator-kernel/hosted-ui/full/router.php;',rendered['fragment'])
        self.assertIn('SCRIPT_FILENAME /opt/horus-ui/tenants/MNT1/app/hosted-ui/full/router.php;',rendered['fragment']);self.assertIn(':/opt/horus-ui/operator-kernel',rendered['pool'])
        self.assertNotIn('/MNT2',rendered['fragment']);self.assertNotIn('/MNT2',rendered['pool'])
        self.assertEqual(rendered['fragment'].count('fastcgi_pass unix:/run/horus-ui/MNT1.sock;'),2)

    def test_unpaired_center_health_requires_own_bounded_JSON_without_redirect(self):
        plan={'panel':'MNT1','health_url':'https://panel.example/MNT1/control/api/session'};headers={'Content-Type':'application/json; charset=utf-8'};body=b'{"ok":true,"data":{"panel":"MNT1","authenticated":false}}'
        self.assertTrue(tenant_ui.healthy_response(plan,200,headers,body))
        for status,value in [(303,body),(200,body.replace(b'MNT1',b'MNT2')),(200,b'{"ok":true,"data":{"panel":"MNT1","panel":"MNT1"}}'),(200,b'X'*65537)]:self.assertFalse(tenant_ui.healthy_response(plan,status,headers,value))
        self.assertFalse(tenant_ui.healthy_response(plan,200,{'Content-Type':'text/html'},body))
        native={'panel':'MNT1','health_url':'https://panel.example/MNT1/login'};self.assertFalse(tenant_ui.healthy_response(native,200,headers,body));self.assertTrue(tenant_ui.healthy_response(native,200,{'X-Horus-UI-Renderer':'local-php'},b'<html>native</html>'))

    def test_other_panel_routes_wrong_user_socket_or_ambiguous_pool_are_refused(self):
        config=self.configuration()
        cases=[(config['pool'].replace('user = horusui_mnt1','user = root'),config['nginx_location']),
               (config['pool']+'\n[other]\n',config['nginx_location']),
               (config['pool'],config['nginx_location']+'\nlocation /OTHER/ { return 200; }'),
               (config['pool'],config['nginx_location'].replace('MNT1.sock','OTHER.sock'))]
        for pool,fragment in cases:
            with self.assertRaises(ValueError):tenant_ui.render('MNT1','/opt/horus-ui/full-app',pool,fragment,'/opt/php/fpm','/etc/php.ini')
        with self.assertRaises(ValueError):tenant_ui.render('MNT1','/old;root',config['pool'],config['nginx_location'],'/opt/php/fpm','/etc/php.ini')

    def test_asset_queue_is_bounded_idempotent_and_has_the_same_private_sandbox(self):
        current=self.configuration();rendered=tenant_ui.render('MNT1','/opt/horus-ui/full-app',current['pool'],current['nginx_location'],'/opt/php/sbin/php-fpm','/etc/horus-ui/php.ini',control_root='/opt/horus-ui/operator-kernel')
        isolated=tenant_ui.isolate_assets('MNT1',rendered['pool'],rendered['fragment'])
        self.assertEqual(isolated['pool'],rendered['pool']);self.assertEqual(isolated['fragment'],rendered['fragment'])
        sections=re.split(r'^\[horusui_mnt1_assets\]\n',rendered['pool'],flags=re.M);self.assertEqual(len(sections),2)
        main,assets=sections
        for setting in ['user','group','env[HORUS_UI_STATE]','env[HORUS_UI_BASE_PATH]','php_admin_value[open_basedir]','php_admin_value[disable_functions]','request_terminate_timeout']:
            self.assertEqual(tenant_ui._one(main,setting),tenant_ui._one(assets,setting))
        self.assertEqual(tenant_ui._one(main,'pm.max_children'),'3');self.assertEqual(tenant_ui._one(assets,'pm.max_children'),'2')
        self.assertEqual(tenant_ui._one(assets,'pm.process_idle_timeout'),'10s');self.assertNotEqual(tenant_ui._one(main,'listen'),tenant_ui._one(assets,'listen'))
        self.assertEqual(rendered['fragment'].count('fastcgi_pass unix:/run/horus-ui/MNT1.sock;'),2)
        self.assertEqual(rendered['fragment'].count('fastcgi_pass unix:/run/horus-ui/MNT1-assets.sock;'),2)
        self.assertNotIn('alias ',rendered['fragment']);self.assertNotIn('try_files ',rendered['fragment'])
        self.assertIn('location ^~ /MNT1/assets/',rendered['fragment']);self.assertIn('location ^~ /MNT1/control/assets/',rendered['fragment'])
        assets_header,original=rendered['fragment'].split('# END tenant isolated assets\n',1)
        self.assertIn('SCRIPT_FILENAME /opt/horus-ui/tenants/MNT1/app/hosted-ui/full/router.php;',assets_header)
        self.assertIn('SCRIPT_FILENAME /opt/horus-ui/operator-kernel/hosted-ui/full/router.php;',assets_header)
        self.assertNotIn('/MNT2',rendered['fragment']);self.assertNotIn('/MNT2',rendered['pool'])
        for pool,fragment in [(rendered['pool'].replace('[horusui_mnt1_assets]','[other]'),rendered['fragment']),
                              (rendered['pool'].replace('pm.max_children = 2','pm.max_children = 8'),rendered['fragment']),
                              (rendered['pool'],rendered['fragment'].replace('MNT1-assets.sock','OTHER.sock'))]:
            with self.assertRaises(ValueError):tenant_ui.isolate_assets('MNT1',pool,fragment)


@unittest.skipUnless(os.name=='posix' and shutil.which('nginx') and pathlib.Path('/etc/nginx/fastcgi_params').is_file(),'Isolated real nginx routing')
class AssetRoutingTests(unittest.TestCase):
    """Exercise real nginx selection and queue isolation using owned FastCGI stubs.

    Application authorization remains in the unchanged SCRIPT_FILENAME routers;
    these stubs test transport selection, not PHP or subscription authorization.
    """
    def test_real_nginx_keeps_dynamic_and_asset_requests_on_distinct_owned_sockets(self):
        with tempfile.TemporaryDirectory(prefix='horus-asset-') as directory:
            base=pathlib.Path(directory);release=threading.Event();entered=threading.Event();stop=threading.Event();servers=[];workers=[]
            def record(kind,request,payload):return struct.pack('!BBHHBB',1,kind,request,len(payload),0,0)+payload
            def exact(stream,n):
                data=b''
                while len(data)<n:
                    part=stream.recv(n-len(data))
                    if not part:raise EOFError()
                    data+=part
                return data
            def fields(raw):
                result={};pos=0
                def length():
                    nonlocal pos
                    value=raw[pos];pos+=1
                    if value&128:value=struct.unpack('!I',bytes([value])+raw[pos:pos+3])[0]&0x7fffffff;pos+=3
                    return value
                while pos<len(raw):
                    n,v=length(),length();name=raw[pos:pos+n];pos+=n;value=raw[pos:pos+v];pos+=v;result[name.decode()]=value.decode()
                return result
            def serve(listener,role):
                listener.settimeout(.2)
                while not stop.is_set():
                    try:connection,_=listener.accept()
                    except socket.timeout:continue
                    except OSError:break
                    try:
                        with connection:
                            connection.settimeout(5);params=b'';request=1
                            while True:
                                version,kind,request,size,pad,_=struct.unpack('!BBHHBB',exact(connection,8));payload=exact(connection,size);exact(connection,pad)
                                if kind==4:params+=payload
                                if kind==5 and not size:break
                            value=fields(params)
                            if value.get('REQUEST_URI')=='/MNT1/slow':entered.set();release.wait(5)
                            body=json.dumps({'pool':role,'script':value.get('SCRIPT_FILENAME'),'uri':value.get('REQUEST_URI')}).encode()
                            content=b'Status: 200 OK\r\nContent-Type: application/json\r\nContent-Length: '+str(len(body)).encode()+b'\r\n\r\n'+body
                            connection.sendall(record(6,request,content)+record(6,request,b'')+record(3,request,b'\0'*8))
                    except (OSError,EOFError):pass
            config=setup_full_ui.configuration('MNT1','/opt/horus-ui/full-app','/var/lib/horus-ui/panels')
            dynamic=base/'main.sock';asset=base/'main-assets.sock'
            config['pool']=config['pool'].replace('/run/horus-ui/MNT1.sock',str(dynamic));config['nginx_location']=config['nginx_location'].replace('/run/horus-ui/MNT1.sock',str(dynamic))
            rendered=tenant_ui.render('MNT1','/opt/horus-ui/full-app',config['pool'],config['nginx_location'],'/usr/sbin/php-fpm','/etc/php.ini',control_root='/opt/horus-ui/operator-kernel')
            for endpoint,role in [(dynamic,'dynamic'),(asset,'assets')]:
                listener=socket.socket(socket.AF_UNIX);listener.bind(str(endpoint));listener.listen(4);servers.append(listener);thread=threading.Thread(target=serve,args=(listener,role),daemon=True);thread.start();workers.append(thread)
            with socket.socket() as probe:probe.bind(('127.0.0.1',0));port=probe.getsockname()[1]
            shutil.copyfile('/etc/nginx/fastcgi_params',base/'fastcgi_params')
            (base/'nginx.conf').write_text(('user root;\n' if os.geteuid()==0 else '')+'pid '+str(base/'nginx.pid')+';\nerror_log '+str(base/'error.log')+';\nevents {}\nhttp { access_log off; server { listen 127.0.0.1:'+str(port)+';\n'+rendered['fragment']+'\n} }\n')
            proc=None
            def get(uri):
                c=http.client.HTTPConnection('127.0.0.1',port,timeout=3)
                try:c.request('GET',uri);r=c.getresponse();self.assertEqual(r.status,200);return json.loads(r.read())
                finally:c.close()
            try:
                checked=subprocess.run(['nginx','-t','-p',str(base)+'/' ,'-c',str(base/'nginx.conf')],capture_output=True,text=True);self.assertEqual(checked.returncode,0,checked.stderr)
                proc=subprocess.Popen(['nginx','-p',str(base)+'/' ,'-c',str(base/'nginx.conf'),'-g','daemon off;'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
                for _ in range(50):
                    try:
                        with socket.create_connection(('127.0.0.1',port),timeout=.1):break
                    except OSError:time.sleep(.02)
                pending=[];thread=threading.Thread(target=lambda:pending.append(get('/MNT1/slow')),daemon=True);thread.start();self.assertTrue(entered.wait(2))
                started=time.monotonic();self.assertEqual(get('/MNT1/assets/xcvm/console-native.css')['pool'],'assets');self.assertLess(time.monotonic()-started,2)
                self.assertTrue(thread.is_alive(),'Slow dynamic request must still be pending')
                release.set();thread.join(3);self.assertEqual(pending[0]['pool'],'dynamic')
                for uri,role,script in [('/MNT1/control/assets/panel-mark.svg','assets','/opt/horus-ui/operator-kernel/hosted-ui/full/router.php'),('/MNT1/api?action=stats','dynamic','/opt/horus-ui/tenants/MNT1/app/hosted-ui/full/router.php'),('/MNT1/assets/../api','dynamic','/opt/horus-ui/tenants/MNT1/app/hosted-ui/full/router.php'),('/MNT1/control/assets/%2e%2e/api/session','dynamic','/opt/horus-ui/operator-kernel/hosted-ui/full/router.php')]:
                    result=get(uri);self.assertEqual(result['pool'],role);self.assertEqual(result['script'],script)
            finally:
                release.set();stop.set()
                if proc:
                    proc.terminate()
                    try:proc.wait(timeout=5)
                    except subprocess.TimeoutExpired:proc.kill();proc.wait(timeout=5)
                for listener in servers:listener.close()
                for worker in workers:worker.join(1)


class FakeBackend:
    def __init__(self,fail_health=False):self.calls=[];self.shared=True;self.tenants=set();self.fail_health=fail_health
    def run(self,*args):
        args=tuple(map(str,args));self.calls.append(args)
        if args[:2]==('systemctl','start'):self.tenants.add(args[-1])
        if args[:2]==('systemctl','stop'):self.tenants.discard(args[-1])
    def active(self,service):return self.shared if service=='horus-maintenance-qa-shared' else service in self.tenants
    def socket_released(self,socket):self.calls.append(('socket-released',str(socket)))
    def health(self,plan):
        self.calls.append(('health',plan['health_url']))
        if self.fail_health:raise ValueError('Injected dedicated tenant health failure')


@unittest.skipUnless(os.name=='posix' and os.geteuid()==0,'Root isolated-filesystem integration')
class BootstrapTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='.horus-tenant-test-',dir=pathlib.Path.home());self.base=pathlib.Path(self.temp.name)
        self.patchers=[patch.object(tenant_ui,'TENANTS',self.base/'tenants'),patch.object(tenant_ui,'ETC',self.base/'etc/tenants'),patch.object(tenant_ui,'UNITS',self.base/'systemd')]
        for p in self.patchers:p.start()
        self.source=self.base/'shared-app';self.source.mkdir();entries={'hosted-ui/full/router.php':b'<?php /* synthetic known GUI */','generated-proxies/map.php':b'<?php return [];','hosted-ui/control/control.css':b'body{color:#eee}','panel/src/Public/assets/admin/vendor/libs/@algolia/autocomplete.js':b'/* hash-bound vendor module */'}
        for name,data in entries.items():p=self.source/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
        self.meta={'schema':1,'source_sha256':{n:hashlib.sha256(v).hexdigest() for n,v in entries.items()}}
        (self.source/'full-ui-source.json').write_text(json.dumps(self.meta));(self.source/'deployed-source.json').write_text('{"commit":"synthetic-owned-test"}')
        self.state=self.base/'state';(self.state/'MNT1').mkdir(parents=True);self.accounts=self.state/'MNT1/accounts.json';self.accounts.write_text('{"private":"unchanged synthetic account"}')
        self.pooldir=self.base/'pools';self.pooldir.mkdir();self.pool=self.pooldir/'MNT1.conf';self.master=self.base/'shared-fpm.conf';self.master.write_text('[global]\ninclude = '+str(self.pooldir/'*.conf')+'\n')
        self.fragment=self.base/'MNT1-nginx.conf';self.fpm=self.base/'fpm';self.fpm.write_text('synthetic runtime placeholder');self.fpm.chmod(0o755);self.ini=self.base/'php.ini';self.ini.write_text('display_errors=Off\n')
        config=setup_full_ui.configuration('MNT1',str(self.source),str(self.state),fpm_binary=str(self.fpm));self.pool.write_text(config['pool']);self.fragment.write_text(config['nginx_location']);self.before_pool=self.pool.read_bytes();self.before_fragment=self.fragment.read_bytes();self.before_accounts=self.accounts.read_bytes()

    def tearDown(self):
        for p in reversed(self.patchers):p.stop()
        self.temp.cleanup()

    def prepare(self,**options):
        return tenant_ui.prepare('MNT1',self.source,self.base/'plans/job1',legacy_pool=self.pool,legacy_master=self.master,nginx_fragment=self.fragment,fpm_binary=self.fpm,php_ini=self.ini,shared_service='horus-maintenance-qa-shared',state_root=str(self.state),health_url='https://127.0.0.1/MNT1/login',**options)

    def test_prepare_is_physical_hash_verified_and_does_not_activate_or_rewrite_state(self):
        planfile=self.prepare();plan=json.loads(planfile.read_text());target=pathlib.Path(plan['target'])
        self.assertTrue(target.is_dir());self.assertFalse(target.is_symlink());self.assertEqual(self.pool.read_bytes(),self.before_pool);self.assertEqual(self.fragment.read_bytes(),self.before_fragment);self.assertEqual(self.accounts.read_bytes(),self.before_accounts)
        for name,digest in self.meta['source_sha256'].items():self.assertEqual(hashlib.sha256((target/name).read_bytes()).hexdigest(),digest)
        self.assertIn('idle',plan['files']);self.assertEqual(planfile.stat().st_mode&0o777,0o600)
        self.assertEqual(self.prepare(),planfile)

    def test_success_preserves_socket_and_other_panel_and_never_stops_shared_infrastructure(self):
        other=self.pooldir/'MNT2.conf';other.write_text('untouched second customer pool');before=other.read_bytes();planfile=self.prepare();plan=json.loads(planfile.read_text());backend=FakeBackend();result=tenant_ui.activate(planfile,backend)
        self.assertEqual(result['state'],'succeeded');self.assertFalse(self.pool.exists());self.assertTrue(pathlib.Path(plan['retired_pool']).is_file());self.assertFalse(pathlib.Path(plan['files']['idle']['path']).exists());self.assertEqual(other.read_bytes(),before);self.assertEqual(self.accounts.read_bytes(),self.before_accounts)
        preserve=pathlib.Path(plan['files']['preserve']['path']);self.assertEqual(preserve.read_text(),'[Service]\nRuntimeDirectoryPreserve=yes\n')
        self.assertEqual(backend.calls.count(('systemctl','reload','horus-maintenance-qa-shared')),1)
        self.assertFalse(any(c[:2]==('systemctl','stop') for c in backend.calls));self.assertFalse(any('ollama' in c or 'mariadb' in c or 'redis-server' in c for c in backend.calls))
        before_calls=len(backend.calls);again=tenant_ui.activate(planfile,backend);self.assertTrue(again['idempotent']);self.assertEqual(len(backend.calls),before_calls+1)

    def test_last_pool_uses_only_fixed_unrouted_idle_pool(self):
        planfile=self.prepare();plan=json.loads(planfile.read_text());backend=FakeBackend();self.assertEqual(tenant_ui.activate(planfile,backend)['state'],'succeeded')
        idle=pathlib.Path(plan['files']['idle']['path']);self.assertTrue(idle.name.endswith('.conf'));self.assertIn('listen.owner = root',idle.read_text());self.assertNotIn('HORUS_UI_STATE',idle.read_text())

    def test_pool_retired_after_preparation_uses_the_pre_reviewed_idle_fallback(self):
        other=self.pooldir/'MNT2.conf';other.write_text('another reviewed shared pool');planfile=self.prepare();plan=json.loads(planfile.read_text());other.rename(other.with_suffix('.retired'));backend=FakeBackend()
        self.assertEqual(tenant_ui.activate(planfile,backend)['state'],'succeeded');self.assertTrue(pathlib.Path(plan['files']['idle']['path']).exists());self.assertTrue(json.loads(planfile.read_text())['idle_activated'])

    def test_both_prepared_tenants_can_activate_and_second_rollback_preserves_shared_constant(self):
        other=self.pooldir/'MNT2.conf';fragment=self.base/'MNT2-nginx.conf';config=setup_full_ui.configuration('MNT2',str(self.source),str(self.state),fpm_binary=str(self.fpm));other.write_text(config['pool']);fragment.write_text(config['nginx_location'])
        first=self.prepare();second=tenant_ui.prepare('MNT2',self.source,self.base/'plans/job2',legacy_pool=other,legacy_master=self.master,nginx_fragment=fragment,fpm_binary=self.fpm,php_ini=self.ini,shared_service='horus-maintenance-qa-shared',state_root=str(self.state),health_url='https://127.0.0.1/MNT2/login')
        backend=FakeBackend();self.assertEqual(tenant_ui.activate(first,backend)['state'],'succeeded');shared=pathlib.Path(json.loads(second.read_text())['files']['preserve']['path']);baseline=shared.read_bytes()
        backend.fail_health=True;self.assertTrue(tenant_ui.activate(second,backend)['rollback']);self.assertEqual(shared.read_bytes(),baseline);self.assertTrue(backend.active('horus-ui-tenant-mnt1'))
        backend.fail_health=False;self.assertEqual(tenant_ui.activate(second,backend)['state'],'succeeded');self.assertTrue(backend.active('horus-ui-tenant-mnt2'));self.assertEqual(shared.read_bytes(),baseline)

    def test_interrupted_preparation_only_resumes_its_proven_matching_partial_source(self):
        actual=tenant_ui.atomic;count=[0]
        def interrupted(target,data,mode=0o644):
            if str(target).startswith(str(tenant_ui.TENANTS)):
                count[0]+=1
                if count[0]==2:raise InterruptedError('Owned copy interrupted')
            return actual(target,data,mode)
        with patch.object(tenant_ui,'atomic',side_effect=interrupted):
            with self.assertRaises(InterruptedError):self.prepare()
        partial=tenant_ui.TENANTS/'MNT1/app';first=next(p for p in partial.rglob('*') if p.is_file());first.write_bytes(b'changed unknown partial copy')
        with self.assertRaisesRegex(ValueError,'PARTIAL_SOURCE_CHANGED'):self.prepare()
        name=first.relative_to(partial);first.write_bytes((self.source/name).read_bytes());plan=self.prepare();self.assertEqual(json.loads(plan.read_text())['state'],'prepared')

    def test_control_source_is_verified_without_changing_native_GUI_version_copy(self):
        control=self.base/'kernel';control.mkdir()
        for name in self.meta['source_sha256']:
            dest=control/name;dest.parent.mkdir(parents=True,exist_ok=True);dest.write_bytes((self.source/name).read_bytes())
        (control/'full-ui-source.json').write_bytes((self.source/'full-ui-source.json').read_bytes())
        planfile=self.prepare(control_root=control);plan=json.loads(planfile.read_text());self.assertEqual(plan['control_root'],str(control));self.assertEqual(plan['source'],str(self.source))
        self.assertIn(str(control),(planfile.parent/'after/pool').read_text());self.assertEqual((pathlib.Path(plan['target'])/'full-ui-source.json').read_bytes(),(self.source/'full-ui-source.json').read_bytes())

    def test_failed_health_restores_shared_pool_fragment_and_removes_own_new_configs(self):
        planfile=self.prepare();plan=json.loads(planfile.read_text());backend=FakeBackend(fail_health=True);result=tenant_ui.activate(planfile,backend)
        self.assertEqual(result['state'],'failed');self.assertTrue(result['rollback']);self.assertEqual(self.pool.read_bytes(),self.before_pool);self.assertEqual(self.fragment.read_bytes(),self.before_fragment);self.assertEqual(self.accounts.read_bytes(),self.before_accounts)
        for name in ['pool','master','unit','preserve','idle']:self.assertFalse(pathlib.Path(plan['files'][name]['path']).exists())
        self.assertIn(('systemctl','stop','horus-ui-tenant-mnt1'),backend.calls);self.assertNotIn(('systemctl','stop','horus-maintenance-qa-shared'),backend.calls)
        self.assertTrue(pathlib.Path(plan['target']).is_dir())

    def test_interrupted_activation_recovers_old_configuration_before_any_new_attempt(self):
        planfile=self.prepare();plan=json.loads(planfile.read_text());plan['state']='activating';planfile.write_text(json.dumps(plan));self.pool.rename(plan['retired_pool']);backend=FakeBackend();result=tenant_ui.activate(planfile,backend)
        self.assertTrue(result['rollback']);self.assertEqual(self.pool.read_bytes(),self.before_pool);self.assertEqual(self.fragment.read_bytes(),self.before_fragment);self.assertEqual(json.loads(planfile.read_text())['state'],'failed')

    def test_checksum_route_or_concurrent_config_changes_refuse_before_service_commands(self):
        planfile=self.prepare();plan=json.loads(planfile.read_text());self.pool.write_text(self.pool.read_text()+'\n; concurrent protected operator edit\n');backend=FakeBackend()
        with self.assertRaisesRegex(ValueError,'CONFIG_CHANGED'):tenant_ui.activate(planfile,backend)
        self.assertEqual(backend.calls,[])
        self.pool.write_bytes(self.before_pool);after=planfile.parent/'after/pool';after.write_bytes(after.read_bytes()+b' altered')
        with self.assertRaisesRegex(ValueError,'PLAN_CHECKSUM'):tenant_ui.activate(planfile,backend)
        self.assertEqual(backend.calls,[])

    def test_bad_source_or_pool_never_rewrites_live_configuration(self):
        (self.source/'hosted-ui/full/router.php').write_bytes(b'edited outside known manifest')
        with self.assertRaisesRegex(ValueError,'SOURCE_CHECKSUM'):self.prepare()
        self.assertEqual(self.pool.read_bytes(),self.before_pool);self.assertEqual(self.fragment.read_bytes(),self.before_fragment)


if __name__=='__main__':unittest.main()
