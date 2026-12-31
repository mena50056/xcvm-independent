"""Actual incremental-cache regression on an owned socket-only synthetic MariaDB.

No application boot, configured credentials, TCP database, or production data.
Use --ram to keep all temporary database/cache files off the host disk.
"""
import argparse
import json
import os
from pathlib import Path
import pwd
import shutil
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]


def require(condition, code):
    if not condition:
        raise RuntimeError(code)


def bytes_used(directory):
    total = 0
    for path in directory.rglob('*'):
        try:
            if path.is_file() and not path.is_symlink():
                total += path.stat().st_size
        except FileNotFoundError:
            pass
    return total


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--rows', type=int, default=5000)
    parser.add_argument('--receipt', type=Path)
    parser.add_argument('--ram', action='store_true')
    parser.add_argument('--benchmark-only', action='store_true', help='Benchmark initial and unchanged cycles; normal run covers all mutation/failure cases.')
    args = parser.parse_args()
    require(os.name == 'posix' and 1000 <= args.rows <= 100000, 'LINUX_AND_BOUNDED_ROWS_REQUIRED')
    require(all(shutil.which(t) for t in ['mariadb', 'mariadb-install-db', 'mariadbd', 'php']), 'MYSQL_TEST_TOOLS_REQUIRED')
    require(args.receipt is None or not args.receipt.exists(), 'RECEIPT_ALREADY_EXISTS')
    base = Path('/dev/shm') if args.ram else Path(tempfile.gettempdir())
    require(base.is_dir() and not base.is_symlink() and shutil.disk_usage(base).free >= 768 * 1024**2,
            'ISOLATED_DATABASE_SPACE_REQUIRED')
    work = Path(tempfile.mkdtemp(prefix='cache-incremental-', dir=base))
    work.chmod(0o700)
    data, sock = work / 'data', work / 'mysql.sock'
    user = pwd.getpwuid(os.geteuid()).pw_name
    server = test = report = None
    started = time.monotonic()
    try:
        with (work / 'database.log').open('wb') as log:
            initial = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(data),
                '--user=' + user, '--auth-root-authentication-method=normal', '--skip-test-db',
                '--innodb-log-file-size=16M', '--aria-log-file-size=8M'], stdout=log, stderr=log, timeout=60)
            require(initial.returncode == 0, 'PRIVATE_DATABASE_INITIALIZATION_FAILED')
            server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(data), '--socket=' + str(sock),
                '--user=' + user, '--pid-file=' + str(work / 'mysql.pid'), '--skip-networking', '--skip-log-bin',
                '--skip-name-resolve', '--event-scheduler=OFF', '--innodb-buffer-pool-size=96M',
                '--innodb-log-file-size=16M', '--innodb-flush-log-at-trx-commit=2', '--aria-log-file-size=8M',
                '--performance-schema=OFF', '--innodb-temp-data-file-path=ibtmp1:12M:autoextend:max:64M',
                '--tmpdir=' + str(work), '--max-connections=4', '--max-allowed-packet=16M'],
                stdin=subprocess.DEVNULL, stdout=log, stderr=log)
            client = ['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(sock), '-u', 'root',
                      '--batch', '--skip-column-names']
            for _ in range(100):
                require(server.poll() is None, 'PRIVATE_DATABASE_START_FAILED')
                if sock.exists() and subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
                    break
                time.sleep(.1)
            else:
                raise RuntimeError('PRIVATE_DATABASE_READINESS_TIMEOUT')
            check = subprocess.run(client + ['-e', 'SELECT @@skip_networking,@@event_scheduler'],
                                   capture_output=True, text=True, timeout=10)
            require(check.returncode == 0 and check.stdout.strip() == '1\tOFF', 'SOCKET_ONLY_AND_EVENTS_OFF_REQUIRED')
            subprocess.run(client + ['-e', 'CREATE DATABASE cache_incremental_qa CHARACTER SET utf8mb4'],
                           check=True, capture_output=True, timeout=10)
            env = dict(os.environ, HORUS_INCREMENTAL_TEST_WORK=str(work), HORUS_INCREMENTAL_TEST_SOCKET=str(sock),
                       HORUS_INCREMENTAL_TEST_ROWS=str(args.rows), HORUS_SOURCE_KEY_DIR=str(work / 'source-keys'),
                       HORUS_INCREMENTAL_BENCHMARK_ONLY='1' if args.benchmark_only else '0')
            with (work / 'test-output.json').open('w') as stdout, (work / 'test-errors.log').open('w') as stderr:
                test = subprocess.Popen(['php', '-d', 'memory_limit=512M', str(ROOT / 'tests/cache-incremental-mysql.php')],
                                        stdout=stdout, stderr=stderr, text=True, env=env)
                peak = bytes_used(work)
                next_size_check = time.monotonic() + 1
                while test.poll() is None:
                    if time.monotonic() >= next_size_check:
                        peak = max(peak, bytes_used(work))
                        next_size_check = time.monotonic() + 1
                    if peak > 768 * 1024**2 or time.monotonic() - started > 240:
                        test.terminate()
                        test.wait(timeout=10)
                        raise RuntimeError('PRIVATE_DATABASE_BUDGET_EXCEEDED')
                    time.sleep(.1)
            if test.returncode:
                print((work / 'test-errors.log').read_text()[-5000:], flush=True)
                print((work / 'test-output.json').read_text()[-5000:], flush=True)
                raise RuntimeError('INCREMENTAL_CACHE_REAL_DATABASE_REGRESSION_FAILED')
            report = json.loads((work / 'test-output.json').read_text())
            require(report.get('accepted') is True, 'INCREMENTAL_CACHE_ACCEPTANCE_REQUIRED')
            report.update(socket_only_verified=True, events_off_verified=True, peak_fixture_bytes=peak,
                          total_seconds=round(time.monotonic() - started, 4))
    finally:
        if test is not None and test.poll() is None:
            test.terminate()
            try:
                test.wait(timeout=10)
            except subprocess.TimeoutExpired:
                test.kill()
                test.wait(timeout=10)
        if server is not None and server.poll() is None:
            server.terminate()
            try:
                server.wait(timeout=15)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(timeout=10)
        require(work.parent == base and work.name.startswith('cache-incremental-') and not work.is_symlink(),
                'CLEANUP_PATH_GUARD')
        shutil.rmtree(work)
    require(report is not None, 'MISSING_ACCEPTANCE_REPORT')
    report['owned_database_and_fixture_cleaned'] = True
    if args.receipt:
        args.receipt.write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
    print(json.dumps(report))


if __name__ == '__main__':
    main()
