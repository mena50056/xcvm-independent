"""Offline regression checks for the protected in-panel settings volume."""
import importlib.util
import json
from pathlib import Path
import re
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("settings_reader", ROOT / "docs/manual/settings_reader.py")
READER = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = READER
SPEC.loader.exec_module(READER)


class SettingsReaderTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.data = READER.settings_fields(ROOT)

    def test_all_fields_have_distinct_technical_names(self):
        self.assertEqual(len(self.data["settings"]), 382)
        self.assertEqual(len(self.data["cache"]), 4)
        names = [f["name"].split(" · ")[0] for group in self.data.values() for f in group]
        self.assertEqual(len(set(names)), 386)
        self.assertEqual(sum(bool(re.fullmatch(r"(?:genre|bouquet|genretv|bouquettv)_\d+(?:\[\])?", n)) for n in names), 108)

    def test_arabic_labels_values_and_operating_conditions(self):
        for group in self.data.values():
            for item in group:
                self.assertEqual(set(item), {"name", "description"})
                self.assertRegex(item["name"], r"[\u0600-\u06ff]")
                for label in ["الحالة:", "الافتراضي", "المقترح", "السبب ومتى تغيّره:", "يعتمد على:"]:
                    self.assertIn(label, item["description"], item["name"])

    def test_source_references_and_markup_are_not_exported(self):
        text = json.dumps(self.data, ensure_ascii=False)
        for forbidden in ["github.com", "panel/src/", "deployment/", "مرجع التنفيذ والافتراضي", "default-source", "<article", "<code", "data-section="]:
            self.assertFalse(forbidden in text, "Exported reference marker: " + forbidden)
        # A literal setting default is content, not a source reference or link.
        download = next(f for f in self.data["settings"] if f["name"].startswith("test_download_url · "))
        self.assertIn("https://speed.hetzner.de/100MB.bin", download["description"])

    def test_cache_appendix_is_separate(self):
        cache = {f["name"].split(" · ")[0] for f in self.data["cache"]}
        self.assertEqual(len(cache), 4)
        self.assertIn("enable_cache", cache)
        self.assertTrue(cache.isdisjoint(f["name"].split(" · ")[0] for f in self.data["settings"]))

    def test_html_entities_and_reference_subtree_are_safe(self):
        parser = READER._GuideParser()
        parser.feed('<article class="setting"><h3>اسم &amp; شرح</h3><p class="technical"><code>field</code></p><span class="state">فعال</span><p>وصف &lt;النص&gt;</p><details class="sources"><summary>PRIVATE</summary><div><a href="https://secret.invalid">PRIVATE_PATH</a></div></details></article>')
        key, item = READER._article(next(parser.root.descendants("article")))
        self.assertEqual(key, "field")
        self.assertIn("اسم & شرح", item["name"])
        self.assertIn("<النص>", item["description"])
        self.assertNotIn("PRIVATE", item["description"])

    def test_incomplete_source_fails_loudly(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "docs").mkdir()
            (root / "docs/settings-guide-ar.html").write_text("<html></html>", encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "both reviewed"):
                READER.settings_fields(root)


if __name__ == "__main__":
    unittest.main()
