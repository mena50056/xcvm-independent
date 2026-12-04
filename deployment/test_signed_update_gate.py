"""Root integration: old MAIN/LB apply entry points cannot bypass signed mode."""
import copy
import json
import os
import pathlib
import shutil
import tempfile
import time
import unittest
from unittest.mock import patch

import build_signed_release as builder
import node_update
import signed_release as signed
import update_worker as worker


@unittest.skipUnless(os.name == 'posix' and os.geteuid() == 0 and shutil.which('openssl'), 'Root/OpenSSL integration required')
class SignedUpdateGateTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='.horus-gate-test-',dir=pathlib.Path.home())
        self.base=pathlib.Path(self.temp.name);self.root=self.base/'main';self.state=self.base/'state';self.catalog=self.base/'catalog'
        for path in [self.root,self.state,self.catalog]:path.mkdir(mode=0o755)
        self.config=self.base/'configuration.json';self.trust=self.base/'trust.json';key=self.base/'offline/key.pem';public=self.base/'offline/public.der';now=int(time.time())
        signer=builder.generate_key(key,public,self.trust,now-300,now+10000)
        self.document={'schema':1,'kind':'horus-signed-release','repository':signed.REPOSITORY,'version':'v0.1.0-lab.15','source_commit':'a'*40,'source_sha256':'b'*64,'signing_key':signer,'sequence':15,'issued_at':now-10,'expires_at':now+3600,'from_versions':{r:['v0.1.0-lab.14'] for r in ['main','node','gui']},'compatibility':{'management_profile':'hosted-full','database_migrations':[]},'artifacts':{}}
        content={role:('root-staged signed '+role).encode() for role in signed.ARTIFACTS}
        import hashlib
        for role,(name,_) in signed.ARTIFACTS.items():self.document['artifacts'][role]={'file':name,'bytes':len(content[role]),'sha256':hashlib.sha256(content[role]).hexdigest()}
        self.release_id=signed.release_id(self.document);self.release=self.catalog/self.release_id;self.release.mkdir(mode=0o755)
        for role,record in self.document['artifacts'].items():(self.release/record['file']).write_bytes(content[role])
        builder.sign_document(self.document,key,self.release/signed.MANIFEST,self.release/signed.SIGNATURE)
        self.attestation={'manifest':str(self.release/signed.MANIFEST),'signature':str(self.release/signed.SIGNATURE),'trust':str(self.trust),'release_id':self.release_id}
        self.marker=self.state/'signed-mode.json';self.marker.write_text(json.dumps({'schema':1,'config':str(self.config)}));self.marker.chmod(0o600)
        self.patches=[patch.object(worker,'ROOT',self.root),patch.object(worker,'STATE',self.state)]
        for p in self.patches:p.start()
        self.set_role('main')

    def tearDown(self):
        for p in reversed(self.patches):p.stop()
        self.temp.cleanup()

    def set_role(self,role):
        self.config.write_text(json.dumps({'schema':1,'role':role,'root':str(self.root),'state':str(self.base/'transactions'),'update_state':str(self.state),'trust':str(self.trust),'catalog':str(self.catalog)}));self.config.chmod(0o600)

    def candidate(self,role='main'):
        roles=['main_manifest','main_payload','node_installer'] if role=='main' else ['node_manifest','node_payload']
        return {'version':self.document['version'],'assets':{self.document['artifacts'][r]['file']:str(self.release/self.document['artifacts'][r]['file']) for r in roles},'signed_release':copy.deepcopy(self.attestation)}

    def test_actual_signature_gate_accepts_exact_local_MAIN_and_LB_artifacts(self):
        self.assertEqual(worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14'),self.document)
        self.set_role('node')
        self.assertEqual(worker.signed_update_gate(self.candidate('node'),'v0.1.0-lab.14','node'),self.document)

    def test_unsigned_old_entry_points_refuse_before_network_backups_or_mutation(self):
        for role,apply in [('main',worker.apply_update),('node',node_update.apply)]:
            self.set_role(role);item=self.candidate(role);del item['signed_release']
            with patch.object(worker,'get',side_effect=AssertionError('No network')),patch.object(worker,'stop_web',side_effect=AssertionError('No stop')):
                with self.assertRaisesRegex(ValueError,'release attestation'):apply(item,'v0.1.0-lab.14')
            self.assertFalse((self.state/'backups').exists())

    def test_foreign_trust_signature_release_identity_urls_or_extra_assets_are_refused(self):
        changes=[lambda c:c['signed_release'].update(trust='/etc/attacker.json'),lambda c:c['signed_release'].update(release_id='f'*64),lambda c:c['signed_release'].update(signature=str(self.release/'other.sig')),lambda c:c['signed_release'].update(skip=True),lambda c:c.update(version='v0.1.0-lab.16'),lambda c:c['assets'].update({worker.PAYLOAD:'https://github.com/untrusted/payload'}),lambda c:c['assets'].update(extra=str(self.trust))]
        for mutate in changes:
            item=self.candidate();mutate(item)
            with self.subTest(item=item['signed_release'].get('release_id')):
                with self.assertRaises((ValueError,OSError)):worker.signed_update_gate(item,'v0.1.0-lab.14')

    def test_valid_artifact_from_another_release_directory_is_not_a_substitute(self):
        other=self.base/'other';other.mkdir();path=other/worker.PAYLOAD;shutil.copyfile(self.release/worker.PAYLOAD,path);item=self.candidate();item['assets'][worker.PAYLOAD]=str(path)
        with self.assertRaisesRegex(ValueError,'local artifact paths'):worker.signed_update_gate(item,'v0.1.0-lab.14')

    def test_protected_marker_or_configuration_is_not_a_web_controlled_bypass(self):
        self.marker.chmod(0o666)
        with self.assertRaisesRegex(ValueError,'Root-owned'):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14')
        self.marker.chmod(0o600);os.chown(self.marker,1001,1001)
        with self.assertRaisesRegex(ValueError,'Root-owned'):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14')
        os.chown(self.marker,0,0);self.config.chmod(0o666)
        with self.assertRaisesRegex(ValueError,'Root-owned'):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14')
        self.config.chmod(0o600);self.marker.unlink();self.marker.symlink_to(self.config)
        with self.assertRaisesRegex(ValueError,'Root-owned'):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14')

    def test_malformed_marker_config_or_cross_role_config_fails_closed(self):
        for value in [{}, {'schema':True,'config':str(self.config)}, {'schema':1,'config':str(self.config),'allow_unsigned':True}]:
            self.marker.write_text(json.dumps(value))
            with self.assertRaises(ValueError):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14')
        self.marker.write_text(json.dumps({'schema':1,'config':str(self.config)}));self.set_role('node')
        with self.assertRaisesRegex(ValueError,'configuration mismatch'):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14')

    def test_payload_edit_and_incompatible_current_version_are_rechecked(self):
        with self.assertRaisesRegex(ValueError,'not compatible'):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.13')
        payload=self.release/worker.PAYLOAD;raw=payload.read_bytes();payload.write_bytes(b'X'*len(raw))
        with self.assertRaisesRegex(ValueError,'checksum mismatch'):worker.signed_update_gate(self.candidate(),'v0.1.0-lab.14')

    def test_absent_enrollment_preserves_explicit_legacy_deployment_behavior(self):
        self.marker.unlink()
        self.assertIsNone(worker.signed_update_gate({},'not-evaluated'))


if __name__=='__main__':unittest.main()
