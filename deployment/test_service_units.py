"""Validate the actual fresh-install service generator without touching systemd."""
import ast
import configparser
import pathlib
import unittest


class ServiceUnits(unittest.TestCase):
    def setUp(self):
        tree = ast.parse(pathlib.Path(__file__).with_name('configure.py').read_text())
        function = next(n for n in tree.body if isinstance(n, ast.FunctionDef) and n.name == 'unit')
        self.files = {}
        self.env = {'ROOT': pathlib.Path('/opt/horus_xc'), 'SRC': pathlib.Path('/opt/horus_xc/panel/src'),
                    'php': '/opt/horus_xc/panel/src/bin/php/bin/php',
                    'write': lambda path, text: self.files.update({path: text})}
        exec(compile(ast.Module(body=[function], type_ignores=[]), '<unit generator>', 'exec'), self.env)
        self.signals_call = next(n for n in ast.walk(tree) if isinstance(n, ast.Call)
                                 and isinstance(n.func, ast.Name) and n.func.id == 'unit'
                                 and n.args and isinstance(n.args[0], ast.Constant)
                                 and n.args[0].value == 'xcvm-independent-signals')

    def test_signals_waits_for_dependencies_and_recovers_clean_database_failure(self):
        eval(compile(ast.Expression(self.signals_call), '<signals unit>', 'eval'), self.env)
        unit = configparser.ConfigParser(interpolation=None, strict=False)
        unit.read_string(self.files['/etc/systemd/system/xcvm-independent-signals.service'])
        self.assertEqual(unit['Service']['Restart'], 'always')
        self.assertEqual(unit['Service']['RestartSec'], '3')
        self.assertEqual(unit['Service']['User'], 'xcvm_lab')
        self.assertTrue({'mariadb.service', 'redis-server.service', 'nginx.service',
                         'xcvm-independent-lab.service'}.issubset(set(unit['Unit']['After'].split())))

    def test_other_services_keep_existing_restart_policy(self):
        self.env['unit']('other-service', '/bin/true')
        unit = configparser.ConfigParser(interpolation=None, strict=False)
        unit.read_string(self.files['/etc/systemd/system/other-service.service'])
        self.assertEqual(unit['Service']['Restart'], 'on-failure')

    def test_monitor_and_sync_wait_for_stores_and_retry_clean_bootstrap_exit(self):
        tree = ast.parse(pathlib.Path(__file__).with_name('configure.py').read_text())
        for name in ['xcvm-independent-monitor', 'xcvm-independent-fanout-sync']:
            with self.subTest(service=name):
                call = next(n for n in ast.walk(tree) if isinstance(n, ast.Call)
                            and isinstance(n.func, ast.Name) and n.func.id == 'unit'
                            and n.args and isinstance(n.args[0], ast.Constant)
                            and n.args[0].value == name)
                eval(compile(ast.Expression(call), '<MAIN daemon unit>', 'eval'), self.env)
                unit = configparser.ConfigParser(interpolation=None, strict=False)
                unit.read_string(self.files['/etc/systemd/system/' + name + '.service'])
                self.assertEqual(unit['Service']['Restart'], 'always')
                self.assertTrue({'mariadb.service', 'redis-server.service'}.issubset(
                    set(unit['Unit']['After'].split())))
                self.assertEqual(unit['Service']['User'], 'xcvm_lab')


if __name__ == '__main__':
    unittest.main()
