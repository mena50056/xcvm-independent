"""Regression checks for documentation coverage and review freshness.

Every case uses a tiny disposable local Git repository. Application PHP, browser
pages, remote services and production credentials are never executed or read.
The renderer is a deterministic seam so these guard tests need no fonts/browser.
"""
from __future__ import annotations

import importlib.util
import hashlib
import json
import os
import pathlib
import subprocess
import sys
import tempfile
import unittest
from unittest import mock


PROJECT = pathlib.Path(__file__).resolve().parents[1]
DOCS = PROJECT / "docs/manual"
sys.path.insert(0, str(DOCS))
spec = importlib.util.spec_from_file_location("manual_docs_under_test", DOCS / "manual.py")
assert spec is not None and spec.loader is not None
manual = importlib.util.module_from_spec(spec)
spec.loader.exec_module(manual)
REAL_RENDER = manual.render
import catalog  # noqa: E402 - deliberately use the same static discovery module.


REVIEW_NOTE = "Reviewed the fixture workflow against the complete source diff."
ROUTES = "panel/src/Public/routes/admin.php"
CONTROLLER = "panel/src/Public/Controllers/Admin/DashboardController.php"
VIEW = "panel/src/Public/Views/admin/dashboard.php"
HOSTED = "hosted-ui/control/control.js"
PAGE_DATA = "docs/manual/pages/fixture.json"
GENERATED = "docs/manual/index-ar.html"


def fixture_render(root, entries, record):
    """Keep the generated-output assertion independent of fonts and browser APIs."""
    payload = {
        "review_id": record["review_id"],
        "pages": [{k: v for k, v in row.items() if not k.startswith("_")} for row in entries],
    }
    return "<!doctype html><html><body>" + json.dumps(payload, ensure_ascii=False, sort_keys=True) + "</body></html>"


