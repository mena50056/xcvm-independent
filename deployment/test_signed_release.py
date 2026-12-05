"""Real Ed25519 verification plus fail-closed signed maintenance policy tests.

Root Linux runs also exercise real protected filesystem ancestry. Unprivileged
test runs isolate that one privilege boundary for the cryptographic unit tests;
the separate protected_path tests still exercise its real rejection behavior.
"""
import copy
import hashlib
import io
import json
import os
import pathlib
import shutil
import tarfile
import tempfile
import time
import unittest
from unittest.mock import patch

import build_signed_release as builder
import signed_release as signed


@unittest.skipUnless(shutil.which('openssl') and os.name == 'posix', 'OpenSSL/Linux required')
class SignatureTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='.horus-signing-test-', dir=pathlib.Path.home())
        self.root = pathlib.Path(self.temp.name)
        self.now = 1800000000
        self.key = self.root / 'offline/private.pem'
        self.public = self.root / 'offline/public.der'
        self.trust = self.root / 'trust.json'
        key_id = builder.generate_key(self.key, self.public, self.trust, self.now - 100, self.now + 100000)
        self.document = {'schema': 1, 'kind': 'horus-signed-release', 'repository': signed.REPOSITORY,
                         'version': 'v0.1.0-lab.15', 'source_commit': 'a' * 40, 'source_sha256': 'b' * 64,
                         'signing_key': key_id, 'sequence': 15, 'issued_at': self.now - 10,
                         'expires_at': self.now + 3600,
                         'from_versions': {role: ['v0.1.0-lab.14'] for role in ['main', 'node', 'gui']},
                         'compatibility': {'management_profile': 'hosted-full', 'database_migrations': []},
                         'artifacts': {}}
        for role, (name, _) in signed.ARTIFACTS.items():
            path = self.root / name
            path.write_bytes(('owned test artifact ' + role).encode())
            path.chmod(0o644)
            self.document['artifacts'][role] = {'file': name, 'sha256': builder.digest(path), 'bytes': path.stat().st_size}
        self.manifest, self.signature = self.root / signed.MANIFEST, self.root / signed.SIGNATURE
        builder.sign_document(self.document, self.key, self.manifest, self.signature)
        self.guard = None
        if os.geteuid() != 0:
            self.guard = patch.object(signed, 'protected_path', side_effect=lambda p, directory=False: pathlib.Path(p))
            self.guard.start()

    def tearDown(self):
        if self.guard:
            self.guard.stop()
        self.temp.cleanup()

    def verify(self):
        return signed.verify_release(self.manifest, self.signature, self.trust, now=self.now)

    def rewrite(self, document=None, signature=False):
        document = self.document if document is None else document
        self.manifest.write_bytes(signed.canonical(document))
        if signature:
            self.manifest.unlink()
            self.signature.unlink()
            builder.sign_document(document, self.key, self.manifest, self.signature)

    def test_real_signature_all_roles_compatibility_and_release_identity(self):
        result = self.verify()
        self.assertEqual(result, self.document)
        self.assertEqual(signed.release_id(result), hashlib.sha256(self.manifest.read_bytes()).hexdigest())
        for role, spec in result['artifacts'].items():
            self.assertEqual(signed.verify_artifact(result, role, self.root / spec['file']), self.root / spec['file'])
            signed.assert_compatible(result, role if role in ['main', 'node', 'gui'] else 'main', 'v0.1.0-lab.14', 14)

    def test_signature_tampering_rejected_by_actual_openssl(self):
        signature = bytearray(self.signature.read_bytes())
        signature[-1] ^= 1
        self.signature.write_bytes(signature)
        with self.assertRaisesRegex(ValueError, 'signature verification failed'):
            self.verify()

    def test_valid_schema_payload_edit_does_not_inherit_signature(self):
        changed = copy.deepcopy(self.document)
        changed['artifacts']['main_payload']['sha256'] = 'c' * 64
        self.rewrite(changed)
        with self.assertRaisesRegex(ValueError, 'signature verification failed'):
            self.verify()

    def test_untrusted_key_cannot_be_carried_by_the_package(self):
        changed = copy.deepcopy(self.document)
        changed['signing_key'] = 'f' * 64
        self.rewrite(changed)
        with self.assertRaisesRegex(ValueError, 'unknown or revoked'):
            self.verify()

    def test_trust_key_revocation_and_key_validity_are_enforced(self):
        original = json.loads(self.trust.read_bytes())
        for changes in [{'revoked': True}, {'not_before': self.now}, {'not_after': self.now + 10}]:
            trust = copy.deepcopy(original)
            trust['keys'][self.document['signing_key']].update(changes)
            self.trust.write_bytes(signed.canonical(trust))
            with self.assertRaises(ValueError):
                self.verify()

    def test_trust_public_key_fingerprint_cannot_be_substituted(self):
        trust = json.loads(self.trust.read_bytes())
        key = trust['keys'][self.document['signing_key']]
        key['public_key'] = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
        self.trust.write_bytes(signed.canonical(trust))
        with self.assertRaisesRegex(ValueError, 'fingerprint mismatch'):
            self.verify()

    def test_expiry_future_publication_and_clock_boundaries(self):
        for issued, expires in [(self.now - 20, self.now), (self.now + 301, self.now + 400)]:
            changed = copy.deepcopy(self.document)
            changed.update(issued_at=issued, expires_at=expires)
            self.rewrite(changed, signature=True)
            with self.assertRaisesRegex(ValueError, 'expired or is not yet valid'):
                self.verify()

    def test_trust_minimum_sequence_and_consumer_highwater_both_required(self):
        trust = json.loads(self.trust.read_bytes())
        trust['min_sequence'] = 16
        self.trust.write_bytes(signed.canonical(trust))
        with self.assertRaisesRegex(ValueError, 'pinned sequence'):
            self.verify()
        for previous in [15, 16]:
            with self.assertRaisesRegex(ValueError, 'replay or sequence downgrade'):
                signed.assert_compatible(self.document, 'main', 'v0.1.0-lab.14', previous)

    def test_incompatible_current_version_role_and_downgrade_fail_closed(self):
        for role, current in [('main', 'v0.1.0-lab.13'), ('main', 'v0.1.0-lab.15'), ('unknown', 'v0.1.0-lab.14')]:
            with self.assertRaises(ValueError):
                signed.assert_compatible(self.document, role, current, 0)

    def test_duplicate_top_level_and_nested_fields_are_rejected(self):
        raw = self.manifest.read_bytes()
        for data in [raw.replace(b'"schema":1', b'"schema":1,"schema":1'),
                     raw.replace(b'"bytes":', b'"bytes":1,"bytes":', 1)]:
            self.manifest.write_bytes(data)
            with self.assertRaisesRegex(ValueError, 'Duplicate'):
                self.verify()

    def test_alternate_json_whitespace_or_field_order_is_not_accepted(self):
        self.manifest.write_text(json.dumps(self.document, indent=2))
        with self.assertRaisesRegex(ValueError, 'canonical encoding'):
            self.verify()

    def test_unknown_fields_paths_and_hook_commands_are_not_signed_capabilities(self):
        mutations = [lambda d: d.update(command='untrusted'),
                     lambda d: d['compatibility'].update(hook='untrusted'),
                     lambda d: d['artifacts']['bootstrap'].update(file='../hook.py'),
                     lambda d: d['artifacts'].update(extra={'file': 'hook.py', 'bytes': 1, 'sha256': 'a' * 64}),
                     lambda d: d['compatibility'].update(database_migrations=['unsafe.sql']),
                     lambda d: d['from_versions'].update(proxy=['v0.1.0-lab.14'])]
        for mutate in mutations:
            changed = copy.deepcopy(self.document)
            mutate(changed)
            self.rewrite(changed)
            with self.assertRaises(ValueError):
                self.verify()

    def test_bool_numbers_nested_objects_and_nonfinite_values_are_refused(self):
        changes = [lambda d: d.update(sequence=True), lambda d: d.update(expires_at=1.5),
                   lambda d: d['artifacts']['gui'].update(bytes=True),
                   lambda d: d['from_versions'].update(gui=[{}]),
                   lambda d: d['from_versions'].update(gui=['v0.1.0-lab.14', 'v0.1.0-lab.14'])]
        for mutate in changes:
            changed = copy.deepcopy(self.document)
            mutate(changed)
            with self.assertRaises(ValueError):
                signed.validate_document(changed)
        self.manifest.write_bytes(self.manifest.read_bytes().replace(b'"sequence":15', b'"sequence":NaN'))
        with self.assertRaises(ValueError):
            self.verify()

    def test_signature_short_oversized_or_symlink_is_rejected(self):
        for data in [b'', b'a' * 63, b'a' * 65]:
            self.signature.write_bytes(data)
            with self.assertRaises(ValueError):
                self.verify()
        self.signature.unlink()
        self.signature.symlink_to(self.public)
        with self.assertRaises(OSError):
            self.verify()

    def test_artifact_same_length_tamper_truncation_and_wrong_name(self):
        path = self.root / self.document['artifacts']['gui']['file']
        original = path.read_bytes()
        for data in [b'X' * len(original), original[:-1]]:
            path.write_bytes(data)
            with self.assertRaisesRegex(ValueError, 'artifact (checksum|size) mismatch'):
                signed.verify_artifact(self.document, 'gui', path)
        with self.assertRaisesRegex(ValueError, 'filename mismatch'):
            signed.verify_artifact(self.document, 'gui', self.public)

    def test_signer_does_not_replace_keys_or_envelopes(self):
        with self.assertRaisesRegex(ValueError, 'replace'):
            builder.generate_key(self.key, self.public, self.trust, 0, self.now)
        with self.assertRaisesRegex(ValueError, 'replace'):
            builder.sign_document(self.document, self.key, self.manifest, self.signature)
        self.key.chmod(0o644)
        with self.assertRaisesRegex(ValueError, 'owner-only'):
            builder.sign_document(self.document, self.key, self.root/'new.json', self.root/'new.sig')

    def test_builder_signs_realistic_large_MAIN_component_without_widening_envelope(self):
        import build_suite
        source=self.root/'source';source.mkdir();suite=self.root/'verified-suite';suite.mkdir();output=self.root/'signed-output'
        for name in signed.BOOTSTRAP_FILES-{'deployment/worker.py'}:
            p=source/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b'# reviewed synthetic helper\n')
        identity={key:self.document[key] for key in ['repository','version','source_commit','source_sha256']}
        (suite/build_suite.MANIFEST).write_text(json.dumps({'schema':1,**identity}))
        main={'schema':1,**identity,'from_versions':['v0.1.0-lab.14'],'files':{'panel/src/Core/RealisticModule'+str(i)+'/Handler.php':'d'*64 for i in range(5600)}}
        node={'schema':1,**identity,'from_versions':['v0.1.0-lab.14'],'files':{'panel/src/bin/xc_agent/xc_agent':'e'*64}}
        for role,(name,_) in signed.ARTIFACTS.items():
            if role=='bootstrap':continue
            data=json.dumps(main).encode() if role=='main_manifest' else json.dumps(node).encode() if role=='node_manifest' else ('already verified synthetic '+role).encode()
            (suite/name).write_bytes(data)
        self.assertGreater((suite/signed.ARTIFACTS['main_manifest'][0]).stat().st_size,signed.MAX_MANIFEST)
        # Suite-byte and Git-source validity are upstream boundaries here; this
        # regression exercises the actual builder/Ed25519 path after them.
        with patch.object(build_suite,'verify',return_value={'schema':1,**identity}),patch.object(builder.subprocess,'check_output',side_effect=[identity['source_commit']+'\n','']):
            result=builder.build(suite,source,output,self.key,15,self.now-10,self.now+3600,self.document['from_versions'])
        verified=signed.verify_release(output/signed.MANIFEST,output/signed.SIGNATURE,self.trust,now=self.now)
        self.assertEqual(verified,result);self.assertEqual(builder.component_json(output/signed.ARTIFACTS['main_manifest'][0],'main_manifest'),main)
        self.assertLess((output/signed.MANIFEST).stat().st_size,signed.MAX_MANIFEST)
        with self.assertRaisesRegex(ValueError,'exceeds limit'):signed.strict_json(b'{"padding":"'+b'x'*signed.MAX_MANIFEST+b'"}')


