import importlib.util,json,pathlib,re,sqlite3,subprocess,sys,tempfile,unittest
from unittest import mock
from types import SimpleNamespace
ROOT=pathlib.Path(__file__).resolve().parents[1];sys.path.insert(0,str(ROOT/'deployment'))
import setup_manager,manager_pool

class ManagerDeployment(unittest.TestCase):
    def config(self):return setup_manager.configuration('/opt/horus-ui/full-app','/opt/horus-ui/php/bin/php','/opt/horus-ui/php/sbin/php-fpm','/var/lib/horus-ui/manager','/var/lib/horus-ui/manager-web','/var/lib/horus-ui/registry','/var/lib/horus-ui/panels','/var/lib/horus-ui/lifecycle','https://192.0.2.10')
    def test_unprivileged_web_and_separate_root_worker(self):
        c=self.config();self.assertIn('user=horus_manager',c['pool']);self.assertIn('disable_functions',c['pool']);self.assertIn('proc_open',c['pool']);self.assertNotIn('HORUS_UI_STATE',c['pool']);self.assertIn('horus-ui-manager/fpm.sock',c['nginx']);self.assertIn('KillMode=process',c['units']['horus-ui-manager-worker']);self.assertNotIn('ollama',''.join(c['units'].values()))
    def test_private_paths_and_routes_are_validated(self):
        with self.assertRaises(ValueError):setup_manager.configuration('/opt/ui;bad','/usr/bin/php','/usr/sbin/php-fpm','/tmp/root','/tmp/web','/tmp/reg','/tmp/panels','/tmp/lifecycle','https://192.0.2.10')
        with self.assertRaises(ValueError):setup_manager.configuration('/opt/ui','/usr/bin/php','/usr/sbin/php-fpm','/tmp/root','/tmp/web','/tmp/reg','/tmp/panels','/tmp/lifecycle','http://192.0.2.10')
        with self.assertRaises(ValueError):manager_pool.apply(self.config()['config'],'SER1;touch /tmp/bad','prepare')
    def test_all_four_translations_are_complete(self):
        path=ROOT/'hosted-ui/manager/public/i18n';d={lang:json.loads((path/(lang+'.json')).read_text()) for lang in ['en','ar','fr','es']};expected=set(d['en']);self.assertGreater(len(expected),100)
        for lang,words in d.items():
            self.assertEqual(set(words),expected)
            for key,value in words.items():self.assertTrue(value);self.assertEqual(set(re.findall(r'\{\w+\}',value)),set(re.findall(r'\{\w+\}',d['en'][key])))
        html=(ROOT/'hosted-ui/manager/public/index.html').read_text();self.assertIn('lang="en" dir="ltr"',html)
        for key in re.findall(r'data-i18n(?:-placeholder)?="([^"]+)"',html):self.assertIn(key,expected)
        js='\n'.join(p.read_text() for p in (ROOT/'hosted-ui/manager/public').glob('*.js'))
        for key in re.findall(r"\bt\('([a-zA-Z][a-zA-Z0-9]+)'",js):self.assertIn(key,expected)
    def test_frontend_has_no_html_insertion_or_remote_dependencies(self):
        js='\n'.join(p.read_text() for p in (ROOT/'hosted-ui/manager/public').glob('*.js'));self.assertNotIn('innerHTML',js);self.assertNotIn('https://cdn',js);self.assertIn("lang==='ar'?'rtl':'ltr'",js)
    def test_monitor_is_separate_and_bounded(self):
        c=self.config();unit=c['units']['horus-ui-manager-monitor'];self.assertIn('monitor-worker.php',unit);self.assertIn('KillMode=control-group',unit);self.assertIn('MemoryMax=384M',unit);self.assertNotIn('manager-fpm.sock',unit);self.assertNotIn('restart nginx',unit)
    def test_customer_setup_is_also_multilingual(self):
        root=ROOT/'hosted-ui/control';d={lang:json.loads((root/'i18n'/(lang+'.json')).read_text()) for lang in ['en','ar','fr','es']};expected=set(d['en']);self.assertGreater(len(expected),90)
        for lang,words in d.items():
            self.assertEqual(set(words),expected)
            for key,value in words.items():self.assertEqual(set(re.findall(r'\{\w+\}',value)),set(re.findall(r'\{\w+\}',d['en'][key])))
        html=(root/'index.html').read_text();self.assertIn('lang="en" dir="ltr"',html)
        for key in re.findall(r'data-i18n="([^"]+)"',html):self.assertIn(key,expected)
        for key in re.findall(r"\bt\('([a-zA-Z][a-zA-Z0-9]+)'",(root/'control.js').read_text()):self.assertIn(key,expected)
    def test_pool_driver_cannot_restart_customer_media(self):
        source=(ROOT/'deployment/manager_pool.py').read_text();self.assertIn("['systemctl','reload','horus-ui-fpm']",source);self.assertIn("['systemctl','reload','nginx']",source);self.assertNotIn("'restart'",source);self.assertNotIn('/opt/horus_xc',source);self.assertNotIn('ollama',source)

