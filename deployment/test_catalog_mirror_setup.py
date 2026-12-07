import pathlib
import tempfile
import unittest
from setup_catalog_mirror import write_units


class CatalogMirrorSetup(unittest.TestCase):
    def test_main_only_bounded_unprivileged_worker(self):
        with tempfile.TemporaryDirectory() as directory:
            service, timer = write_units('/opt/horus_xc', directory)
            content = service.read_text()
            self.assertIn('User=xcvm_lab', content)
            self.assertIn('XCVM_LAB_STATE=/opt/horus_xc/.runtime-state/main', content)
            self.assertIn('/runtime/catalog-mirror.php', content)
            self.assertIn('TimeoutStartSec=180', content)
            self.assertIn('CPUQuota=50%', content)
            self.assertIn('UMask=0077', content)
            self.assertNotIn('ffmpeg', content)
            self.assertNotIn('Password', content)
            self.assertIn('OnUnitInactiveSec=5s', timer.read_text())

    def test_paths_cannot_add_units_or_escape_installation(self):
        with tempfile.TemporaryDirectory() as directory:
            for root in ('relative', '/opt/../root', '/opt/install\nExecStart=/other', '/opt/install path'):
                with self.assertRaises(ValueError):
                    write_units(root, directory)


if __name__ == '__main__':
    unittest.main()
