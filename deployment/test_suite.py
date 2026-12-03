"""Reject mixed source revisions and independently checksummed but incompatible assets."""
import hashlib
import io
import json
import pathlib
import tarfile
import tempfile
import unittest
import build_suite as suite


class SuiteTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.root = pathlib.Path(self.temporary.name)
        self.identity = {'repository': 'mena50056/xcvm-independent', 'version': 'v0.1.0-lab.14',
                         'source_commit': 'a' * 40, 'source_sha256': 'b' * 64}
        self.files = {'main': 'main.tar.gz', 'node': 'node.tar.gz', 'hosted_main': 'hosted.tar.gz',
                      'gui': 'ui.tar.gz', 'catalog': 'catalog.json', 'main_update': 'update.json',
                      'main_payload': 'update.tar.gz', 'node_update': 'node-update.json', 'node_payload': 'node-update.tar.gz'}
        self.core = 'panel/src/Core/example.php'
        self.archive('node', {'release.json': json.dumps({**self.identity, 'role': 'node'}).encode()})
        node = (self.root / self.files['node']).read_bytes()
        self.node_package = {'path': 'deployment/node-package.tar.gz', 'sha256': hashlib.sha256(node).hexdigest(), 'version': self.identity['version']}
        self.main_metadata = {**self.identity, 'role': 'main', 'node_package': self.node_package}
        self.archive('main', {'release.json': json.dumps(self.main_metadata).encode(), self.core: b'code', self.node_package['path']: node})
        self.hosted_metadata = {**self.main_metadata, 'management_profile': 'hosted-full',
                               'runtime_sha256': {'runtime/bin/horus-management': hashlib.sha256(b'management').hexdigest()}}
        self.archive('hosted_main', {'release.json': json.dumps(self.hosted_metadata).encode(), self.core: b'code',
                                    self.node_package['path']: node, 'runtime/bin/horus-management': b'management'})
        self.gui(b'code')
        (self.root / self.files['catalog']).write_text(json.dumps({'version': self.identity['version'], 'source_commit': self.identity['source_commit'],
            'sha256': suite.digest(self.root / self.files['hosted_main']), 'package': str(self.root / self.files['hosted_main'])}))
        for key in ['main', 'node']:
            (self.root / self.files[key + '_payload']).write_bytes(b'private fixture')
            (self.root / self.files[key + '_update']).write_text(json.dumps({**self.identity, 'sha256': suite.digest(self.root / self.files[key + '_payload'])}))
        path=self.root/self.files['main_update'];value=json.loads(path.read_text())
        value['node_installer']={'asset':self.files['node'],'sha256':suite.digest(self.root/self.files['node'])}
        path.write_text(json.dumps(value))
        self.seal()

    def tearDown(self):
        self.temporary.cleanup()

    def archive(self, name, entries):
        with tarfile.open(self.root / self.files[name], 'w:gz') as archive:
            for path, data in entries.items():
                member = tarfile.TarInfo(path); member.size = len(data)
                archive.addfile(member, io.BytesIO(data))

    def gui(self, content, identity=None):
        self.archive('gui', {self.core: content, 'full-ui-source.json': json.dumps({'release': identity or self.identity,
            'source_sha256': {self.core: hashlib.sha256(content).hexdigest()}}).encode()})

    def seal(self):
        self.document = {'schema': 1, **self.identity, 'publication': 'private-candidate',
            'components': {name: {'file': file, 'sha256': suite.digest(self.root / file)} for name, file in self.files.items()}}
        (self.root / suite.MANIFEST).write_text(json.dumps(self.document))

    def test_matching_suite_is_accepted(self):
        self.assertEqual(suite.verify(self.root)['source_commit'], self.identity['source_commit'])

    def test_gui_of_another_commit_is_rejected_even_with_valid_checksums(self):
        self.gui(b'code', {**self.identity, 'source_commit': 'c' * 40}); self.seal()
        with self.assertRaisesRegex(ValueError, 'GUI identity'):
            suite.verify(self.root)

    def test_different_gui_business_source_is_rejected(self):
        self.gui(b'other code'); self.seal()
        with self.assertRaisesRegex(ValueError, 'source differ'):
            suite.verify(self.root)

    def test_update_of_another_release_is_rejected(self):
        path = self.root / self.files['main_update']; value = json.loads(path.read_text())
        value['version'] = 'v0.1.0-lab.13'; path.write_text(json.dumps(value)); self.seal()
        with self.assertRaisesRegex(ValueError, 'Update identity'):
            suite.verify(self.root)

    def test_changed_payload_is_rejected_before_opening_it(self):
        (self.root / self.files['node_payload']).write_bytes(b'changed')
        with self.assertRaisesRegex(ValueError, 'checksum mismatch'):
            suite.verify(self.root)

    def test_missing_and_escaping_component_paths_are_rejected(self):
        self.document['components']['node_payload']['file'] = '../outside'
        (self.root / suite.MANIFEST).write_text(json.dumps(self.document))
        with self.assertRaisesRegex(ValueError, 'component path'):
            suite.verify(self.root)
        self.seal(); del self.document['components']['catalog']
        (self.root / suite.MANIFEST).write_text(json.dumps(self.document))
        with self.assertRaisesRegex(ValueError, 'Incomplete'):
            suite.verify(self.root)


if __name__ == '__main__':
    unittest.main()
