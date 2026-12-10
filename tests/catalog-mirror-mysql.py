"""Real legacy-schema catalog mirror QA on a disposable private-socket MariaDB.

No system/client service, TCP port, saved credentials or production state is used.
Default fixtures are small; --bulk additionally tests 10,000 live records.
"""
import argparse
import json
import os
import pathlib
import pwd
import shutil
import subprocess
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser()
parser.add_argument('--bulk', action='store_true')
args = parser.parse_args()
if shutil.disk_usage(tempfile.gettempdir()).free < 384 * 1024**2:
    raise RuntimeError('DISPOSABLE_DATABASE_SPACE_REQUIRED')
# WSL's virtual filesystem can report more free space than its physical C drive.
powershell = pathlib.Path('/mnt/c/Windows/System32/WindowsPowerShell/v1.0/powershell.exe')
if powershell.is_file():
    physical = subprocess.run([str(powershell), '-NoProfile', '-NonInteractive', '-Command',
                               '(Get-PSDrive -Name C).Free'], capture_output=True, text=True, timeout=20)
    if physical.returncode or int(physical.stdout.strip()) < 384 * 1024**2:
        raise RuntimeError('PHYSICAL_DATABASE_SPACE_REQUIRED')

with tempfile.TemporaryDirectory(prefix='catalog-mirror-mysql-') as directory:
    work = pathlib.Path(directory)
    work.chmod(0o700)
    data = work / 'data'
    socket = work / 'mysql.sock'
    user = pwd.getpwuid(os.geteuid()).pw_name
    with (work / 'install.log').open('wb') as log:
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(data),
                        '--user=' + user, '--auth-root-authentication-method=normal',
                        '--skip-test-db', '--innodb-log-file-size=8M', '--aria-log-file-size=8M'],
                       stdout=log, stderr=log, check=True, timeout=60)
    process = subprocess.Popen([
        'mariadbd', '--no-defaults', '--datadir=' + str(data), '--socket=' + str(socket),
        '--pid-file=' + str(work / 'mysql.pid'), '--skip-networking', '--user=' + user,
        '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M',
        '--innodb-flush-log-at-trx-commit=2', '--aria-log-file-size=8M',
        '--innodb-temp-data-file-path=ibtmp1:12M:autoextend:max:32M',
        '--log-error=' + str(work / 'mysql.log'), '--skip-log-bin',
    ], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(socket), '-u', 'root']
    started = time.monotonic()
    try:
        for _ in range(100):
            if process.poll() is not None:
                raise RuntimeError('DISPOSABLE_DATABASE_START_FAILED')
            if socket.exists() and subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
                break
            time.sleep(.1)
        else:
            raise RuntimeError('DISPOSABLE_DATABASE_READINESS_TIMEOUT')
        name = 'catalog_mirror_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + name + '` CHARACTER SET utf8mb4'],
                       check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [name], stdin=schema, check=True, capture_output=True, timeout=30)
        env = dict(os.environ, HORUS_CATALOG_TEST_SOCKET=str(socket), HORUS_CATALOG_TEST_DATABASE=name,
                   HORUS_CATALOG_TEST_BULK='10000' if args.bulk else '0')
        result = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-importer.php')], env=env,
                                text=True, capture_output=True, timeout=300 if args.bulk else 120)
        if result.returncode:
            print(result.stdout + '\n' + result.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_DATABASE_QA_FAILED')
        print(result.stdout, flush=True)
        cache = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-cache.php')], env=env,
                               text=True, capture_output=True, timeout=120)
        if cache.returncode:
            print(cache.stdout + '\n' + cache.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_CACHE_QA_FAILED')
        print(cache.stdout, flush=True)
        # A separate empty schema proves the approval hold creates neither
        # business rows nor an ownership table, without disturbing importer QA.
        approval_database = 'catalog_mirror_approval_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + approval_database + '` CHARACTER SET utf8mb4'],
                       check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [approval_database], stdin=schema, check=True, capture_output=True, timeout=30)
        approval_env = dict(env, HORUS_CATALOG_TEST_DATABASE=approval_database)
        approval = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-approval.php')], env=approval_env,
                                  text=True, capture_output=True, timeout=120)
        if approval.returncode:
            print(approval.stdout + '\n' + approval.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_APPROVAL_QA_FAILED')
        print(approval.stdout, flush=True)
        options_database = 'catalog_mirror_options_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + options_database + '` CHARACTER SET utf8mb4'],
                       check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [options_database], stdin=schema, check=True, capture_output=True, timeout=30)
        options = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-source-options.php')],
                                 env=dict(env, HORUS_CATALOG_TEST_DATABASE=options_database),
                                 text=True, capture_output=True, timeout=180)
        if options.returncode:
            print(options.stdout + '\n' + options.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_SOURCE_OPTIONS_QA_FAILED')
        print(options.stdout, flush=True)
        addition_database = 'catalog_mirror_addition_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + addition_database + '` CHARACTER SET utf8mb4'],
                       check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [addition_database], stdin=schema, check=True, capture_output=True, timeout=30)
        addition = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-addition.php')],
                                  env=dict(env, HORUS_CATALOG_TEST_DATABASE=addition_database),
                                  text=True, capture_output=True, timeout=180)
        if addition.returncode:
            print(addition.stdout + '\n' + addition.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_ADDITION_QA_FAILED')
        print(addition.stdout, flush=True)
        selection_database = 'catalog_mirror_selection_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + selection_database + '` CHARACTER SET utf8mb4'],
                       check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [selection_database], stdin=schema, check=True, capture_output=True, timeout=30)
        selection = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-selection.php')],
                                   env=dict(env, HORUS_CATALOG_TEST_DATABASE=selection_database),
                                   text=True, capture_output=True, timeout=180)
        if selection.returncode:
            print(selection.stdout + '\n' + selection.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_SELECTION_QA_FAILED')
        print(selection.stdout, flush=True)
        preflight_database = 'catalog_mirror_preflight_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + preflight_database + '` CHARACTER SET utf8mb4'],
                       check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [preflight_database], stdin=schema, check=True, capture_output=True, timeout=30)
        preflight = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-preflight.php')],
                                  env=dict(env, HORUS_CATALOG_TEST_DATABASE=preflight_database),
                                  text=True, capture_output=True, timeout=240)
        if preflight.returncode:
            print(preflight.stdout + '\n' + preflight.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_PREFLIGHT_QA_FAILED')
        print(preflight.stdout, flush=True)
        incremental_database = 'catalog_mirror_incremental_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + incremental_database + '` CHARACTER SET utf8mb4'],
                       check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [incremental_database], stdin=schema, check=True, capture_output=True, timeout=30)
        incremental = subprocess.run(['php', str(ROOT / 'tests/catalog-mirror-incremental.php')],
                                    env=dict(env, HORUS_CATALOG_TEST_DATABASE=incremental_database),
                                    text=True, capture_output=True, timeout=180)
        if incremental.returncode:
            print(incremental.stdout + '\n' + incremental.stderr, flush=True)
            raise RuntimeError('CATALOG_MIRROR_REAL_INCREMENTAL_QA_FAILED')
        print(incremental.stdout, flush=True)
        size = sum(path.stat().st_size for path in data.rglob('*') if path.is_file())
        print(json.dumps({'accepted': True, 'private_socket_only': True, 'production_touched': False,
                          'legacy_schema': True, 'bulk_records': 10000 if args.bulk else 0,
                          'database_bytes': size, 'seconds': round(time.monotonic() - started, 3)}))
    finally:
        process.terminate()
        try:
            process.wait(timeout=15)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait(timeout=5)
