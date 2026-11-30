import importlib.util,pathlib,tempfile,unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('panels',ROOT/'deployment/setup_hosted_panel.py');panels=importlib.util.module_from_spec(spec);spec.loader.exec_module(panels)
spec=importlib.util.spec_from_file_location('ui_tls',ROOT/'deployment/ui_ip_tls.py');ui_tls=importlib.util.module_from_spec(spec);spec.loader.exec_module(ui_tls)
class PanelDeployment(unittest.TestCase):
    def test_independent_pool_users_sockets_paths_and_state(self):
        a=panels.configuration('SER1','/opt/horus-ui/app','/var/lib/horus-ui/panels');b=panels.configuration('SER2','/opt/horus-ui/app','/var/lib/horus-ui/panels')
        self.assertNotEqual(a['user'],b['user']);self.assertNotEqual(a['state'],b['state']);self.assertIn('/run/horus-ui/SER1.sock',a['pool']);self.assertNotIn('SER2',a['pool']);self.assertIn('HORUS_UI_BASE_PATH] = /SER1',a['pool']);self.assertIn('location ^~ /SER1/',a['nginx_location']);self.assertIn('open_basedir',a['pool'])
    def test_own_master_does_not_restart_main_or_ai(self):
        a=panels.configuration('SER1','/opt/horus-ui/app','/var/lib/horus-ui/panels');unit=a['service_unit'];self.assertIn('/etc/horus-ui/fpm.conf',unit);self.assertNotIn('xcvm-independent',unit);self.assertNotIn('ollama',unit);self.assertIn('Restart=on-failure',unit)
    def test_invalid_paths_and_ids_are_rejected(self):
        for panel in ['../SER1','ser1','SER1/../../','SER1;bad','A'*25]:
            with self.assertRaises(ValueError):panels.configuration(panel,'/opt/horus-ui/app','/var/lib/horus-ui/panels')
        for path in ['/','/opt/ui;bad','/opt/ui\ninclude bad']:
            with self.assertRaises(ValueError):panels.configuration('SER1',path,'/var/lib/horus-ui/panels')
    def test_public_ip_tls_uses_ui_paths_and_shortlived_profile(self):
        tls=ui_tls.UiIPTLS('/opt/horus-ui','8.8.4.4');args=tls.issue_args();self.assertIn('shortlived',args);self.assertIn('--ip-address',args);self.assertIn('/opt/horus-ui/acme-www',args);self.assertNotIn('/opt/horus_xc',' '.join(args))
if __name__=='__main__':unittest.main()
