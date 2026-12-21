"""Real synthetic MariaDB regression for episode-cache order and online index.

Own private Unix socket only; no configured DB, application boot or TCP listener.
Default5000 rows suits CI. --rows500000 supplies an isolated benchmark receipt.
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
    size = 0
    for path in directory.rglob('*'):
        try:
            if path.is_file() and not path.is_symlink():
                size += path.stat().st_size
        except FileNotFoundError:
            # MariaDB may remove a private temporary sort file during sampling.
            continue
    return size


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--rows', type=int, default=5000)
    parser.add_argument('--receipt', type=Path)
    parser.add_argument('--ram', action='store_true', help='Use only /dev/shm, protecting constrained host disks.')
    args = parser.parse_args()
    require(os.name == 'posix' and 1000 <= args.rows <= 500000, 'LINUX_AND_BOUNDED_ROWS_REQUIRED')
    require(all(shutil.which(tool) for tool in ['mariadb', 'mariadb-install-db', 'mariadbd', 'php']), 'MYSQL_TEST_TOOLS_REQUIRED')
    require(args.receipt is None or not args.receipt.exists(), 'RECEIPT_ALREADY_EXISTS')
    base = Path('/dev/shm') if args.ram else Path(tempfile.gettempdir())
    require(base.is_dir() and not base.is_symlink() and shutil.disk_usage(base).free >= 768 * 1024**2, 'ISOLATED_DATABASE_SPACE_REQUIRED')
    work = Path(tempfile.mkdtemp(prefix='cache-series-query-', dir=base))
    work.chmod(0o700)
    data, socket = work / 'data', work / 'mysql.sock'
    user = pwd.getpwuid(os.geteuid()).pw_name
    server = None
    test = None
    report = None
    started = time.monotonic()
    try:
        with (work / 'database.log').open('wb') as log:
            initialization = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(data),
                '--user=' + user, '--auth-root-authentication-method=normal', '--skip-test-db',
                '--innodb-log-file-size=16M', '--aria-log-file-size=8M'], stdout=log, stderr=log, timeout=60)
            require(initialization.returncode == 0, 'PRIVATE_DATABASE_INITIALIZATION_FAILED')
            server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(data), '--socket=' + str(socket),
                '--user=' + user, '--pid-file=' + str(work / 'mysql.pid'), '--skip-networking', '--skip-log-bin',
                '--skip-name-resolve', '--innodb-buffer-pool-size=128M', '--innodb-log-file-size=16M',
                '--innodb-flush-log-at-trx-commit=2', '--aria-log-file-size=8M', '--performance-schema=OFF',
                '--innodb-temp-data-file-path=ibtmp1:12M:autoextend:max:64M', '--tmpdir=' + str(work),
                '--max-connections=4', '--max-allowed-packet=16M'], stdin=subprocess.DEVNULL, stdout=log, stderr=log)
            client = ['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(socket), '-u', 'root', '--batch', '--skip-column-names']
            for _ in range(100):
                require(server.poll() is None, 'PRIVATE_DATABASE_START_FAILED')
                if socket.exists() and subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
                    break
                time.sleep(.1)
            else:
                raise RuntimeError('PRIVATE_DATABASE_READINESS_TIMEOUT')
            networking = subprocess.run(client + ['-e', 'SELECT @@skip_networking'], capture_output=True, text=True, timeout=10)
            require(networking.returncode == 0 and networking.stdout.strip() == '1', 'NO_TCP_REQUIRED')
            subprocess.run(client + ['-e', 'CREATE DATABASE cache_series_query_qa CHARACTER SET utf8mb4'], check=True, capture_output=True, timeout=10)
            environment = dict(os.environ, HORUS_CACHE_QUERY_TEST_WORK=str(work),
                HORUS_CACHE_QUERY_TEST_SOCKET=str(socket), HORUS_CACHE_QUERY_TEST_ROWS=str(args.rows))
            with (work / 'test-output.json').open('w') as output_stream, (work / 'test-errors.log').open('w') as error_stream:
                test = subprocess.Popen(['php', '-d', 'memory_limit=512M', str(ROOT / 'tests/cache-series-query-mysql.php')],
                    stdout=output_stream, stderr=error_stream, text=True, env=environment)
                peak = bytes_used(work)
                while test.poll() is None:
                    peak = max(peak, bytes_used(work))
                    if peak > 768 * 1024**2 or time.monotonic() - started > 240:
                        test.terminate()
                        test.wait(timeout=10)
                        raise RuntimeError('PRIVATE_DATABASE_BUDGET_EXCEEDED')
                    time.sleep(.1)
            output = (work / 'test-output.json').read_text()
            errors = (work / 'test-errors.log').read_text()
            if test.returncode:
                print(errors[-5000:], flush=True)
                raise RuntimeError('CACHE_SERIES_REAL_DATABASE_REGRESSION_FAILED')
            report = json.loads(output)
            require(report.get('accepted') is True, 'CACHE_SERIES_ACCEPTANCE_REQUIRED')
            report.update({'socket_only_verified': True, 'peak_RAM_filesystem_bytes': peak,
                           'total_seconds': round(time.monotonic() - started, 4)})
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
        # Exact mkdtemp-owned path only, never a supplied deployment target.
        require(work.parent == base and work.name.startswith('cache-series-query-') and not work.is_symlink(), 'CLEANUP_PATH_GUARD')
        shutil.rmtree(work)
    require(report is not None, 'MISSING_ACCEPTANCE_REPORT')
    report['own_database_and_RAM_fixture_cleaned'] = True
    if args.receipt:
        args.receipt.write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
    print(json.dumps(report))


if __name__ == '__main__':
    main()
