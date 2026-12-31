"""Exercise the real durable cache generator without invoking host systemd."""
import ast
import configparser
import os
import pathlib
import json
import shutil
import subprocess
import tempfile
import unittest
from unittest import mock

import setup_cache_schedule as schedule


ROOT = pathlib.Path(__file__).resolve().parents[1]


def unit(text):
    value = configparser.ConfigParser(interpolation=None, strict=False)
    value.read_string(text)
    return value


class CacheSchedule(unittest.TestCase):
    def setUp(self):
        self.root = pathlib.PurePosixPath('/opt/horus_xc')
        self.directory = pathlib.Path('/etc/systemd/system')
        self.plan = schedule.files(self.root, self.directory)

    def text(self, name):
        return self.plan[self.directory / name][0]

    def test_light_and_engine_have_distinct_jobs_and_end_relative_timers(self):
        script = self.plan[pathlib.Path('/opt/horus_xc/deployment/maintenance.sh')][0]
        self.assertIn('/deployment/maintenance.php', script)
        self.assertNotIn('cron:cache_engine', script)
        self.assertIn('signals.last', script)
        light = unit(self.text(schedule.LIGHT_TIMER))['Timer']
        engine = unit(self.text(schedule.ENGINE_TIMER))['Timer']
        self.assertEqual(light['OnUnitInactiveSec'], '60s')
        self.assertEqual(engine['OnUnitInactiveSec'], '900s')
        self.assertEqual(engine['OnBootSec'], '2min')
        self.assertNotIn('OnUnitActiveSec', engine)
        self.assertEqual(engine['Unit'], schedule.ENGINE_SERVICE)
        self.assertEqual(unit(self.text(schedule.ENGINE_TIMER))['Install']['WantedBy'], 'timers.target')

    def test_engine_runs_only_incremental_with_bounded_worker_time_and_cpu_budget(self):
        raw = self.text(schedule.ENGINE_SERVICE)
        service = unit(raw)['Service']
        self.assertEqual(service['Type'], 'oneshot')
        self.assertTrue(service['ExecStart'].endswith('/deployment/cache_incremental.php'))
        self.assertEqual(unit(raw)['Unit']['ConditionPathExists'], '/opt/horus_xc/deployment/cache_incremental.php')
        self.assertIn('Environment=HORUS_CACHE_WORKERS=1', raw)
        self.assertIn('Environment=HORUS_CACHE_MAX_SECONDS=240', raw)
        self.assertEqual(service['TimeoutStartSec'], '300')
        self.assertEqual(service['TimeoutStopSec'], '60')
        self.assertEqual(service['CPUQuota'], '40%')
        self.assertEqual(service['Nice'], '10')
        self.assertEqual(service['IOWeight'], '10')
        self.assertEqual(service['Restart'], 'no')
        self.assertEqual(service['User'], 'xcvm_lab')
        self.assertNotIn('MemoryMax', service)
        self.assertNotIn('force', service['ExecStart'])
        self.assertNotIn('redis-cli', raw)
        self.assertNotIn('rm ', raw)

    def test_valid_operator_interval_and_worker_budget_are_explicit(self):
        plan = schedule.files(self.root, self.directory, interval_seconds=1800, workers=2, max_seconds=60)
        engine = plan[self.directory / schedule.ENGINE_SERVICE][0]
        self.assertIn('Environment=HORUS_CACHE_WORKERS=2', engine)
        self.assertIn('TimeoutStartSec=120', engine)
        self.assertIn('OnUnitInactiveSec=1800s', plan[self.directory / schedule.ENGINE_TIMER][0])

    def test_injection_and_unsafe_or_unbounded_values_are_rejected(self):
        for root in ['/opt/a b', '/opt/a\nExecStart=/bin/false', '/opt/../escape', 'relative', '/opt/a;id']:
            with self.subTest(root=root), self.assertRaises(ValueError):
                schedule.files(root, self.directory)
        for options in [{'workers': 0}, {'workers': 3}, {'workers': True}, {'interval_seconds': 0},
                        {'interval_seconds': 86401}, {'max_seconds': 0}, {'max_seconds': 241}]:
            with self.subTest(options=options), self.assertRaises(ValueError):
                schedule.files(self.root, self.directory, **options)

    @unittest.skipUnless(os.name == 'posix', 'POSIX install paths and permissions')
    def test_real_writer_is_idempotent_and_preserves_unrelated_units(self):
        with tempfile.TemporaryDirectory(prefix='cache-schedule-') as temp:
            root = pathlib.Path(temp) / 'application'
            directory = pathlib.Path(temp) / 'system-units'
            directory.mkdir()
            other = directory / 'streaming.service'
            other.write_text('untouched', encoding='utf-8')
            planned = schedule.write_units(root, directory)
            before = {path: (path.read_bytes(), path.stat().st_mtime_ns, path.stat().st_mode & 0o777) for path in planned}
            self.assertEqual(schedule.write_units(root, directory), planned)
            after = {path: (path.read_bytes(), path.stat().st_mtime_ns, path.stat().st_mode & 0o777) for path in planned}
            self.assertEqual(before, after)
            self.assertEqual(other.read_text(), 'untouched')
            self.assertEqual(len(planned), 5)
            self.assertEqual((root / 'deployment/maintenance.sh').stat().st_mode & 0o777, 0o755)
            self.assertTrue(all(path.stat().st_mode & 0o777 == 0o644 for path in planned if path.suffix != '.sh'))

    @unittest.skipUnless(os.name == 'posix', 'POSIX install paths and symlinks')
    def test_existing_symlink_is_not_followed(self):
        with tempfile.TemporaryDirectory(prefix='cache-schedule-') as temp:
            root = pathlib.Path(temp) / 'application'
            (root / 'deployment').mkdir(parents=True)
            outside = pathlib.Path(temp) / 'outside'
            outside.write_text('unchanged')
            (root / 'deployment/maintenance.sh').symlink_to(outside)
            with self.assertRaises(ValueError):
                schedule.write_units(root, pathlib.Path(temp) / 'system-units')
            self.assertEqual(outside.read_text(), 'unchanged')

    def test_installer_uses_the_generator_and_enables_both_durable_timers(self):
        tree = ast.parse((ROOT / 'deployment/configure.py').read_text())
        main = next(node for node in tree.body if isinstance(node, ast.If)
                    and isinstance(node.test, ast.Compare) and ast.unparse(node.test) == "role == 'main'")
        imports = [node for node in main.body if isinstance(node, ast.ImportFrom) and node.module == 'setup_cache_schedule']
        self.assertEqual(len(imports), 1)
        call = next(node.value for node in main.body if isinstance(node, ast.Expr)
                    and isinstance(node.value, ast.Call) and isinstance(node.value.func, ast.Name)
                    and node.value.func.id == 'write_cache_units')
        calls = []
        eval(compile(ast.Expression(call), '<real cache install hook>', 'eval'),
             {'ROOT': self.root, 'write_cache_units': lambda *a: calls.append(a)})
        self.assertEqual(calls, [(self.root, '/etc/systemd/system')])
        shell = (ROOT / 'deployment/setup.sh').read_text()
        self.assertIn(schedule.ENGINE_TIMER, shell)
        self.assertIn(schedule.LIGHT_TIMER, shell)
        self.assertIn(schedule.ENGINE_TIMER, (ROOT / 'deployment/fresh_health.py').read_text())
        self.assertIn("execute(['light'])", (ROOT / 'deployment/maintenance.php').read_text())

    @unittest.skipUnless(os.name == 'posix', 'POSIX source export fixture')
    def test_new_generator_survives_the_actual_source_export(self):
        import build
        with tempfile.TemporaryDirectory(prefix='cache-export-') as temp:
            source = pathlib.Path(temp) / 'source'
            (source / 'deployment').mkdir(parents=True)
            names = ['deployment/setup_cache_schedule.py', 'deployment/cache_incremental.php']
            for name in names:
                (source / name).write_bytes((ROOT / name).read_bytes())
            for name in ['README.md', 'NOTICE.md', '.gitignore', 'LICENSE']:
                (source / name).write_text('fixture')
            (source / '.github/workflows').mkdir(parents=True)
            (source / '.github/workflows/verify.yml').write_text('fixture')
            with mock.patch.object(build, 'PROJECT', source):
                exported = build.copy_source(pathlib.Path(temp) / 'exported')
            for name in names:
                self.assertEqual((exported / name).read_bytes(), (source / name).read_bytes())


