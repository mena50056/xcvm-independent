"""The local installer patch must verify the current source, never stale files."""
import ast
import hashlib
import json
import importlib.util
import pathlib
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class InstallerManifest(unittest.TestCase):
    def test_patch_manifest_matches_its_allowlist_and_every_source_file(self):
        tree = ast.parse((ROOT / 'deployment/apply-lb-button.py').read_text())
        files = next(ast.literal_eval(node.value) for node in tree.body
                     if isinstance(node, ast.Assign)
                     and any(isinstance(target, ast.Name) and target.id == 'FILES' for target in node.targets))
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


if __name__ == '__main__':
    unittest.main()
