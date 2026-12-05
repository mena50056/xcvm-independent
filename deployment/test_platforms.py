"""Supported hosts do not silently widen the contract of an older release."""
import pathlib
import ast
import re
import shutil
import subprocess
import sys
import tempfile
import unittest

import platforms
import update_worker


class PlatformContract(unittest.TestCase):
    def test_exact_supported_ubuntu_hosts_are_detected(self):
        for version in ['22.04', '24.04']:
            with self.subTest(version=version):
                info = platforms.identify({'ID': 'ubuntu', 'VERSION_ID': '"' + version + '"'}, 'x86_64')
                self.assertEqual(info['platform'], 'ubuntu-' + version + '-amd64')
                self.assertEqual(info['label'], 'Ubuntu ' + version + ' amd64')
                self.assertEqual(info['architecture'], 'amd64')

    def test_related_distributions_other_versions_and_architectures_are_not_inferred(self):
        for release, machine in [({'ID': 'debian', 'ID_LIKE': 'ubuntu', 'VERSION_ID': '24.04'}, 'x86_64'),
                                 ({'ID': 'ubuntu', 'VERSION_ID': '20.04'}, 'x86_64'),
                                 ({'ID': 'ubuntu', 'VERSION_ID': '26.04'}, 'x86_64'),
                                 ({'ID': 'ubuntu', 'VERSION_ID': '24.04'}, 'aarch64'),
                                 ({'ID': 'ubuntu', 'VERSION_ID': '24.04'}, 'amd64')]:
            with self.subTest(release=release, machine=machine), self.assertRaises(ValueError):
                platforms.identify(release, machine)

    def test_os_release_is_read_without_running_shell_content(self):
        with tempfile.TemporaryDirectory() as directory:
            file = pathlib.Path(directory) / 'os-release'
            file.write_text('# ignored=comment\nID=ubuntu\nVERSION_ID="24.04"\nNAME="$(exit 99)"\n')
            self.assertEqual(platforms.host(file, 'x86_64')['version'], '24.04')

    def test_old_package_remains_jammy_only(self):
        metadata = {'platform': platforms.LEGACY_PLATFORM}
        self.assertEqual(platforms.release_platforms(metadata), ('ubuntu-22.04-amd64',))
        self.assertEqual(platforms.require_release(metadata, 'ubuntu-22.04-amd64'), 'ubuntu-22.04-amd64')
        with self.assertRaisesRegex(ValueError, 'does not support'):
            platforms.require_release(metadata, 'ubuntu-24.04-amd64')

    def test_new_explicit_list_supports_both_hosts_with_original_abi_baseline(self):
        metadata = {'platform': platforms.LEGACY_PLATFORM, 'supported_platforms': list(platforms.SUPPORTED_PLATFORMS)}
        for value in platforms.SUPPORTED_PLATFORMS:
            self.assertEqual(platforms.require_release(metadata, value), value)

    def test_malformed_or_unreviewed_package_platforms_are_rejected(self):
        for supported in [None, [], 'all', ['ubuntu-24.04-amd64'], ['ubuntu-22.04-amd64'] * 2,
                          ['ubuntu-22.04-amd64', 'debian-12-amd64'], ['ubuntu-22.04-amd64', {}]]:
            with self.subTest(supported=supported), self.assertRaises(ValueError):
                platforms.release_platforms({'platform': platforms.LEGACY_PLATFORM, 'supported_platforms': supported})
        for baseline in [None, 'linux-amd64', 'ubuntu-24.04-amd64']:
            with self.subTest(baseline=baseline), self.assertRaises(ValueError):
                platforms.release_platforms({'platform': baseline})

    def test_old_jammy_installer_needs_only_its_four_verified_helpers(self):
        sources={name:b'# reviewed old helper\n' for name in update_worker.LEGACY_INSTALLER_HELPERS}
        self.assertEqual(update_worker.installer_helpers({'platform':platforms.LEGACY_PLATFORM},sources),update_worker.LEGACY_INSTALLER_HELPERS)

    def test_explicit_new_platform_list_and_module_import_require_fifth_helper(self):
        sources={name:b'# reviewed helper\n' for name in update_worker.LEGACY_INSTALLER_HELPERS}
        modern={'platform':platforms.LEGACY_PLATFORM,'supported_platforms':list(platforms.SUPPORTED_PLATFORMS)}
        with self.assertRaisesRegex(ValueError,'platform installer helper'):
            update_worker.installer_helpers(modern,sources)
        importing={**sources,'install.py':b'from platforms import host\n'}
        with self.assertRaisesRegex(ValueError,'platform installer helper'):
            update_worker.installer_helpers({'platform':platforms.LEGACY_PLATFORM},importing)
        self.assertEqual(update_worker.installer_helpers(modern,{**sources,'platforms.py':b'# reviewed module\n'}),update_worker.INSTALLER_HELPERS)

    def test_actual_node_update_transfer_set_imports_without_installed_panel_modules(self):
        deployment=pathlib.Path(__file__).resolve().parent
        source=(deployment.parent/'panel/src/Cli/Commands/IndependentLbInstall.php').read_text()
        method=source.split('private static function updateInstalled(',1)[1]
        match=re.search(r'foreach\((\[[^\]]+\]) as \$file\)',method)
        self.assertIsNotNone(match)
        names=ast.literal_eval(match.group(1))
        with tempfile.TemporaryDirectory() as directory:
            stage=pathlib.Path(directory)
            for name in names:shutil.copyfile(deployment/name,stage/name)
            code="import sys,pathlib;sys.path.insert(0,sys.argv[1]);import node_update,platforms;assert pathlib.Path(platforms.__file__).parent==pathlib.Path(sys.argv[1])"
            result=subprocess.run([sys.executable,'-I','-c',code,str(stage)],capture_output=True,text=True,timeout=20)
            self.assertEqual(result.returncode,0,result.stderr)


if __name__ == '__main__':
    unittest.main()