@unittest.skipUnless(shutil.which('php'), 'PHP CLI required for real rollback guard')
class IncrementalRunnerGuard(unittest.TestCase):
    def run_fixture(self, *, incremental=True, helper=True, private=True, result=0):
        temporary = tempfile.TemporaryDirectory(prefix='cache-runner-')
        self.addCleanup(temporary.cleanup)
        root = pathlib.Path(temporary.name)
        (root / 'deployment').mkdir()
        (root / 'panel/src').mkdir(parents=True)
        runner = root / 'deployment/cache_incremental.php'
        runner.write_bytes((ROOT / 'deployment/cache_incremental.php').read_bytes())
        visibility = 'private' if private else 'public'
        method = f'{visibility} function incremental(): int {{return 0;}}' if incremental else ''
        support = 'namespace XcVm\\Core\\Cache {class IncrementalCatalogCache {}}' if helper else ''
        source = '''<?php
namespace XcVm\\Cli\\CronJobs {class CacheEngineCronJob {
    __METHOD__
    public function execute(array $args): int {
        file_put_contents(__DIR__.'/executed.json',json_encode($args));return __RESULT__;
    }
}}
__HELPER__
namespace {class XC_Bootstrap {
    public const CONTEXT_CLI='cli';
    public static function boot($context): void {file_put_contents(__DIR__.'/booted','yes');}
}}
'''.replace('__METHOD__', method).replace('__HELPER__', support).replace('__RESULT__', str(result))
        (root / 'panel/src/bootstrap.php').write_text(source, encoding='utf-8')
        completed = subprocess.run(['php', '-n', str(runner)], capture_output=True, text=True, timeout=10)
        return root, completed

    def test_legacy_engine_never_boots_or_executes_full_default(self):
        root, completed = self.run_fixture(incremental=False)
        self.assertEqual(completed.returncode, 1)
        self.assertEqual(completed.stderr.strip(), 'CACHE_INCREMENTAL_UNSUPPORTED')
        self.assertFalse((root / 'panel/src/booted').exists())
        self.assertFalse((root / 'panel/src/executed.json').exists())

    def test_missing_helper_or_incompatible_method_fails_before_boot(self):
        for options in [{'helper': False}, {'private': False}]:
            with self.subTest(options=options):
                root, completed = self.run_fixture(**options)
                self.assertEqual(completed.returncode, 1)
                self.assertEqual(completed.stderr.strip(), 'CACHE_INCREMENTAL_UNSUPPORTED')
                self.assertFalse((root / 'panel/src/booted').exists())
                self.assertFalse((root / 'panel/src/executed.json').exists())

    def test_supported_engine_receives_only_incremental_mode_and_keeps_exit_status(self):
        for expected in [0, 7]:
            with self.subTest(exit_status=expected):
                root, completed = self.run_fixture(result=expected)
                self.assertEqual(completed.returncode, expected)
                self.assertEqual(completed.stderr, '')
                self.assertEqual((root / 'panel/src/booted').read_text(), 'yes')
                self.assertEqual(json.loads((root / 'panel/src/executed.json').read_text()), ['incremental'])