class ManualDocumentationTests(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory(prefix="aziptv-manual-guard-")
        self.addCleanup(directory.cleanup)
        self.root = pathlib.Path(directory.name).resolve()
        self.assertTrue(self.root.name.startswith("aziptv-manual-guard-"))
        self.hooks = self.root / "empty-hooks"
        self.hooks.mkdir()
        # Local repository settings and per-command flags override signing/hooks
        # without changing any developer or system Git configuration.
        self.git("init", "--quiet")
        self.git("config", "user.name", "Manual fixture")
        self.git("config", "user.email", "manual-fixture@example.invalid")
        self.git("config", "commit.gpgsign", "false")
        self.git("config", "core.autocrlf", "false")
        self.git("config", "core.hooksPath", str(self.hooks))
        self.put(
            ROUTES,
            "<?php\n"
            "use XcVm\\Public\\Controllers\\Admin\\DashboardController;\n"
            "$router->get('dashboard', [DashboardController::class, 'index']);\n",
        )
        self.put(
            CONTROLLER,
            "<?php\nclass DashboardController {\n"
            " public function index() { $this->render('dashboard'); }\n}\n",
        )
        self.put(VIEW, '<form><input name="title"><button type="submit">Save</button></form>\n')
        self.put(HOSTED, "const currentState = 'setup';\n")
        self.put("docs/settings-guide-ar.html", "<!doctype html><p>Settings fixture reference.</p>\n")
        self.page = {
            "id": "admin:dashboard",
            "scope": "admin",
            "route": "dashboard",
            "title_ar": "لوحة المعلومات التجريبية",
            "category": "البداية",
            "summary": "تعرض هذه الصفحة التجريبية معلومات الحساب والخدمة دون تنفيذ أي إجراء تشغيلي.",
            "prerequisites": ["حساب تجريبي يملك صلاحية قراءة الصفحة."],
            "steps": ["افتح لوحة المعلومات.", "راجع المؤشرات المطلوبة."],
            "fields": [{"name": "title", "description": "عنوان النموذج التجريبي."}],
            "actions": ["قراءة المؤشرات فقط في هذه الحالة التجريبية."],
            "verification": ["تظهر مؤشرات الحساب الصحيح."],
            "troubleshooting": ["راجع صلاحية القراءة إن لم تظهر الصفحة."],
            "related": [],
            "sources": [{"file": CONTROLLER, "line": 2}, {"file": VIEW, "line": 1}],
        }
        self.save_page()
        self.git("add", "--", ROUTES, CONTROLLER, VIEW, HOSTED, PAGE_DATA, "docs/settings-guide-ar.html")
        self.git("commit", "--quiet", "-m", "Seed isolated manual fixture")
        render_patch = mock.patch.object(manual, "render", side_effect=fixture_render)
        render_patch.start()
        self.addCleanup(render_patch.stop)
        self.seal()

    def git(self, *args):
        env = dict(os.environ, GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL=os.devnull)
        result = subprocess.run(
            ["git", "-c", "commit.gpgsign=false", "-c", "core.hooksPath=" + str(self.hooks), *args],
            cwd=self.root,
            env=env,
            capture_output=True,
            text=True,
            timeout=20,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout

    def put(self, relative, body):
        path = self.root / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(body, encoding="utf-8", newline="\n")
        return path

    def save_page(self):
        self.put(PAGE_DATA, json.dumps({"pages": [self.page]}, ensure_ascii=False, indent=2) + "\n")

    def append_route(self, verb, name):
        path = self.root / ROUTES
        body = path.read_text(encoding="utf-8")
        body += "$router->" + verb + "('" + name + "', [DashboardController::class, 'index']);\n"
        path.write_text(body, encoding="utf-8", newline="\n")

    def seal(self):
        record = manual.review(self.root, REVIEW_NOTE, "2026-12-11")
        entries, _ = manual.check_pages(self.root)
        self.put(GENERATED, fixture_render(self.root, entries, record))
        manual.build_runtime(self.root)
        return record

    def stale(self, expected):
        with self.assertRaises(AssertionError) as context:
            manual.check_freshness(self.root)
        self.assertIn(expected, str(context.exception))
        return str(context.exception)

    def test_reviewed_fixture_passes_without_application_or_font_runtime(self):
        result = manual.check_freshness(self.root)
        self.assertTrue(result["accepted"])
        self.assertEqual(result["documented_pages"], 1)
        self.assertEqual(result["route_coverage"], 1)
        self.assertEqual(result["reviewed_on"], "2026-12-11")
        self.assertGreaterEqual(result["watched_source_files"], 4)

    def test_changed_controller_requires_a_new_manual_review(self):
        self.put(CONTROLLER, (self.root / CONTROLLER).read_text(encoding="utf-8") + "// changed behavior\n")
        message = self.stale("Manual review is stale")
        self.assertIn(CONTROLLER, message)
        self.seal()
        self.assertTrue(manual.check_freshness(self.root)["accepted"])

    def test_new_route_cannot_be_accepted_without_documentation(self):
        self.append_route("get", "new_control")
        with self.assertRaisesRegex(AssertionError, "Undocumented routes: admin:new_control"):
            manual.check_pages(self.root)
        original = (self.root / "docs/manual/source-review.json").read_bytes()
        with self.assertRaisesRegex(AssertionError, "Undocumented routes"):
            manual.review(self.root, REVIEW_NOTE, "2026-12-11")
        self.assertEqual((self.root / "docs/manual/source-review.json").read_bytes(), original)

    def test_new_staged_source_is_watched_before_its_first_commit(self):
        name = "panel/src/Public/assets/admin/xcvm/new-control.js"
        self.put(name, "const newlyAddedControl = true;\n")
        self.git("add", "--", name)
        self.assertIn(name, catalog.source_hashes(self.root))
        self.assertIn(name, self.stale("Manual review is stale"))

    def test_primary_uses_indexed_manifest_fallback_but_preserves_local_source(self):
        # Reproduce the supported primary-source + github-ready layout without
        # borrowing the real project checkout or any customer configuration.
        primary = self.root / "primary-workspace"
        checkout = primary / "github-ready"
        self.git("clone", "--quiet", "--no-hardlinks", str(self.root), str(checkout))
        manifest = "deployment/horus-ui-manifest.json"
        canonical_manifest = checkout / manifest
        canonical_manifest.parent.mkdir(parents=True, exist_ok=True)
        canonical_manifest.write_text('{"fixture":"indexed manifest only"}\n', encoding="utf-8")
        private = "private/unrelated-local.json"
        configuration = "panel/src/config/private-fixture.php"
        for relative in [private, configuration]:
            target = checkout / relative
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text("FIXTURE_ONLY_NOT_A_CREDENTIAL\n", encoding="utf-8")
        self.git("-C", str(checkout), "add", "--", manifest, private, configuration)
        for relative in [ROUTES, CONTROLLER, VIEW, HOSTED, PAGE_DATA, "docs/settings-guide-ar.html"]:
            target = primary / relative
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes((checkout / relative).read_bytes())
        source = primary / CONTROLLER
        source.write_text(source.read_text(encoding="utf-8") + "// Primary source takes precedence.\n", encoding="utf-8")
        private_target = primary / "private/untracked-local.json"
        private_target.parent.mkdir(parents=True, exist_ok=True)
        private_target.write_text("UNTRACKED_PRIVATE_FIXTURE\n", encoding="utf-8")
        hashes = catalog.source_hashes(primary)
        self.assertEqual(catalog.git_root(primary), checkout)
        self.assertIn(manifest, hashes)
        self.assertFalse((primary / manifest).exists())
        digest = lambda path: hashlib.sha256(path.read_bytes().replace(b"\r\n", b"\n")).hexdigest()
        self.assertEqual(hashes[manifest], digest(canonical_manifest))
        self.assertEqual(hashes[CONTROLLER], digest(source))
        self.assertNotEqual(hashes[CONTROLLER], digest(checkout / CONTROLLER))
        self.assertNotIn(private, hashes)
        self.assertNotIn(configuration, hashes)
        self.assertNotIn("private/untracked-local.json", hashes)
        # Fallback is not permitted to conceal an actual deletion inside a Git
        # checkout, even though the manifest remains staged in that index.
        record = manual.review(checkout, REVIEW_NOTE, "2026-12-11")
        entries, _ = manual.check_pages(checkout)
        (checkout / GENERATED).write_text(fixture_render(checkout, entries, record), encoding="utf-8")
        canonical_manifest.unlink()
        self.assertNotIn(manifest, catalog.source_hashes(checkout))
        with self.assertRaisesRegex(AssertionError, "Manual review is stale") as context:
            manual.check_freshness(checkout)
        self.assertIn(manifest, str(context.exception))

    def test_private_untracked_files_are_not_a_source_of_documentation_data(self):
        before = catalog.source_hashes(self.root)
        self.put("private/connection-fixture.json", '{"secret":"FIXTURE_ONLY_NOT_A_CREDENTIAL"}\n')
        self.put("private/large-snapshot.sql", "PRIVATE_FIXTURE_ONLY\n")
        self.assertEqual(catalog.source_hashes(self.root), before)
        self.assertTrue(manual.check_freshness(self.root)["accepted"])

    def test_tracked_private_configuration_is_also_outside_the_manual_index(self):
        name = "panel/src/config/private-fixture.php"
        before = catalog.source_hashes(self.root)
        self.put(name, "<?php return ['credential' => 'FIXTURE_ONLY'];\n")
        self.git("add", "--", name)
        self.assertEqual(catalog.source_hashes(self.root), before)
        self.assertTrue(manual.check_freshness(self.root)["accepted"])

    def test_editing_procedural_content_requires_an_explicit_review(self):
        self.page["steps"].append("راجع الإجراء الجديد قبل المتابعة.")
        self.save_page()
        self.stale("Manual content changed")
        self.seal()
        self.assertTrue(manual.check_freshness(self.root)["accepted"])

    def test_stale_generated_html_cannot_pass_with_an_up_to_date_review(self):
        self.put(GENERATED, "<!doctype html><p>Old generated manual</p>")
        self.stale("Generated manual is stale")

    def test_related_links_must_resolve_to_a_documented_page(self):
        self.page["related"] = ["admin:missing_page"]
        self.save_page()
        with self.assertRaisesRegex(AssertionError, "links unknown page admin:missing_page"):
            manual.check_pages(self.root)

    def test_api_routes_are_actions_not_extra_user_pages(self):
        self.append_route("api", "diagnostic_action")
        entries, routes = manual.check_pages(self.root)
        self.assertEqual(len(entries), 1)
        self.assertEqual([row["id"] for row in routes["pages"]], ["admin:dashboard"])
        self.assertEqual([row["id"] for row in routes["actions"]], ["admin:diagnostic_action"])
        self.seal()
        self.assertTrue(manual.check_freshness(self.root)["accepted"])

    def test_hosted_client_state_changes_are_watched_even_without_new_routes(self):
        self.put(HOSTED, "const currentState = 'restore';\n")
        self.assertIn(HOSTED, self.stale("Manual review is stale"))

    def test_settings_reference_changes_require_review(self):
        self.put("docs/settings-guide-ar.html", "<!doctype html><p>New reviewed setting.</p>\n")
        self.stale("The settings volume changed")

    def test_get_and_post_for_one_path_do_not_require_duplicate_chapters(self):
        self.append_route("post", "dashboard")
        entries, routes = manual.check_pages(self.root)
        self.assertEqual(len(entries), 1)
        self.assertEqual(len(routes["pages"]), 1)
        self.assertEqual(routes["pages"][0]["methods"], ["get", "post"])

    def test_unknown_documented_admin_page_is_rejected(self):
        invented = dict(self.page, id="admin:invented", route="invented")
        self.put(PAGE_DATA, json.dumps({"pages": [self.page, invented]}, ensure_ascii=False))
        with self.assertRaisesRegex(AssertionError, "Documented page is not a current route: admin:invented"):
            manual.check_pages(self.root)

    def test_removed_source_file_invalidates_its_previous_review(self):
        (self.root / HOSTED).unlink()
        self.assertIn(HOSTED, self.stale("Manual review is stale"))

    def test_native_protocol_code_and_build_patches_require_review(self):
        for suffix in ('.c', '.h', '.patch', '.mk'):
            name = 'native/horus-protocol/fixture' + suffix
            self.put(name, '/* reviewed native protocol fixture */\n')
            self.git('add', '--', name)
            self.assertIn(name, self.stale('Manual review is stale'))
            self.seal()
            self.put(name, '/* changed native protocol behavior */\n')
            self.assertIn(name, self.stale('Manual review is stale'))
            self.seal()

    def test_review_requires_a_meaningful_acknowledgement(self):
        with self.assertRaisesRegex(AssertionError, "30\\+ characters"):
            manual.review(self.root, "ok", "2026-12-11")

    def test_runtime_projection_is_protected_and_omits_sources(self):
        generated = self.root / 'panel/src/resources/manual/pages/fixture.json'
        row = json.loads(generated.read_text(encoding='utf-8'))['pages'][0]
        self.assertEqual(row['id'], self.page['id'])
        self.assertNotIn('sources', row)
        self.assertFalse((self.root / 'panel/src/Public/manual').exists())

    def test_interleaved_scope_categories_have_only_one_heading_and_anchor(self):
        for relative, body in {
            'panel/src/Public/assets/admin/xcvm/cairo-panel-400.woff2': 'fixture font',
            'panel/src/Public/assets/admin/xcvm/cairo-panel-700.woff2': 'fixture bold font',
            'docs/manual/manual.css': 'body{}', 'docs/manual/manual.js': '',
            'hosted-ui/public/assets/Cairo-OFL.txt': 'fixture license',
        }.items():
            self.put(relative, body)
        rows = [dict(self.page), dict(self.page, id='reseller:dashboard', scope='reseller'),
                dict(self.page, id='admin:utility', category='Utilities', kind='utility')]
        rendered = REAL_RENDER(self.root, rows, manual.read(self.root / 'docs/manual/source-review.json'))
        self.assertEqual(rendered.count('id="scope-admin"'), 1)
        self.assertEqual(rendered.count('id="scope-reseller"'), 1)
        self.assertLess(rendered.index('id="p-admin-utility"'), rendered.index('id="scope-reseller"'))

    def test_garbled_arabic_source_is_rejected_before_generation(self):
        self.page['summary'] = self.page['summary'].encode('utf-8').decode('cp1256')
        self.save_page()
        with self.assertRaisesRegex(AssertionError, 'invalid Arabic text encoding in summary'):
            manual.check_pages(self.root)

    def test_operating_journey_changes_require_review(self):
        self.put('docs/manual/journeys.json', '{"journeys": []}\n')
        with self.assertRaisesRegex(AssertionError, 'operating journeys changed'):
            manual.check_freshness(self.root)

    def test_stale_runtime_catalog_fails_even_after_source_review(self):
        path = self.root / 'panel/src/resources/manual/pages/fixture.json'
        path.write_text('{"pages": []}', encoding='utf-8')
        with self.assertRaisesRegex(AssertionError, 'Runtime manual artifact is stale'):
            manual.check_freshness(self.root)

    def test_runtime_assets_must_match_the_shared_reader(self):
        self.put('hosted-ui/public/assets/usage-guide.js', 'window.reader = true;\n')
        manual.build_runtime(self.root)
        self.assertTrue(manual.check_freshness(self.root)['accepted'])
        self.put('panel/src/Public/assets/player/xcvm/usage-guide.js', 'window.reader = false;\n')
        with self.assertRaisesRegex(AssertionError, 'Runtime manual artifact is stale'):
            manual.check_freshness(self.root)

    def test_crlf_only_source_changes_do_not_invalidate_semantic_review(self):
        path = self.root / CONTROLLER
        path.write_bytes(path.read_bytes().replace(b"\n", b"\r\n"))
        self.assertTrue(manual.check_freshness(self.root)["accepted"])

    def test_literal_form_index_excludes_scaffolding_and_dynamic_names(self):
        self.put(
            VIEW,
            '<form><input name="title"><input name="csrf_secret"><input type="hidden" name="helper">'
            '<textarea name="notes"></textarea><input name="<?= $dynamic ?>"></form>\n',
        )
        names = catalog.form_names(self.root, [VIEW])
        self.assertEqual({row["name"] for row in names}, {"title", "notes"})
        self.assertTrue(all(row["source"] == VIEW and row["line"] == 1 for row in names))


if __name__ == "__main__":
    unittest.main(verbosity=2)