class ComponentParserTests(unittest.TestCase):
    def setUp(self):self.temp=tempfile.TemporaryDirectory();self.path=pathlib.Path(self.temp.name)/'component.json'
    def tearDown(self):self.temp.cleanup()
    def test_component_bounds_and_strict_JSON_policy_are_role_specific(self):
        large=json.dumps({'files':{'module'+str(i):'a'*64 for i in range(1200)}}).encode();self.assertGreater(len(large),signed.MAX_MANIFEST);self.path.write_bytes(large)
        self.assertEqual(len(builder.component_json(self.path,'main_manifest')['files']),1200)
        with self.assertRaises(ValueError):builder.component_json(self.path,'node_manifest')
        for raw in [b'{"a":1,"a":2}',b'{"nested":{"a":1,"a":2}}',b'{"a":NaN}',b'{"a":Infinity}',b'[]',b'\xff']:
            self.path.write_bytes(raw)
            with self.assertRaises(ValueError):builder.component_json(self.path,'main_manifest')
        self.path.write_bytes(b'x'*(signed.ARTIFACTS['main_manifest'][1]+1))
        with self.assertRaises(ValueError):builder.component_json(self.path,'main_manifest')
        with self.assertRaisesRegex(ValueError,'Unsupported component'):builder.component_json(self.path,'gui')


class BootstrapTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = pathlib.Path(self.temp.name)

    def tearDown(self):
        self.temp.cleanup()

    def archive(self, change=None):
        records = [(name, b'# reviewed helper\n', tarfile.REGTYPE, 0o644, 0) for name in sorted(signed.BOOTSTRAP_FILES)]
        if change:
            records = change(records)
        path = self.root / signed.ARTIFACTS['bootstrap'][0]
        with tarfile.open(path, 'w:gz', format=tarfile.USTAR_FORMAT) as archive:
            for name, content, kind, mode, uid in records:
                member = tarfile.TarInfo(name)
                member.type, member.mode, member.uid = kind, mode, uid
                member.size = len(content) if kind == tarfile.REGTYPE else 0
                member.linkname = '/etc/shadow' if kind != tarfile.REGTYPE else ''
                archive.addfile(member, io.BytesIO(content) if member.isfile() else None)
        return path

    def test_fixed_helpers_are_hashed_without_extraction(self):
        result = signed.validate_bootstrap(self.archive())
        self.assertEqual(set(result), signed.BOOTSTRAP_FILES)
        self.assertFalse((self.root/'deployment').exists())

    def test_path_escape_symlink_duplicate_unknown_writable_and_owner_members_refused(self):
        changes = [lambda r: r+[('../escape.py', b'bad', tarfile.REGTYPE, 0o644, 0)],
                   lambda r: r+[('/etc/hook.py', b'bad', tarfile.REGTYPE, 0o644, 0)],
                   lambda r: r+[('deployment/hook.py', b'bad', tarfile.REGTYPE, 0o644, 0)],
                   lambda r: r+[r[0]],
                   lambda r: [(r[0][0], b'', tarfile.SYMTYPE, 0o644, 0)]+r[1:],
                   lambda r: [(r[0][0], b'bad', tarfile.REGTYPE, 0o666, 0)]+r[1:],
                   lambda r: [(r[0][0], b'bad', tarfile.REGTYPE, 0o644, 1000)]+r[1:]]
        for change in changes:
            with self.assertRaisesRegex(ValueError, 'unsafe bootstrap'):
                signed.validate_bootstrap(self.archive(change))

    def test_missing_helpers_and_mismatched_worker_alias_are_refused(self):
        with self.assertRaisesRegex(ValueError, 'missing'):
            signed.validate_bootstrap(self.archive(lambda r: [v for v in r if v[0] != 'deployment/install.py']))
        with self.assertRaisesRegex(ValueError, 'alias'):
            signed.validate_bootstrap(self.archive(lambda r: [(n, b'other' if n=='deployment/worker.py' else b'reviewed', t, m, u) for n,c,t,m,u in r]))

    def test_legacy_bootstrap_without_platform_dependency_stays_valid(self):
        result=signed.validate_bootstrap(self.archive(lambda r: [v for v in r if v[0]!='deployment/platforms.py']))
        self.assertEqual(set(result),signed.BOOTSTRAP_FILES-{'deployment/platforms.py'})

    def test_imported_platform_helper_cannot_be_omitted_from_new_bootstrap(self):
        def importing(records):
            return [(n,b'from platforms import release_platforms\n' if n in ['deployment/update_worker.py','deployment/worker.py'] else c,t,m,u)
                    for n,c,t,m,u in records if n!='deployment/platforms.py']
        with self.assertRaisesRegex(ValueError,'platform bootstrap helper is missing'):
            signed.validate_bootstrap(self.archive(importing))

    def test_builder_only_packages_the_fixed_reviewed_helpers(self):
        source = self.root/'source'
        for name in signed.BOOTSTRAP_FILES-{'deployment/worker.py'}:
            p = source/name
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_bytes(b'# reviewed module\n')
        output = self.root/'bootstrap.tar.gz'
        builder.bootstrap_archive(source, output)
        self.assertEqual(set(signed.validate_bootstrap(output)), signed.BOOTSTRAP_FILES)


