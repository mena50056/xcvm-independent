import contextlib
import hashlib
import io
import json
import pathlib
import tarfile
import tempfile
import unittest
from unittest.mock import patch
import update_worker as worker


class UpdateTests(unittest.TestCase):
    def test_installer_dependency_requires_fixed_asset_and_committed_source(self):
        manifest=self.manifest();manifest['node_installer']={'asset':worker.NODE_ASSET,'sha256':'a'*64}
        with self.assertRaisesRegex(ValueError,'provenance'):worker.validate_manifest(manifest,manifest['version'],'v0.1.0-lab.4')
        manifest.update(source_commit='b'*40,source_sha256='c'*64)
        worker.validate_manifest(manifest,manifest['version'],'v0.1.0-lab.4')
        for wrong in [{'asset':'../../different','sha256':'a'*64},{'asset':worker.NODE_ASSET,'sha256':'short'},{'asset':worker.NODE_ASSET,'sha256':'a'*64,'command':'untrusted'}]:
            manifest['node_installer']=wrong
            with self.assertRaisesRegex(ValueError,'installer update'):worker.validate_manifest(manifest,manifest['version'],'v0.1.0-lab.4')

    def test_unchanged_code_does_not_lint_rewrite_or_restart_services(self):
        with tempfile.TemporaryDirectory() as temporary:
            root=pathlib.Path(temporary); install=root/'install'; state=root/'state'; state.mkdir()
            name='panel/src/Core/example.php'; target=install/name; target.parent.mkdir(parents=True)
            content=b'<?php echo "unchanged";'; target.write_bytes(content); before=target.stat().st_mtime_ns
            payload=self.archive(root,[(name,content,tarfile.REGTYPE)])
            manifest=self.manifest(content); manifest['sha256']=hashlib.sha256(payload.read_bytes()).hexdigest()
            candidate={'version':manifest['version'],'assets':{worker.MANIFEST:'manifest',worker.PAYLOAD:'payload'}}
            def download(url,*args,**kwargs):return json.dumps(manifest).encode() if url=='manifest' else payload.read_bytes()
            with patch.object(worker,'ROOT',install),patch.object(worker,'STATE',state),patch.object(worker,'get',side_effect=download),patch.object(worker.subprocess,'run',side_effect=AssertionError('No lint or service mutation')),patch.object(worker,'stop_web') as stop,patch.object(worker,'restart') as restart,patch.object(worker,'health') as health:
                worker.apply_update(candidate,'v0.1.0-lab.4')
                stop.assert_not_called();restart.assert_not_called();health.assert_called_once()
            self.assertEqual(before,target.stat().st_mtime_ns)
            self.assertEqual(json.loads((state/'version.json').read_text())['version'],manifest['version'])

    def test_hosted_health_requires_local_readiness_and_never_the_gui(self):
        with tempfile.TemporaryDirectory() as temp:
            root = pathlib.Path(temp)
            state = root / '.runtime-state/main'
            state.mkdir(parents=True)
            (state / 'management.json').write_text('{"mode":"hosted"}')
            class Response(io.BytesIO):
                status = 200
            seen = []
            class Client:
                def open(self, url, timeout):
                    seen.append(url)
                    return Response(b'{"service":"horus-main","management":"hosted","status":"ok"}')
            with patch.object(worker, 'ROOT', root), patch.object(worker.urllib.request, 'build_opener', return_value=Client()):
                worker.health()
            self.assertEqual(seen, ['http://127.0.0.1:18080/.well-known/horus-main'])
            class WrongClient:
                def open(self, *args, **kwargs):
                    return Response(b'{"service":"unrelated","status":"ok"}')
            with patch.object(worker, 'ROOT', root), patch.object(worker.urllib.request, 'build_opener', return_value=WrongClient()), patch.object(worker.time, 'sleep'):
                with self.assertRaisesRegex(RuntimeError, 'readiness'):
                    worker.health()

    def test_headless_update_cannot_reintroduce_graphical_controllers(self):
        with tempfile.TemporaryDirectory() as temp:
            root = pathlib.Path(temp)
            install, state = root / 'install', root / 'state'
            install.mkdir(); state.mkdir()
            (install / 'release.json').write_text('{"management_profile":"hosted-full"}')
            business = 'panel/src/Core/example.php'
            graphical = 'panel/src/Public/Controllers/Admin/TestController.php'
            entries = [(name, b'<?php echo "new";', tarfile.REGTYPE) for name in [business, graphical]]
            payload = self.archive(root, entries)
            manifest = self.manifest()
            manifest['sha256'] = hashlib.sha256(payload.read_bytes()).hexdigest()
            manifest['files'][graphical] = manifest['files'][business]
            candidate = {'version': manifest['version'], 'assets': {worker.MANIFEST: 'manifest', worker.PAYLOAD: 'payload'}}
            def download(url, *args, **kwargs):
                return json.dumps(manifest).encode() if url == 'manifest' else payload.read_bytes()
            with patch.object(worker, 'ROOT', install), patch.object(worker, 'STATE', state), patch.object(worker, 'get', side_effect=download), patch.object(worker, 'panel_user', contextlib.nullcontext), patch.object(worker.subprocess, 'run'), patch.object(worker, 'stop_web'), patch.object(worker, 'restart'), patch.object(worker, 'health'):
                worker.apply_update(candidate, 'v0.1.0-lab.4')
                self.assertTrue((install / business).is_file())
                self.assertFalse((install / graphical).exists())
                manifest['management_profile'] = 'local'
                with self.assertRaisesRegex(ValueError, 'profile'):
                    worker.validate_manifest(manifest, manifest['version'], 'v0.1.0-lab.4')

    def test_main_same_or_older_release_is_refused_before_download(self):
        for tag in ['v0.1.0-lab.4', 'v0.1.0-lab.3']:
            with patch.object(worker, 'get', side_effect=AssertionError('Must not download')):
                with self.assertRaisesRegex(ValueError, 'newer'):
                    worker.apply_update({'version': tag}, 'v0.1.0-lab.4')

    def manifest(self, content=b'<?php echo "new";'):
        return {'schema': 1, 'kind': 'code-only', 'role': 'main', 'repository': worker.REPOSITORY,
                'version': 'v0.1.0-lab.5', 'from_versions': ['v0.1.0-lab.4'], 'database_migrations': [],
                'sha256': '0' * 64, 'files': {'panel/src/Core/example.php': hashlib.sha256(content).hexdigest()}}

    def archive(self, directory, entries):
        file = directory / 'test.tar.gz'
        with tarfile.open(file, 'w:gz') as archive:
            for name, content, kind in entries:
                member = tarfile.TarInfo(name)
                member.type = kind
                member.size = len(content)
                archive.addfile(member, io.BytesIO(content))
        return file

    def test_versions_ignore_other_release_tags_and_sort_lab_numerically(self):
        self.assertGreater(worker.version('v0.1.0-lab.10'), worker.version('v0.1.0-lab.9'))
        self.assertGreater(worker.version('v0.1.0'), worker.version('v0.1.0-lab.99'))
        with self.assertRaises(ValueError):
            worker.version('native-controls-v1')

    def test_discovery_only_advertises_complete_update_releases(self):
        releases = [{'tag_name': 'v0.1.0-lab.9', 'draft': False, 'assets': []},
                    {'tag_name': 'v0.1.0-lab.5', 'draft': False, 'assets': [
                        {'name': name, 'url': worker.API + '/releases/assets/' + str(i)}
                        for i, name in enumerate([worker.MANIFEST, worker.PAYLOAD])]}]
        def download(url, *args, **kwargs):
            if '/releases?' not in url:
                self.assertTrue(kwargs.get('binary'), 'GitHub asset JSON requires octet-stream Accept')
            return json.dumps(releases if '/releases?' in url else self.manifest()).encode()
        with patch.object(worker, 'get', side_effect=download):
            self.assertEqual('v0.1.0-lab.5', worker.discover('v0.1.0-lab.4')['version'])
            self.assertIsNone(worker.discover('v0.1.0-lab.5'))

    def test_discovery_offers_compatible_intermediate_before_newest(self):
        releases = []
        for n in [5, 6]:
            releases.append({'tag_name': 'v0.1.0-lab.' + str(n), 'assets': [
                {'name': name, 'url': worker.API + '/releases/assets/' + str(n) + '/' + name}
                for name in [worker.MANIFEST, worker.PAYLOAD]]})
        def download(url, *args, **kwargs):
            if '/releases?' in url:
                return json.dumps(releases).encode()
            self.assertTrue(kwargs.get('binary'), 'Download the manifest contents, not asset metadata')
            manifest = self.manifest()
            if '/6/' in url:
                manifest.update(version='v0.1.0-lab.6', from_versions=['v0.1.0-lab.5'])
            return json.dumps(manifest).encode()
        with patch.object(worker, 'get', side_effect=download):
            self.assertEqual('v0.1.0-lab.5', worker.discover('v0.1.0-lab.4')['version'])

    def test_secrets_binaries_migrations_and_traversal_are_forbidden(self):
        for name in ['runtime/../php.ini', '/etc/passwd', 'panel/src/config/cluster/agent.json',
                     'panel/src/bin/php/bin/php', 'panel/src/content/test.php', 'panel/src/vendor/a.php',
                     'panel/src/Core/../../config/a.php', 'panel/src/migrations/a.php',
                     'deployment/setup.sh', 'installed.json', 'runtime/master.key']:
            self.assertFalse(worker.allowed(name), name)

    def test_activation_runtime_manifest_and_archive_preserve_private_boundaries(self):
        content = b'<?php /* public activation transport */'
        names = ('runtime/ActivationPublicListener.php', 'runtime/activation-relay.php')
        manifest = self.manifest()
        manifest['files'] = {name: hashlib.sha256(content).hexdigest() for name in names}
        self.assertEqual(worker.validate_manifest(manifest, manifest['version'], 'v0.1.0-lab.4'), manifest['files'])
        with tempfile.TemporaryDirectory() as temporary:
            directory = pathlib.Path(temporary)
            payload = self.archive(directory, [(name, content, tarfile.REGTYPE) for name in names])
            manifest['sha256'] = hashlib.sha256(payload.read_bytes()).hexdigest()
            worker.extract_checked(payload, manifest, directory / 'checked')
            for name in names:
                self.assertEqual((directory / 'checked' / name).read_bytes(), content)
            private = 'runtime/horus_activation/registry.json'
            payload = self.archive(directory, [(name, content, tarfile.REGTYPE) for name in names] + [(private, b'private fixture', tarfile.REGTYPE)])
            manifest['sha256'] = hashlib.sha256(payload.read_bytes()).hexdigest()
            with self.assertRaises(ValueError):
                worker.extract_checked(payload, manifest, directory / 'rejected')
        for name in ('runtime/horus_activation/registry.json', 'runtime/horus_activation/secret',
                     'runtime/activation/enrollment.json', 'runtime/tls/server.key',
                     '.runtime-state/main/enrollment.json', 'panel/src/config/horus_activation/registry.json',
                     'deployment/activation_agent.py', 'deployment/activation_config.py',
                     'deployment/install_activation.py', 'deployment/build_activation_package.py',
                     'runtime/ActivationPublicListener.py', 'runtime/activation-relay.php/../private.json'):
            with self.subTest(path=name):
                self.assertFalse(worker.allowed(name))
                rejected = dict(manifest, files=dict(manifest['files'], **{name: 'a' * 64}))
                with self.assertRaisesRegex(ValueError, 'Forbidden update file'):
                    worker.validate_manifest(rejected, rejected['version'], 'v0.1.0-lab.4')

    def test_manifest_requires_compatible_main_without_migrations(self):
        worker.validate_manifest(self.manifest(), 'v0.1.0-lab.5', 'v0.1.0-lab.4')
        for field, value in [('role', 'node'), ('repository', 'other/repo'), ('database_migrations', ['SQL']),
                             ('from_versions', ['v0.1.0-lab.3'])]:
            manifest = self.manifest()
            manifest[field] = value
            with self.assertRaises(ValueError):
                worker.validate_manifest(manifest, 'v0.1.0-lab.5', 'v0.1.0-lab.4')

    def test_archive_tampering_extra_files_and_symlinks_fail(self):
        with tempfile.TemporaryDirectory() as temp:
            root = pathlib.Path(temp)
            name = 'panel/src/Core/example.php'
            for entries in [[(name, b'wrong', tarfile.REGTYPE)],
                            [(name, b'<?php echo "new";', tarfile.REGTYPE), ('runtime/secret.php', b'x', tarfile.REGTYPE)],
                            [(name, b'', tarfile.SYMTYPE)], []]:
                payload = self.archive(root, entries)
                manifest = self.manifest()
                manifest['sha256'] = hashlib.sha256(payload.read_bytes()).hexdigest()
                with self.assertRaises(ValueError):
                    worker.extract_checked(payload, manifest, root / 'stage')

    def test_failed_health_rolls_back_and_preserves_version_and_config(self):
        self.exercise_apply(fail=True)

    def test_success_updates_code_and_version_but_preserves_config(self):
        self.exercise_apply(fail=False)

    def exercise_apply(self, fail):
        with tempfile.TemporaryDirectory() as temp:
            root = pathlib.Path(temp)
            install, state = root / 'install', root / 'state'
            state.mkdir()
            target = install / 'panel/src/Core/example.php'
            target.parent.mkdir(parents=True)
            target.write_bytes(b'old')
            (install / 'php.ini').write_bytes(b'private configuration')
            payload = self.archive(root, [(str(target.relative_to(install)).replace('\\', '/'), b'<?php echo "new";', tarfile.REGTYPE)])
            manifest = self.manifest()
            manifest['sha256'] = hashlib.sha256(payload.read_bytes()).hexdigest()
            candidate = {'version': manifest['version'], 'assets': {worker.MANIFEST: 'manifest', worker.PAYLOAD: 'payload'}}
            def download(url, *args, **kwargs):
                return json.dumps(manifest).encode() if url == 'manifest' else payload.read_bytes()
            with patch.object(worker, 'ROOT', install), patch.object(worker, 'STATE', state), \
                 patch.object(worker, 'get', side_effect=download), patch.object(worker, 'panel_user', contextlib.nullcontext), \
                 patch.object(worker.subprocess, 'run'), patch.object(worker, 'restart') as restart, \
                 patch.object(worker, 'health', side_effect=[RuntimeError('unhealthy'), None] if fail else [None]):
                if fail:
                    with self.assertRaisesRegex(RuntimeError, 'unhealthy'):
                        worker.apply_update(candidate, 'v0.1.0-lab.4')
                    self.assertEqual(b'old', target.read_bytes())
                    self.assertFalse((state / 'version.json').exists())
                    self.assertEqual(2, restart.call_count)
                else:
                    worker.apply_update(candidate, 'v0.1.0-lab.4')
                    self.assertEqual(b'<?php echo "new";', target.read_bytes())
                    self.assertEqual('v0.1.0-lab.5', json.loads((state / 'version.json').read_text())['version'])
                self.assertEqual(b'private configuration', (install / 'php.ini').read_bytes())

    def test_symlink_install_target_is_rejected(self):
        with tempfile.TemporaryDirectory() as temp:
            root = pathlib.Path(temp)
            try:
                (root / 'runtime').symlink_to(root / 'elsewhere', target_is_directory=True)
            except OSError:
                self.skipTest('Symlink privilege unavailable')
            with patch.object(worker, 'ROOT', root), self.assertRaises(ValueError):
                worker.target_path('runtime/LocalCore.php')


if __name__ == '__main__':
    unittest.main()
