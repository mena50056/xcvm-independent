"""The local installer patch must verify the current source, never stale files."""
import ast
import hashlib
import json
import importlib.util
import pathlib
import tempfile
import types
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class InstallerManifest(unittest.TestCase):
    @staticmethod
    def patch_files():
        tree = ast.parse((ROOT / 'deployment/apply-lb-button.py').read_text())
        return next(ast.literal_eval(node.value) for node in tree.body
                    if isinstance(node, ast.Assign)
                    and any(isinstance(target, ast.Name) and target.id == 'FILES' for target in node.targets))

    def test_patch_manifest_matches_its_allowlist_and_every_source_file(self):
        files = self.patch_files()
        manifest = json.loads((ROOT / 'deployment/lb-button-manifest.json').read_text())
        self.assertEqual(set(manifest), set(files))
        helper = 'panel/src/Streaming/Codec/SourceProtection.php'
        consumer = 'panel/src/Domain/Stream/StreamProcess.php'
        self.assertIn(helper, files, 'The patched producer must ship its source-protection dependency')
        self.assertLess(files.index(helper), files.index(consumer), 'Install dependencies before their consumers')
        for name, expected in manifest.items():
            with self.subTest(file=name):
                self.assertEqual(hashlib.sha256((ROOT / name).read_bytes()).hexdigest(), expected,
                                 'Regenerate lb-button-manifest.json after changing installer files')

    def test_cache_generator_and_rollback_safe_runners_ship_their_complete_dependency_set(self):
        files = self.patch_files()
        edges = {
            'deployment/configure.py': ['deployment/setup_cache_schedule.py'],
            'deployment/setup.sh': ['deployment/configure.py', 'deployment/setup_cache_schedule.py',
                                    'deployment/maintenance.php', 'deployment/cache_incremental.php',
                                    'deployment/finish_main.py'],
            'deployment/finish_main.py': ['deployment/activation_http_nginx.py',
                                         'deployment/setup_activation_http.py', 'deployment/main_ip_tls.py'],
            'deployment/setup_activation_http.py': ['deployment/activation_http_nginx.py'],
            'deployment/maintenance.php': ['panel/src/Cli/CronJobs/CacheCronJob.php'],
            'deployment/cache_incremental.php': ['panel/src/Cli/CronJobs/CacheEngineCronJob.php',
                                                  'panel/src/Core/Cache/IncrementalCatalogCache.php'],
            'panel/src/Core/Cache/IncrementalCatalogCache.php': [
                'panel/src/Domain/External/CatalogMirrorOrder.php'],
            'panel/src/Cli/CronJobs/CacheCronJob.php': ['panel/src/Domain/External/CatalogMirrorOrder.php'],
            'panel/src/Cli/CronJobs/CacheEngineCronJob.php': [
                'panel/src/Cli/CronJobs/CacheCronJob.php', 'panel/src/Core/Cache/IncrementalCatalogCache.php',
                'panel/src/Domain/External/CatalogMirrorOrder.php'],
        }
        for consumer, dependencies in edges.items():
            for helper in dependencies:
                with self.subTest(consumer=consumer, dependency=helper):
                    self.assertIn(helper, files, 'A staged installer must include its cache dependency')
                    self.assertLess(files.index(helper), files.index(consumer),
                                    'Activate cache dependencies before their entry points')

    def test_lb_button_patch_does_not_implicitly_enroll_cache_timers(self):
        tree = ast.parse((ROOT / 'deployment/apply-lb-button.py').read_text())
        systemctl = []
        for node in ast.walk(tree):
            if isinstance(node, ast.Call) and isinstance(node.func, ast.Attribute) and node.func.attr == 'run' and node.args:
                command = node.args[0]
                if isinstance(command, ast.List) and command.elts and isinstance(command.elts[0], ast.Constant) and command.elts[0].value == 'systemctl':
                    systemctl.append([item.value for item in command.elts if isinstance(item, ast.Constant)])
        self.assertTrue(systemctl)
        for command in systemctl:
            self.assertNotIn('xcvm-independent-maintenance.timer', command)
            self.assertNotIn('xcvm-independent-cache-engine.timer', command)
            self.assertNotIn('xcvm-independent-cache-engine.service', command)

    def test_bootstrap_and_native_asset_share_the_fresh_release_configuration(self):
        repository = json.loads((ROOT / 'deployment/repository.json').read_text())
        agent = json.loads((ROOT / 'deployment/native-agent.json').read_text())
        bootstrap = (ROOT / 'deployment/bootstrap-main-ip.sh').read_text()
        self.assertEqual(agent['repository'], repository['repository'])
        self.assertEqual(agent['tag'], repository['release'])
        self.assertIn('--branch ' + repository['installer_ref'], bootstrap)
        self.assertEqual(agent['asset'], 'xc_agent-linux-amd64.gz')

    def test_patch_preserves_the_current_signal_service_and_boot_recovery_policy(self):
        spec=importlib.util.spec_from_file_location('lb_button_patch',ROOT/'deployment/apply-lb-button.py')
        patch=importlib.util.module_from_spec(spec);spec.loader.exec_module(patch)
        with tempfile.TemporaryDirectory() as temporary:
            units=pathlib.Path(temporary);root=pathlib.Path('/opt/horus_xc')
            self.assertTrue(patch.signal_unit(root,units))
            unit=units/'xcvm-independent-signals.service';before=unit.read_bytes()
            self.assertIn(b'Restart=always',before)
            self.assertIn(b'After=network-online.target mariadb.service redis-server.service nginx.service xcvm-independent-lab.service',before)
            self.assertFalse(patch.signal_unit(root,units))
            self.assertEqual(unit.read_bytes(),before)
            unit.write_text(unit.read_text().replace('User=xcvm_lab','User=root'))
            with self.assertRaisesRegex(ValueError,'Unexpected existing'):patch.signal_unit(root,units)

    def test_privileged_http_tls_helpers_keep_root_ownership(self):
        spec=importlib.util.spec_from_file_location('lb_button_owner_patch',ROOT/'deployment/apply-lb-button.py')
        patch=importlib.util.module_from_spec(spec);spec.loader.exec_module(patch)
        account=types.SimpleNamespace(pw_uid=999,pw_gid=989)
        expected={'deployment/activation_http_nginx.py','deployment/setup_activation_http.py',
                  'deployment/main_ip_tls.py','deployment/finish_main.py'}
        self.assertEqual(patch.ROOT_HELPERS,expected)
        for name in expected:
            self.assertIn(name,patch.FILES)
            self.assertEqual(patch.patch_owner(name,account),(0,0))
        for name in ['panel/src/Domain/Server/ServerService.php','runtime/LocalCore.php',
                     'panel/src/Core/Database/QueryHelper.php']:
            self.assertEqual(patch.patch_owner(name,account),(999,989))


if __name__ == '__main__':
    unittest.main()
