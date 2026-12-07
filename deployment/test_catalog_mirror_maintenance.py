import contextlib
import importlib.util
import pathlib
import subprocess
import tempfile
import types
import unittest
from unittest import mock

spec=importlib.util.spec_from_file_location('mirror_update_worker',pathlib.Path(__file__).with_name('update_worker.py'))
worker=importlib.util.module_from_spec(spec);spec.loader.exec_module(worker)


class CatalogMaintenance(unittest.TestCase):
    def test_existing_import_pauses_and_resumes_on_failed_update(self):
        with tempfile.TemporaryDirectory() as directory:
            root=pathlib.Path(directory);(root/'runtime').mkdir();(root/'runtime/catalog-mirror.php').write_text('worker');calls=[]
            def command(args,**kwargs):
                calls.append(args)
                return types.SimpleNamespace(stdout='activating\n' if args[1]=='is-active' else '',returncode=0)
            with mock.patch.object(worker,'ROOT',root),mock.patch.object(worker,'STATE',root/'updates'),mock.patch.object(worker.subprocess,'run',command):
                with self.assertRaisesRegex(RuntimeError,'injected failure'):
                    with worker.pause_catalog():
                        self.assertTrue((root/'updates/catalog-mirror.pause').is_file())
                        with worker.pause_catalog():
                            self.assertTrue((root/'updates/catalog-mirror.pause').is_file())
                        self.assertTrue((root/'updates/catalog-mirror.pause').is_file())
                        raise RuntimeError('injected failure')
            self.assertEqual([call[1:] for call in calls if call[1]!='is-active'],[
                ['stop','xcvm-catalog-mirror.timer'],['stop','xcvm-catalog-mirror.service'],['start','xcvm-catalog-mirror.timer']])
            self.assertFalse((root/'updates/catalog-mirror.pause').exists())

    def test_code_rollback_without_import_worker_keeps_scheduler_stopped(self):
        with tempfile.TemporaryDirectory() as directory:
            root=pathlib.Path(directory);(root/'runtime').mkdir();source=root/'runtime/catalog-mirror.php';source.write_text('worker');calls=[]
            def command(args,**kwargs):calls.append(args);return types.SimpleNamespace(stdout='active\n',returncode=0)
            with mock.patch.object(worker,'ROOT',root),mock.patch.object(worker,'STATE',root/'updates'),mock.patch.object(worker.subprocess,'run',command):
                with worker.pause_catalog():source.unlink()
            self.assertNotIn(['systemctl','start','xcvm-catalog-mirror.timer'],calls)

    def test_installation_without_feature_has_no_service_actions(self):
        with tempfile.TemporaryDirectory() as directory,mock.patch.object(worker,'ROOT',pathlib.Path(directory)),mock.patch.object(worker.subprocess,'run') as command:
            with worker.pause_catalog():pass
            command.assert_not_called()


if __name__=='__main__':unittest.main()
