"""Dangerous lifecycle operations must fail before touching a non-owned installation."""
import importlib.util,pathlib,tempfile,json,unittest,hashlib,sys
from unittest.mock import patch
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('lifecycle_remote',ROOT/'deployment/lifecycle_remote.py');remote=importlib.util.module_from_spec(spec);spec.loader.exec_module(remote)
class LifecycleRemote(unittest.TestCase):
 def test_package_repair_reports_restarts_without_restarting_its_own_worker(self):
  with patch.object(remote,'run',side_effect=[b'pending configuration',b'',b'']) as commands,patch.object(remote.subprocess,'run',return_value=type('Result',(),{'returncode':1})()) as configure:
   remote.repair_package_manager()
   self.assertEqual(configure.call_args.kwargs['env']['NEEDRESTART_MODE'],'l')
   for call in commands.call_args_list[1:]:self.assertEqual(call.kwargs['env']['NEEDRESTART_MODE'],'l')
 def test_public_https_chain_takes_precedence_over_initial_local_identity(self):
  with tempfile.TemporaryDirectory() as d:
   root=pathlib.Path(d);(root/'tls').mkdir();(root/'tls/server.crt').write_text('initial local identity')
   self.assertEqual(remote.main_certificate(root),'initial local identity')
   (root/'tls/public-server.crt').write_text('active public HTTPS chain')
   self.assertEqual(remote.main_certificate(root),'active public HTTPS chain')
 def test_server_aliases_share_one_remote_mutation_lock(self):
  with tempfile.TemporaryDirectory() as d:
   with remote.server_lock(pathlib.Path(d)):
    with self.assertRaisesRegex(ValueError,'BUSY'):remote.server_lock(pathlib.Path(d),timeout=0)
   with remote.server_lock(pathlib.Path(d),timeout=0):pass
 def test_wrong_main_identity_cannot_start_a_reset(self):
  with tempfile.TemporaryDirectory() as d:
   work=pathlib.Path(d);(work/'options.json').write_text(json.dumps({'ip':'192.0.2.1'}))
   with patch.object(remote,'inspect',return_value={'installed':True,'instance':'another-main'}),patch.object(remote,'run',side_effect=AssertionError('No command may run')):
    with self.assertRaisesRegex(ValueError,'CURRENT_MAIN_REQUIRED'):remote.backup_and_clear(work,'expected-main')
   self.assertFalse((work/'backup').exists())
 def test_unrelated_databases_block_reinstall(self):
  with patch.object(remote,'run',return_value=b'mysql\ninformation_schema\nxcvm_lab_main\nunrelated_customer\n') as command:
   with self.assertRaisesRegex(ValueError,'DEDICATED_SERVER_REQUIRED'):remote.dedicated()
   self.assertEqual(command.call_count,1)
 def test_bad_package_does_not_extract(self):
  with tempfile.TemporaryDirectory() as d:
   work=pathlib.Path(d);(work/'main.tar.gz').write_bytes(b'tampered')
   with self.assertRaisesRegex(ValueError,'PACKAGE_UNAVAILABLE'):remote.stage_package(work,'0'*64)
   self.assertFalse((work/'stage').exists())
 def test_fresh_cleanup_cannot_remove_another_installation(self):
  with tempfile.TemporaryDirectory() as d:
   work=pathlib.Path(d)/'job';work.mkdir();(work/'stage').mkdir();(work/'install-begun.json').write_text('{}');(work/'stage/release.json').write_text(json.dumps({'source_sha256':'expected'}));main=pathlib.Path(d)/'main';main.mkdir();(main/'release.json').write_text(json.dumps({'repository':'another/application','role':'main','source_sha256':'other'}));(main/'preserve').write_text('data')
   with patch.object(remote,'ROOT',main),patch.object(remote,'run',side_effect=AssertionError('No command may run')):
    with self.assertRaisesRegex(ValueError,'RECOVERY_REQUIRED'):remote.cleanup_fresh(work)
   self.assertEqual((main/'preserve').read_text(),'data')
 def test_control_job_paths_cannot_escape_the_root_job_container(self):
  source=(ROOT/'deployment/lifecycle_remote.py').read_text()
  self.assertIn("r'/root/horus-bootstrap/[a-f0-9]{32}'",source)
  self.assertIn("work.is_symlink()",source)
 def test_failed_rollback_is_distinguished_from_verified_restore(self):
  with tempfile.TemporaryDirectory() as d:
   work=pathlib.Path(d);(work/'options.json').write_text(json.dumps({'action':'reinstall'}));(work/'backup').mkdir();(work/'backup/mutation-started.json').write_text('{}')
   with patch.object(remote,'rollback',side_effect=RuntimeError('failed')):remote.recover(work)
   status=json.loads((work/'status.json').read_text());self.assertTrue(status['needs_attention']);self.assertFalse(status['rollback'])
   with patch.object(remote,'rollback',return_value=None):remote.recover(work)
   status=json.loads((work/'status.json').read_text());self.assertTrue(status['rollback']);self.assertFalse(status['needs_attention'])
 def test_terminal_cleanup_retains_customer_backup_and_raw_log(self):
  with tempfile.TemporaryDirectory() as d:
   work=pathlib.Path(d);(work/'stage').mkdir();(work/'stage/release.json').write_text(json.dumps({'role':'main','repository':remote.REPOSITORY}));(work/'main.tar.gz').write_bytes(b'build-only');(work/'options.json').write_text(json.dumps({'package_sha256':hashlib.sha256(b'build-only').hexdigest()}));(work/'status.json').write_text(json.dumps({'state':'failed','rollback':True}));(work/'backup').mkdir();(work/'backup/customer.sql').write_text('preserve');(work/'install.log').write_text('diagnostic')
   remote.clean_artifacts(work);self.assertFalse((work/'stage').exists());self.assertFalse((work/'main.tar.gz').exists());self.assertEqual((work/'backup/customer.sql').read_text(),'preserve');self.assertTrue((work/'install.log').exists())
if __name__=='__main__':unittest.main()