@unittest.skipUnless(shutil.which('php'), 'PHP CLI required for real rollback guard')
class LightRunnerGuard(unittest.TestCase):
    def run_fixture(self, *, light=True, refresh=True, counts=True, result=0):
        temporary = tempfile.TemporaryDirectory(prefix='cache-light-runner-')
        self.addCleanup(temporary.cleanup)
        root = pathlib.Path(temporary.name)
        (root / 'deployment').mkdir()
        (root / 'runtime').mkdir()
        (root / 'panel/src').mkdir(parents=True)
        runner = root / 'deployment/maintenance.php'
        runner.write_bytes((ROOT / 'deployment/maintenance.php').read_bytes())
        (root / 'runtime/bootstrap.php').write_text('<?php // no database in fixture')
        method = 'private function loadCron(bool $startup, bool $light=false): void {}' if light else 'private function loadCron(bool $startup): void {}'
        refresh_method = 'public function refreshCatalog(): bool {return true;}' if refresh else ''
        counts_method = 'public function catalogWriteCounts(): array {return [];}' if counts else ''
        source = '''<?php
namespace XcVm\\Cli\\CronJobs {class CacheCronJob {
    __METHOD__ __REFRESH__ __COUNTS__
    public function execute(array $args): int {
        file_put_contents(__DIR__.'/executed.json',json_encode($args));return __RESULT__;
    }
}}
namespace XcVm\\Domain\\Stream {class IptvOrgCatalog {
    public static function app(): self {return new self();}
    public function initialized(): bool {return false;}
}}
namespace {class XC_Bootstrap {
    public const CONTEXT_CLI='cli';
    public static function boot($context): void {file_put_contents(__DIR__.'/booted','yes');}
}}
'''.replace('__METHOD__', method).replace('__REFRESH__', refresh_method).replace('__COUNTS__', counts_method).replace('__RESULT__', str(result))
        (root / 'panel/src/bootstrap.php').write_text(source, encoding='utf-8')
        completed = subprocess.run(['php', '-n', str(runner)], capture_output=True, text=True, timeout=10)
        return root, completed

    def test_legacy_and_incomplete_light_contract_never_boot_or_execute_full(self):
        for options in [{'light': False}, {'refresh': False}, {'counts': False}]:
            with self.subTest(options=options):
                root, completed = self.run_fixture(**options)
                self.assertEqual(completed.returncode, 1)
                self.assertEqual(completed.stderr.strip(), 'CACHE_LIGHT_UNSUPPORTED')
                self.assertFalse((root / 'panel/src/booted').exists())
                self.assertFalse((root / 'panel/src/executed.json').exists())

    def test_supported_light_mode_receives_exact_argument_and_preserves_failure(self):
        for expected in [0, 6]:
            with self.subTest(exit_status=expected):
                root, completed = self.run_fixture(result=expected)
                self.assertEqual(completed.returncode, expected)
                self.assertEqual(completed.stderr, '')
                self.assertEqual((root / 'panel/src/booted').read_text(), 'yes')
                self.assertEqual(json.loads((root / 'panel/src/executed.json').read_text()), ['light'])


if __name__ == '__main__':
    unittest.main()
