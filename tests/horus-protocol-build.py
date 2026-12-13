#!/usr/bin/env python3
"""Source archive validation, including the Python3.10 legacy extraction path."""
import io
from pathlib import Path
import sys
import tarfile
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "native/horus-protocol"))
from build import extract_source


class ArchiveTests(unittest.TestCase):
    def archive(self, directory, members):
        path = directory / "source.tar"
        with tarfile.open(path, "w") as tar:
            for name, kind, content in members:
                info = tarfile.TarInfo(name)
                info.type = kind
                info.mode = 0o755 if kind == tarfile.DIRTYPE or name.endswith("configure") else 0o644
                if kind in (tarfile.SYMTYPE, tarfile.LNKTYPE):
                    info.linkname = content.decode()
                    tar.addfile(info)
                elif kind == tarfile.REGTYPE:
                    info.size = len(content)
                    tar.addfile(info, io.BytesIO(content))
                else:
                    tar.addfile(info)
        return path

    def test_safe_archive_filtered_and_legacy(self):
        for use_filter in (True, False):
            with self.subTest(use_filter=use_filter), tempfile.TemporaryDirectory() as tmp:
                root = Path(tmp)
                archive = self.archive(root, [("ffmpeg-7.1.3", tarfile.DIRTYPE, b""),
                                              ("ffmpeg-7.1.3/configure", tarfile.REGTYPE, b"#!/bin/sh\n"),
                                              ("ffmpeg-7.1.3/src/a.c", tarfile.REGTYPE, b"source\n")])
                out = root / "out"
                out.mkdir()
                extract_source(archive, out, "ffmpeg-7.1.3", use_data_filter=use_filter)
                self.assertEqual((out / "ffmpeg-7.1.3/src/a.c").read_bytes(), b"source\n")
                self.assertTrue((out / "ffmpeg-7.1.3/configure").stat().st_mode & 0o100)

    def test_unsafe_member_rejected_before_any_extraction(self):
        invalid = [
            ("/absolute", tarfile.REGTYPE, b"bad"),
            ("ffmpeg-7.1.3/../../escape", tarfile.REGTYPE, b"bad"),
            ("unexpected-root/a", tarfile.REGTYPE, b"bad"),
            ("ffmpeg-7.1.3/link", tarfile.SYMTYPE, b"/tmp/outside"),
            ("ffmpeg-7.1.3/hard", tarfile.LNKTYPE, b"ffmpeg-7.1.3/ok"),
            ("ffmpeg-7.1.3/fifo", tarfile.FIFOTYPE, b""),
            ("ffmpeg-7.1.3/ok", tarfile.REGTYPE, b"duplicate"),
            ("ffmpeg-7.1.3\\bad", tarfile.REGTYPE, b"bad"),
        ]
        for use_filter in (True, False):
            for bad in invalid:
                with self.subTest(use_filter=use_filter, member=bad[0]), tempfile.TemporaryDirectory() as tmp:
                    root = Path(tmp)
                    archive = self.archive(root, [("ffmpeg-7.1.3/ok", tarfile.REGTYPE, b"good"), bad])
                    out = root / "out"
                    out.mkdir()
                    with self.assertRaises(ValueError):
                        extract_source(archive, out, "ffmpeg-7.1.3", use_data_filter=use_filter)
                    self.assertEqual(list(out.iterdir()), [])

    def test_file_parent_and_existing_work_preserved(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            archive = self.archive(root, [("ffmpeg-7.1.3/a", tarfile.REGTYPE, b"file"),
                                          ("ffmpeg-7.1.3/a/b", tarfile.REGTYPE, b"bad")])
            out = root / "out"
            out.mkdir()
            with self.assertRaises(ValueError):
                extract_source(archive, out, "ffmpeg-7.1.3", use_data_filter=False)
            self.assertEqual(list(out.iterdir()), [])
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            archive = self.archive(root, [("ffmpeg-7.1.3/a", tarfile.REGTYPE, b"new")])
            out = root / "out"
            existing = out / "ffmpeg-7.1.3/a"
            existing.parent.mkdir(parents=True)
            existing.write_bytes(b"existing")
            with self.assertRaises(ValueError):
                extract_source(archive, out, "ffmpeg-7.1.3")
            self.assertEqual(existing.read_bytes(), b"existing")


if __name__ == "__main__":
    unittest.main()
