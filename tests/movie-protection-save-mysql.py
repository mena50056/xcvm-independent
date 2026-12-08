"""Actual single and bulk movie saves on disposable MariaDB, no TCP or live state."""
import os
import pathlib
import pwd
import shutil
import subprocess
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]
if shutil.disk_usage(tempfile.gettempdir()).free < 384 * 1024**2:
    raise RuntimeError('DISPOSABLE_MOVIE_DATABASE_SPACE_REQUIRED')
powershell = pathlib.Path('/mnt/c/Windows/System32/WindowsPowerShell/v1.0/powershell.exe')
if powershell.is_file():
    physical = subprocess.run([str(powershell), '-NoProfile', '-NonInteractive', '-Command',
                               '(Get-PSDrive -Name C).Free'], capture_output=True, text=True, timeout=20)
    if physical.returncode or int(physical.stdout.strip()) < 384 * 1024**2:
        raise RuntimeError('PHYSICAL_MOVIE_DATABASE_SPACE_REQUIRED')

php = os.environ.get('HORUS_MOVIE_SAVE_PHP', os.environ.get('PHP_BIN', 'php'))
with tempfile.TemporaryDirectory(prefix='movie-protection-mysql-') as directory:
    work = pathlib.Path(directory)
    work.chmod(0o700)
    data, socket = work / 'data', work / 'mysql.sock'
    user = pwd.getpwuid(os.geteuid()).pw_name
    with (work / 'install.private.log').open('wb') as log:
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(data),
                        '--user=' + user, '--auth-root-authentication-method=normal', '--skip-test-db',
                        '--innodb-log-file-size=8M', '--aria-log-file-size=8M'],
                       stdout=log, stderr=log, check=True, timeout=60)
    process = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(data),
        '--socket=' + str(socket), '--pid-file=' + str(work / 'mysql.pid'), '--skip-networking',
        '--user=' + user, '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M',
        '--innodb-flush-log-at-trx-commit=2', '--aria-log-file-size=8M',
        '--innodb-temp-data-file-path=ibtmp1:12M:autoextend:max:32M',
        '--log-error=' + str(work / 'mysql.private.log'), '--skip-log-bin'],
        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(socket), '-u', 'root']
    try:
        for _ in range(100):
            if process.poll() is not None:
                raise RuntimeError('DISPOSABLE_MOVIE_DATABASE_START_FAILED')
            if socket.exists() and subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
                break
            time.sleep(.1)
        else:
            raise RuntimeError('DISPOSABLE_MOVIE_DATABASE_READINESS_TIMEOUT')
        database = 'movie_protection_save_qa'
        subprocess.run(client + ['-e', 'CREATE DATABASE `' + database + '` CHARACTER SET utf8mb4'], check=True, capture_output=True)
        with (ROOT / 'panel/src/bin/install/database.sql').open('rb') as schema:
            subprocess.run(client + [database], stdin=schema, check=True, capture_output=True, timeout=30)
        command = [php]
        if os.environ.get('HORUS_MOVIE_SAVE_PHP_INI'):
            command += ['-c', os.environ['HORUS_MOVIE_SAVE_PHP_INI']]
        command += ['-d', 'error_log=' + str(work / 'php.private.log'), '-d', 'display_errors=stderr',
                    '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'opcache.enable_cli=0',
                    str(ROOT / 'tests/movie-protection-save.php')]
        env = dict(os.environ, HORUS_MOVIE_SAVE_SOCKET=str(socket), HORUS_MOVIE_SAVE_DATABASE=database,
                   HORUS_MOVIE_SAVE_WORK=str(work), XCVM_LAB_STATE=str(work / 'runtime-state'))
        # A bundled runtime's explicit INI already names its own extensions.
        # System PHP loads PDO/MySQL from conf.d and must retain its scan path.
        if os.environ.get('HORUS_MOVIE_SAVE_PHP_INI'):
            env['PHP_INI_SCAN_DIR'] = ''
        result = subprocess.run(command, env=env, text=True, capture_output=True, timeout=120)
        print(result.stdout, end='', flush=True)
        if result.returncode:
            print(result.stderr, flush=True)
            raise RuntimeError('REAL_MOVIE_PROTECTION_SAVE_QA_FAILED')
        if result.stderr.strip():
            print(result.stderr, flush=True)
            raise RuntimeError('REAL_MOVIE_SAVE_UNEXPECTED_PHP_DIAGNOSTIC')
    finally:
        process.terminate()
        try:
            process.wait(timeout=15)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait(timeout=5)