class FirstPoolActivation(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory();self.root=pathlib.Path(self.temp.name)
        self.pools=self.root/'pools';self.pools.mkdir();(self.pools/'CLIENT1.conf').write_text('owned fixture')
        self.config={k:str(self.root/k) for k in ['registry','state']}
        for p in self.config.values():pathlib.Path(p).mkdir()
        self.registry=pathlib.Path(self.config['registry'])/'registry.sqlite';self.jobs=pathlib.Path(self.config['state'])/'jobs.sqlite'
        with sqlite3.connect(self.registry) as db:db.execute('CREATE TABLE panels(id TEXT)');db.execute('INSERT INTO panels VALUES (?)',('CLIENT1',))
        with sqlite3.connect(self.jobs) as db:db.execute('CREATE TABLE jobs(state TEXT,document TEXT)')
        self.job={'operation':'create','state':'running','phase':'publishing','registry_applied':True,'panel':'CLIENT1'}
        self.write_job(self.job)
        self.pool_patch=mock.patch.object(manager_pool,'POOL_DIRECTORY',self.pools);self.pool_patch.start()
        self.calls=[];self.active=False
        self.properties={'LoadState':'loaded','ActiveState':'inactive','SubState':'dead','Result':'success','ExecMainStartTimestampMonotonic':'0'}
    def tearDown(self):self.pool_patch.stop();self.temp.cleanup()
    def write_job(self,job,state=None,append=False):
        with sqlite3.connect(self.jobs) as db:
            if not append:db.execute('DELETE FROM jobs')
            db.execute('INSERT INTO jobs VALUES (?,?)',(state or job.get('state','running'),json.dumps(job)))
    def run_command(self,args,**kwargs):
        self.calls.append(args)
        if args[:2]==['systemctl','is-active']:return SimpleNamespace(returncode=0 if self.active else 3)
        if args[:2]==['systemctl','show']:return SimpleNamespace(returncode=0,stdout='\n'.join(k+'='+v for k,v in self.properties.items()))
        return SimpleNamespace(returncode=0)
    def activate(self):
        with mock.patch.object(manager_pool.subprocess,'run',side_effect=self.run_command):manager_pool.activate_fpm(self.config,'CLIENT1')
    def reject_without_start(self):
        with self.assertRaisesRegex(ValueError,'GUI_FPM_INACTIVE_REQUIRES_ATTENTION'):self.activate()
        self.assertFalse(any(c[1] in ['enable','start','reload'] for c in self.calls))
    def test_first_committed_creation_starts_and_enables_only_new_gui_service(self):
        before=[p.read_bytes() for p in [self.registry,self.jobs]];self.activate()
        self.assertEqual([c[:2] for c in self.calls],[['systemctl','is-active'],['systemctl','daemon-reload'],['systemctl','show'],['systemctl','enable']])
        self.assertEqual(self.calls[-1],['systemctl','enable','--now','horus-ui-fpm'])
        self.assertEqual(before,[p.read_bytes() for p in [self.registry,self.jobs]],'startup eligibility is read-only')
    def test_existing_active_service_is_gracefully_reloaded_without_bootstrap(self):
        self.active=True;self.jobs.unlink();self.activate()
        self.assertEqual(self.calls,[['systemctl','is-active','--quiet','horus-ui-fpm'],['systemctl','reload','horus-ui-fpm']])
    def test_failed_previously_started_and_unknown_service_states_are_not_repaired(self):
        for changes in [{'ActiveState':'failed','SubState':'failed','Result':'exit-code'},{'ExecMainStartTimestampMonotonic':'1234'},{'LoadState':'not-found'},{'ActiveState':'activating','SubState':'start'}]:
            with self.subTest(changes=changes):
                old=dict(self.properties);self.properties.update(changes);self.calls=[];self.reject_without_start();self.properties=old
        self.properties.pop('ExecMainStartTimestampMonotonic');self.calls=[];self.reject_without_start()
    def test_another_pool_or_customer_blocks_implicit_start(self):
        (self.pools/'OTHER.conf').write_text('existing pool');self.reject_without_start();(self.pools/'OTHER.conf').unlink();self.calls=[]
        with sqlite3.connect(self.registry) as db:db.execute('INSERT INTO panels VALUES (?)',('OTHER',))
        self.reject_without_start();self.assertEqual(len(self.calls),1)
    def test_stopped_existing_sole_customer_is_not_mistaken_for_first_start(self):
        self.job.update(state='succeeded',phase='succeeded');self.write_job(self.job);self.reject_without_start();self.assertEqual(len(self.calls),1)
    def test_only_current_committed_target_creation_may_bootstrap(self):
        for changes in [{'panel':'OTHER'},{'registry_applied':False},{'phase':'preparing'},{'state':'needs_attention'},{'operation':'retry'}]:
            with self.subTest(changes=changes):self.write_job(self.job|changes);self.calls=[];self.reject_without_start()
        self.write_job(self.job,state='needs_attention');self.calls=[];self.reject_without_start()
        self.write_job(self.job);self.write_job(self.job|{'panel':'OLD','state':'succeeded'},append=True);self.calls=[];self.reject_without_start()
    def test_uncommitted_failed_attempt_does_not_block_first_committed_creation(self):
        self.write_job({'operation':'create','registry_applied':False,'state':'failed','panel':'BAD'},append=True);self.activate();self.assertEqual(self.calls[-1],['systemctl','enable','--now','horus-ui-fpm'])
    def test_missing_or_corrupt_private_history_fails_closed(self):
        self.jobs.unlink();self.reject_without_start();self.assertFalse(self.jobs.exists())
        self.jobs.write_text('not a SQLite database');self.calls=[];self.reject_without_start()

if __name__=='__main__':unittest.main()
