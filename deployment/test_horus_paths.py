import pathlib,tempfile,unittest,sys,json,subprocess
from unittest.mock import patch
from migrate_horus import exchange_root,migrate_workers
@unittest.skipUnless(sys.platform.startswith('linux'),'Linux atomic directory exchange')
class HorusPaths(unittest.TestCase):
 def test_atomic_swap_keeps_open_file_and_legacy_path(self):
  with tempfile.TemporaryDirectory() as d:
   root=pathlib.Path(d);old=root/'old';new=root/'horus_xc';old.mkdir();(old/'identity').write_text('unchanged')
   with (old/'identity').open() as live:
    exchange_root(old,new);self.assertTrue(old.is_symlink());self.assertFalse(new.is_symlink());self.assertEqual(old.resolve(),new);self.assertEqual('unchanged',live.read());self.assertEqual('unchanged',(old/'identity').read_text())
 def test_occupied_target_refused_before_changes(self):
  with tempfile.TemporaryDirectory() as d:
   old=pathlib.Path(d)/'old';new=pathlib.Path(d)/'new';old.mkdir();new.mkdir()
   with self.assertRaises(ValueError):exchange_root(old,new)
   self.assertTrue(old.is_dir());self.assertFalse(old.is_symlink())

class MigrationWorkers(unittest.TestCase):
 def fixture(self,d):
  root=pathlib.Path(d);source=root/'source';(source/'deployment').mkdir(parents=True);worker=root/'workers';worker.mkdir();backup=root/'backup';backup.mkdir()
  for name in ['worker.py','update_worker.py','node_update.py']:(worker/name).write_text('# previous '+name+'\n')
  files={'platforms.py':"VALUE='native-platforms'\n",'update_worker.py':'from platforms import VALUE\n','node_update.py':'import update_worker\nVALUE=update_worker.VALUE\n'}
  for name,text in files.items():(source/'deployment'/name).write_text(text)
  return source,worker,backup
 def test_pre_platform_worker_gets_dependency_and_imports_after_migration(self):
  with tempfile.TemporaryDirectory() as d:
   source,worker,backup=self.fixture(d)
   with patch('migrate_horus.os.chown') as chown:migrate_workers(source,worker,backup)
   result=subprocess.run([sys.executable,'-I','-c','import sys;sys.path.insert(0,sys.argv[1]);import worker,node_update;assert worker.VALUE==node_update.VALUE=="native-platforms"',str(worker)],capture_output=True,text=True)
   self.assertEqual(result.returncode,0,result.stderr)
   self.assertFalse((backup/'root-platforms.py').exists())
   self.assertFalse(json.loads((backup/'root-worker-presence.json').read_text())['platforms.py'])
   for name in ['worker.py','update_worker.py','node_update.py']:
    self.assertEqual((backup/('root-'+name)).read_text(),'# previous '+name+'\n')
   installed=[call for call in chown.call_args_list if not call.args[0].name.startswith('.')]
   self.assertEqual({call.args[0].name for call in installed},{'platforms.py','worker.py','update_worker.py','node_update.py'})
   self.assertTrue(all(call.args[1:]==(0,0) for call in installed))
   self.assertTrue(all((worker/name).stat().st_mode&0o777==0o644 for name in ['platforms.py','worker.py','update_worker.py','node_update.py']))
 def test_existing_platform_dependency_is_backed_up(self):
  with tempfile.TemporaryDirectory() as d:
   source,worker,backup=self.fixture(d);(worker/'platforms.py').write_text('previous platform\n')
   with patch('migrate_horus.os.chown'):migrate_workers(source,worker,backup)
   self.assertEqual((backup/'root-platforms.py').read_text(),'previous platform\n')
   self.assertTrue(json.loads((backup/'root-worker-presence.json').read_text())['platforms.py'])
 def test_missing_dependency_refuses_before_any_worker_replacement(self):
  with tempfile.TemporaryDirectory() as d:
   source,worker,backup=self.fixture(d);(source/'deployment/platforms.py').unlink()
   old={p.name:p.read_bytes() for p in worker.iterdir()}
   with self.assertRaisesRegex(ValueError,'Unexpected migration worker'):migrate_workers(source,worker,backup)
   self.assertEqual({p.name:p.read_bytes() for p in worker.iterdir()},old)
   self.assertEqual(list(backup.iterdir()),[])
if __name__=='__main__':unittest.main()
