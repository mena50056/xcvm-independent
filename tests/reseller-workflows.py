"""Run the real reseller regression journeys against a private-socket MariaDB.

The selected existing PHPUnit cases exercise the production domain services and
native AJAX routes, including child requests and concurrent credit/trial saves.
No installed database, TCP listener, saved credential or production host is used.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
from pathlib import Path
import pwd
import shutil
import subprocess
import tempfile
import time
import xml.etree.ElementTree as ET


ROOT = Path(__file__).resolve().parents[1]
PATTERNS = (
    '*Reseller*Test.php', '*Credits*Test.php', '*ActiveCode*Test.php',
    'AuditLineUser*Test.php', 'TicketVisibilityTest.php', 'ResellerPackageBouquetsTest.php',
    'AuditFormRulesTrialPackageTest.php', 'AuditDecisionPackagesOfficialTest.php',
    'DomainResolverTest.php',
)


def source_hashes():
    folders = ['panel/src/Core', 'panel/src/Domain', 'panel/src/Public/Controllers/Reseller',
               'panel/src/Public/Views/reseller', 'panel/src/Public/Views/layouts/reseller',
               'panel/src/Public/assets/admin/xcvm']
    files = {path for folder in folders for path in (ROOT / folder).rglob('*')
             if path.is_file() and path.suffix in {'.php', '.js', '.css'}}
    files.update(ROOT / name for name in [
        'panel/src/Public/routes/reseller.php',
        'panel/src/Public/Controllers/Admin/Ajax/CategoryTemplateAjaxController.php',
        'runtime/ui-shared/Services.php',
    ])
    return {path.relative_to(ROOT).as_posix(): hashlib.sha256(path.read_bytes().replace(b'\r\n', b'\n')).hexdigest()
            for path in sorted(files)}


def ensure_space():
    minimum = 384 * 1024**2
    if shutil.disk_usage(tempfile.gettempdir()).free < minimum:
        raise RuntimeError('DISPOSABLE_RESELLER_DATABASE_SPACE_REQUIRED')
    # WSL's virtual filesystem can have more room than its physical host drive.
    powershell = Path('/mnt/c/Windows/System32/WindowsPowerShell/v1.0/powershell.exe')
    if powershell.is_file():
        physical = subprocess.run(
            [str(powershell), '-NoProfile', '-NonInteractive', '-Command', '(Get-PSDrive -Name C).Free'],
            capture_output=True, text=True, timeout=20,
        )
        if physical.returncode or int(physical.stdout.strip()) < minimum:
            raise RuntimeError('PHYSICAL_RESELLER_DATABASE_SPACE_REQUIRED')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--report', type=Path, help='Optional local report; excludes case payloads and credentials.')
    parser.add_argument('--filter', help='Optional PHPUnit class/method filter for a named regression check.')
    args = parser.parse_args()
    ensure_space()
    tests = sorted({path for pattern in PATTERNS for path in (ROOT / 'panel/tests/Unit').glob(pattern)})
    if len(tests) < 30:
        raise RuntimeError('EXPECTED_RESELLER_REGRESSION_SUITES_MISSING')
    php = os.environ.get('PHP_BIN', 'php')
    if os.environ.get('PHPUNIT_BIN'):
        executable = os.environ['PHPUNIT_BIN']
        phpunit = [php, executable] if executable.endswith('.phar') else [executable]
    elif (ROOT / 'panel/tests/phpunit.phar').is_file():
        phpunit = [php, str(ROOT / 'panel/tests/phpunit.phar')]
    elif shutil.which('phpunit'):
        phpunit = [shutil.which('phpunit')]
    else:
        raise RuntimeError('PHPUNIT_10_REQUIRED_SET_PHPUNIT_BIN_OR_INSTALL_PHPUNIT')
    before = source_hashes()
    started = time.monotonic()
    with tempfile.TemporaryDirectory(prefix='reseller-workflows-mysql-') as directory:
        work = Path(directory)
        work.chmod(0o700)
        data, socket = work / 'data', work / 'mysql.sock'
        user = pwd.getpwuid(os.geteuid()).pw_name
        with (work / 'install.private.log').open('wb') as log:
            subprocess.run(
                ['mariadb-install-db', '--no-defaults', '--datadir=' + str(data), '--user=' + user,
                 '--auth-root-authentication-method=normal', '--skip-test-db',
                 '--innodb-log-file-size=8M', '--aria-log-file-size=8M'],
                stdout=log, stderr=log, check=True, timeout=60,
            )
        process = subprocess.Popen(
            ['mariadbd', '--no-defaults', '--datadir=' + str(data), '--socket=' + str(socket),
             '--pid-file=' + str(work / 'mysql.pid'), '--skip-networking', '--user=' + user,
             '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M',
             '--innodb-flush-log-at-trx-commit=2', '--aria-log-file-size=8M',
             '--innodb-temp-data-file-path=ibtmp1:12M:autoextend:max:32M',
             '--log-error=' + str(work / 'mysql.private.log'), '--skip-log-bin'],
            stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        client = ['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(socket), '-u', 'root']
        try:
            for _ in range(100):
                if process.poll() is not None:
                    raise RuntimeError('DISPOSABLE_RESELLER_DATABASE_START_FAILED')
                if socket.exists() and subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
                    break
                time.sleep(.1)
            else:
                raise RuntimeError('DISPOSABLE_RESELLER_DATABASE_READINESS_TIMEOUT')
            config = ET.Element('phpunit', {
                'bootstrap': str(ROOT / 'panel/tests/bootstrap.php'),
                'cacheDirectory': str(work / 'phpunit-cache'),
                'failOnRisky': 'true', 'failOnWarning': 'true',
            })
            suite = ET.SubElement(ET.SubElement(config, 'testsuites'), 'testsuite', {'name': 'Isolated reseller workflows'})
            for path in tests:
                ET.SubElement(suite, 'file').text = str(path)
            ET.SubElement(ET.SubElement(config, 'php'), 'ini', {'name': 'memory_limit', 'value': '512M'})
            config_path = work / 'phpunit.xml'
            ET.ElementTree(config).write(config_path, encoding='utf-8', xml_declaration=True)
            junit = work / 'junit.xml'
            # These values replace every inherited target. TestDb and its child
            # PHP requests must connect to this throwaway daemon, never a fallback.
            env = dict(os.environ, XCVM_TEST_DB_DSN='mysql:unix_socket=' + str(socket),
                       XCVM_TEST_DB_USER='root', XCVM_TEST_DB_PASS='', XCVM_LAB_STATE=str(work / 'runtime-state'))
            command = [*phpunit, '--configuration', str(config_path),
                       '--colors=never', '--no-progress', '--do-not-cache-result', '--log-junit', str(junit)]
            if args.filter:
                command += ['--filter', args.filter]
            result = subprocess.run(
                command,
                cwd=ROOT, env=env, text=True, capture_output=True, timeout=900,
            )
            print(result.stdout, end='', flush=True)
            if result.stderr.strip():
                print(result.stderr, flush=True)
            if not junit.is_file():
                raise RuntimeError('RESELLER_WORKFLOW_JUNIT_REPORT_MISSING')
            document = ET.parse(junit)
            cases = document.findall('.//testcase')
            failures = sum(len(case.findall('failure')) + len(case.findall('error')) for case in cases)
            skipped = sum(len(case.findall('skipped')) for case in cases)
            after = source_hashes()
            report = {
                'accepted': result.returncode == 0 and failures == 0 and len(cases) >= (1 if args.filter else 100) and skipped == 0 and before == after,
                'full_suite': not bool(args.filter), 'filter': args.filter,
                'test_files': len(tests), 'test_cases': len(cases),
                'assertions': sum(int(case.get('assertions', '0')) for case in cases),
                'failures': failures, 'skipped': skipped,
                'database_engine': 'MariaDB', 'private_socket_only': True, 'production_touched': False,
                'elapsed_seconds': round(time.monotonic() - started, 2),
                'source_unchanged_during_test': before == after,
                'source_sha256': before,
                'test_source_sha256': {path.relative_to(ROOT).as_posix(): hashlib.sha256(path.read_bytes().replace(b'\r\n', b'\n')).hexdigest() for path in tests},
                'test_classes': sorted({case.get('class', case.get('classname', '')) for case in cases}),
            }
            if args.report:
                args.report.parent.mkdir(parents=True, exist_ok=True)
                args.report.write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
            print(json.dumps({key: value for key, value in report.items() if key not in {'source_sha256', 'test_source_sha256', 'test_classes'}}))
            if not report['accepted']:
                raise RuntimeError('REAL_RESELLER_WORKFLOW_QA_FAILED')
        finally:
            process.terminate()
            try:
                process.wait(timeout=15)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait(timeout=5)


if __name__ == '__main__':
    main()
