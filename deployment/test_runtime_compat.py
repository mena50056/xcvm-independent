"""Native package selection and fail-closed runtime admission before root execution."""
import hashlib
import json
import pathlib
import subprocess
import tempfile
import unittest
from unittest.mock import patch

import runtime_compat as runtime


ELF = b'\x7fELF\x02\x01' + b'\0' * 12 + b'\x3e\x00' + b'fixture'


def fixture(root):
    files = {name: ELF for name in runtime.GO}
    for name, content in files.items():
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content)
        path.chmod(0o755)
    metadata = {'role': 'node', 'runtime_sha256': {name: hashlib.sha256(data).hexdigest() for name, data in files.items()}}
    (root / 'release.json').write_text(json.dumps(metadata))
    return metadata


class RuntimeCompatibility(unittest.TestCase):
    def test_distribution_packages_do_not_request_foreign_icu_or_old_t64_names(self):
        jammy = runtime.packages('22.04', 'main')
        noble = runtime.packages('24.04', 'main')
        self.assertIn('libicu70', jammy)
        self.assertIn('libicu74', noble)
        self.assertNotIn('libicu70', noble)
        for old, new in [('libssl3', 'libssl3t64'), ('libzip4', 'libzip4t64'),
                         ('libssh2-1', 'libssh2-1t64'), ('libcurl3-gnutls', 'libcurl3t64-gnutls'),
                         ('libpng16-16', 'libpng16-16t64')]:
            self.assertIn(old, jammy)
            self.assertNotIn(old, noble)
            self.assertIn(new, noble)
        self.assertNotIn('libzip4t64', runtime.packages('24.04', 'node'))

    def test_unknown_distribution_and_role_are_rejected(self):
        for version, role in [('26.04', 'main'), ('12', 'node'), ('24.04', 'proxy')]:
            with self.assertRaisesRegex(ValueError, 'SUPPORTED_UBUNTU_AND_ROLE_REQUIRED'):
                runtime.packages(version, role)

    def test_tampered_binary_is_rejected_before_any_execution(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp);fixture(root)
            (root / runtime.GO[0]).write_bytes(ELF + b'changed')
            with patch.object(runtime, 'host', return_value={'platform': 'ubuntu-24.04-amd64'}), patch.object(runtime.subprocess, 'run') as run:
                with self.assertRaisesRegex(ValueError, 'RUNTIME_CHECKSUM_CHANGED'):
                    runtime.check(root, 'node')
                run.assert_not_called()

    def test_non_elf_runtime_with_matching_hash_is_rejected_before_execution(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp);metadata=fixture(root)
            binary=root/runtime.GO[0];binary.write_bytes(b'#!/bin/sh\necho fixture\n')
            metadata['runtime_sha256'][runtime.GO[0]]=hashlib.sha256(binary.read_bytes()).hexdigest()
            (root/'release.json').write_text(json.dumps(metadata))
            with patch.object(runtime, 'host', return_value={'platform': 'ubuntu-24.04-amd64'}), patch.object(runtime.subprocess, 'run') as run:
                with self.assertRaisesRegex(ValueError, 'AMD64_ELF_RUNTIME_REQUIRED'):
                    runtime.check(root, 'node')
                run.assert_not_called()

    def test_writable_runtime_refuses_before_execution(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=pathlib.Path(tmp);fixture(root)
            (root/runtime.GO[0]).chmod(0o777)
            with self.assertRaisesRegex(ValueError, 'RUNTIME_FILE_WRITABLE_BY_OTHERS'):
                runtime.verified_files(root,'node')

    def test_missing_required_binary_refuses_even_if_other_checksums_match(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=pathlib.Path(tmp);metadata=fixture(root)
            del metadata['runtime_sha256'][runtime.GO[0]]
            (root/'release.json').write_text(json.dumps(metadata))
            with self.assertRaisesRegex(ValueError,'VERIFIED_RUNTIME_MODULE_MISSING'):
                runtime.verified_files(root,'node')

    def test_symlink_cannot_replace_a_verified_runtime(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=pathlib.Path(tmp);fixture(root)
            binary=root/runtime.GO[0];copy=root/'copy';copy.write_bytes(binary.read_bytes());binary.unlink()
            try:binary.symlink_to(copy)
            except OSError:self.skipTest('symlink creation unavailable')
            with self.assertRaisesRegex(ValueError,'RUNTIME_FILE_OR_PARENT_CHANGED'):
                runtime.verified_files(root,'node')


if __name__ == '__main__':
    unittest.main()
