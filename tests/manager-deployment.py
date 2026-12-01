import importlib.util,json,pathlib,re,sys,unittest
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

if __name__=='__main__':unittest.main()