@unittest.skipUnless(os.name == 'posix', 'POSIX filesystem ownership required')
class FilesystemTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='.horus-trust-test-', dir=pathlib.Path.home())
        self.root = pathlib.Path(self.temp.name)
        self.file = self.root/'trust.json'
        self.file.write_text('{}')
        self.file.chmod(0o600)

    def tearDown(self):
        self.temp.cleanup()

    def test_root_protected_file_or_unprivileged_owner_is_checked(self):
        if os.geteuid()==0:
            self.assertEqual(signed.protected_path(self.file), self.file)
        else:
            with self.assertRaisesRegex(ValueError, 'Root-owned'):
                signed.protected_path(self.file)

    def test_writable_ancestor_or_symlink_never_supplies_trust(self):
        self.root.chmod(0o777)
        with self.assertRaises(ValueError):
            signed.protected_path(self.file)
        self.root.chmod(0o700)
        link=self.root/'link.json'
        link.symlink_to(self.file)
        with self.assertRaises(ValueError):
            signed.protected_path(link)

    def test_fifo_is_refused_without_blocking_and_oversize_document_is_bounded(self):
        fifo=self.root/'pipe'
        os.mkfifo(fifo)
        with self.assertRaises(ValueError):
            signed._read(fifo, 64)
        self.file.write_bytes(b'X'*(signed.MAX_MANIFEST+1))
        with self.assertRaises(ValueError):
            signed._read(self.file, signed.MAX_MANIFEST)


if __name__ == '__main__':
    unittest.main()
