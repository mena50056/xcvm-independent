"""The contextual manual ships as verified server data, never as a public dump."""
import hashlib
import io
import json
import pathlib
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import build
import build_full_ui
import maintenance_runtime

ROOT = pathlib.Path(__file__).resolve().parents[1]
PREFIX = 'panel/src/resources/manual/'
PAGE_FIELDS = (
    'id', 'scope', 'route', 'title_ar', 'category', 'summary', 'prerequisites',
    'steps', 'fields', 'actions', 'verification', 'troubleshooting', 'related', 'kind',
)


def archive(path, files):
    with tarfile.open(path, 'w:gz') as output:
        for name, data in files.items():
            member = tarfile.TarInfo(name)
            member.size = len(data)
            output.addfile(member, io.BytesIO(data))


class ManualPackage(unittest.TestCase):
    def test_server_catalog_is_current_and_contains_only_reader_fields(self):
        original = sorted((ROOT / 'docs/manual/pages').glob('*.json'))
        runtime = sorted((ROOT / PREFIX / 'pages').glob('*.json'))
        self.assertGreater(len(original), 0)
        self.assertEqual([p.name for p in original], [p.name for p in runtime])
        identifiers = set()
        for source, generated in zip(original, runtime):
            expected = [
                {key: row[key] for key in PAGE_FIELDS if key in row}
                for row in json.loads(source.read_text(encoding='utf-8'))['pages']
            ]
            document = json.loads(generated.read_text(encoding='utf-8'))
            self.assertEqual(document['pages'], expected, generated.name)
            for row in document['pages']:
                self.assertNotIn('sources', row)
                self.assertNotIn(row['id'], identifiers)
                identifiers.add(row['id'])
        self.assertGreaterEqual(len(identifiers), 223)
        public = ROOT / 'panel/src/Public'
        self.assertFalse(list(public.rglob('index-ar.html')))
        for path in public.rglob('*.json'):
            self.assertFalse('manual' in path.parts or path.name in {p.name for p in original}, path)

    def test_full_GUI_archive_hashes_protected_manual_data_for_updates(self):
        packaged = list(build_full_ui.sources())
        files = dict(packaged)
        for name in ['hosted-ui/server/UsageGuide.php','hosted-ui/public/assets/usage-guide.js','hosted-ui/public/assets/usage-guide.css']:
            self.assertIn(name, files)
            self.assertTrue(maintenance_runtime.SystemBackend._gui_name(name), name)
        self.assertIn(PREFIX + 'settings.json', files)
        self.assertEqual(len(packaged), len(files), 'Duplicate archive member')
        selected = {name: path for name, path in files.items() if name.startswith(PREFIX)}
        self.assertGreaterEqual(len(selected), 4, 'The full GUI must ship every manual page catalog')
        self.assertFalse(any(name.startswith('docs/manual/') for name in files))
        self.assertFalse(any('/Public/' in name for name in selected))
        for name in selected:
            self.assertTrue(maintenance_runtime.SystemBackend._gui_name(name), name)
        release = {'repository': 'mena50056/xcvm-independent', 'version': 'v0.1.0-lab.17',
                   'source_commit': 'a' * 40, 'source_sha256': 'b' * 64}
        with tempfile.TemporaryDirectory() as temporary:
            target = pathlib.Path(temporary) / 'manual-ui.tar.gz'

            def proxies(arguments, **options):
                directory = pathlib.Path(arguments[arguments.index('--out') + 1])
                directory.mkdir()
                (directory / 'map.php').write_text('<?php return [];', encoding='utf-8')

            with patch.object(build_full_ui, 'sources', return_value=sorted(selected.items())), \
                    patch.object(build_full_ui.subprocess, 'run', side_effect=proxies):
                build_full_ui.build(target, release=release)
            with tarfile.open(target) as bundle:
                metadata = json.load(bundle.extractfile('full-ui-source.json'))
                self.assertEqual(set(bundle.getnames()), set(selected) | {'generated-proxies/map.php', 'full-ui-source.json'})
                for name, path in selected.items():
                    data = bundle.extractfile(name).read()
                    self.assertEqual(data, path.read_bytes())
                    self.assertEqual(metadata['source_sha256'][name], hashlib.sha256(data).hexdigest())
            backend = maintenance_runtime.SystemBackend.__new__(maintenance_runtime.SystemBackend)
            self.assertEqual(backend._prepare_gui(release, target)['metadata'], metadata)

    def test_sanitized_checkout_keeps_manual_outside_the_document_root(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary)
            source = root / 'original'
            protected = source / PREFIX / 'pages'
            protected.mkdir(parents=True)
            (protected / 'fixture.json').write_text('{"pages":[]}', encoding='utf-8')
            for name in ['README.md', 'NOTICE.md', '.gitignore', 'LICENSE', '.github/workflows/verify.yml']:
                path = source / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text('fixture', encoding='utf-8')
            (source / 'private').mkdir()
            (source / 'private/credentials.json').write_text('DO-NOT-SHIP', encoding='utf-8')
            with patch.object(build, 'PROJECT', source):
                output = build.copy_source(root / 'sanitized')
            self.assertEqual((output / PREFIX / 'pages/fixture.json').read_bytes(), (protected / 'fixture.json').read_bytes())
            self.assertFalse((output / 'private').exists())
            self.assertFalse((output / 'panel/src/Public/resources/manual').exists())

    def test_MAIN_keeps_manual_but_load_balancer_does_not_receive_GUI_data(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary)
            source = root / 'source'
            (source / 'deployment').mkdir(parents=True)
            (source / 'deployment/repository.json').write_text(json.dumps({'repository': 'mena50056/xcvm-independent'}))
            (source / 'deployment/native-agent.json').write_text(json.dumps({'binary_sha256': hashlib.sha256(b'agent').hexdigest()}))
            for name in ['install.py', 'fetch_release.py', 'platforms.py', 'bootstrap-main-ip.sh']:
                (source / 'deployment' / name).write_text('fixture')
            data = b'{"pages":[{"id":"player:live"}]}'
            manual = source / PREFIX / 'pages/fixture.json'
            manual.parent.mkdir(parents=True)
            manual.write_bytes(data)
            php = {'bin/php/bin/php': b'php'}
            for name in ['redis.so', 'igbinary.so', 'ssh2.so', 'maxminddb.so', 'opcache.so']:
                php['bin/php/lib/php/extensions/abi/' + name] = name.encode()
            archive(root / 'php.tar.gz', php)
            archive(root / 'tools.tar.gz', {'bin/xc_agent/xc_agent': b'agent', 'bin/xc_fanout/xc_fanout': b'fanout'})
            output = root / 'output'
            build.build(source, output, root / 'php.tar.gz', root / 'tools.tar.gz', 'v0.1.0-lab.17')
            name = PREFIX + 'pages/fixture.json'
            with tarfile.open(output / 'xcvm-independent-main-linux-amd64.tar.gz') as main:
                self.assertEqual(main.extractfile(name).read(), data)
            with tarfile.open(output / 'xcvm-independent-node-linux-amd64.tar.gz') as node:
                self.assertNotIn(name, node.getnames())
                self.assertFalse(any(n.startswith(PREFIX) for n in node.getnames()))


if __name__ == '__main__':
    unittest.main()
