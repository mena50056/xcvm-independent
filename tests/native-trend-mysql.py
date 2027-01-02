"""Real native code lifecycle and HTTP tests on private, disposable local services only."""
from __future__ import annotations
import json, os, pathlib, pwd, secrets, shutil, signal, socket, subprocess, time

ROOT = pathlib.Path(__file__).resolve().parents[1]
FORBIDDEN = {'tmp', 'logs', 'backups', 'content', 'storage', 'config', 'signals', 'modules',
             'bin', '__pycache__', '.git', 'node_modules', '.runtime-state', '.test-state'}


def copy_public(source: pathlib.Path, target: pathlib.Path) -> None:
    for directory, dirs, names in os.walk(source, followlinks=False):
        current = pathlib.Path(directory)
        dirs[:] = [name for name in dirs if name not in FORBIDDEN and not (current / name).is_symlink()]
        for name in names:
            path = current / name
            if path.is_symlink() or not path.is_file() or name.startswith('.env') or path.suffix.lower() in {'.key', '.pem', '.crt', '.enc', '.sqlite', '.log', '.pyc'} or name == 'config.ini':
                continue
            destination = target / path.relative_to(source)
            destination.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            shutil.copyfile(path, destination)


def main() -> None:
    if os.name != 'posix' or pathlib.Path('/tmp').resolve() != pathlib.Path('/tmp'):
        raise RuntimeError('Linux with a real /tmp is required for the disposable native suite')
    for name in ['php', 'mariadb', 'mariadbd', 'mariadb-install-db', 'redis-server']:
        if not shutil.which(name):
            raise RuntimeError('Missing local native test dependency: ' + name)
    os.umask(0o077)
    work = pathlib.Path('/tmp') / ('horus-native-trend-' + secrets.token_hex(6))
    work.mkdir(mode=0o700)
    app = work / 'xcvm-independent-lab'
    state = app / 'state'
    state.mkdir(mode=0o700, parents=True)
    processes: list[subprocess.Popen] = []
    handles = []
    success = False
    print('Preparing a disposable native fixture; existing databases are not used.', flush=True)
    env = dict(os.environ)
    for name in ['HORUS_MASTER_ACTIVATION_CONFIG', 'MYSQL_PWD', 'MYSQL_HOST', 'MYSQL_TCP_PORT']:
        env.pop(name, None)

    def log(name: str):
        handle = (work / name).open('xb')
        handles.append(handle)
        return handle

    def run_php(name: str, timeout: int = 90) -> None:
        result = subprocess.run(['php', str(ROOT / 'tests' / name)], env=env, capture_output=True, timeout=timeout)
        (work / (name + '.stdout.private.log')).write_bytes(result.stdout)
        (work / (name + '.stderr.private.log')).write_bytes(result.stderr)
        markers = {'native-trend-seed.php':'seeded', 'native-trend-migrations.php':'native_install_migrations_passed',
                   'native-trend-groups.php':'native_group_tests_passed', 'native-trend-lifecycle.php':'native_lifecycle_tests_passed',
                   'native-trend-contracts.php':'native_contract_tests_passed'}
        try:
            receipt = json.loads(result.stdout.decode('utf-8').splitlines()[-1])
        except (ValueError, IndexError):
            receipt = {}
        # The application's CLI exception handler can return zero after a caught
        # bootstrap error: a successful process alone is not a successful test.
        if result.returncode or receipt.get(markers[name]) is not True:
            raise RuntimeError('Native fixture failed: ' + name + ' (details retained privately)')
        print('PASS actual native fixture: ' + name, flush=True)

    try:
        copy_public(ROOT / 'panel/src', app / 'panel/src')
        copy_public(ROOT / 'runtime', app / 'runtime')
        print('Copied public native source without runtime state or credentials.', flush=True)
        (app / 'deployment').mkdir(mode=0o700)
        shutil.copyfile(ROOT / 'deployment/repository.json', app / 'deployment/repository.json')
        home = app / 'panel/src'
        (home / 'bin/install').mkdir(mode=0o700, parents=True)
        shutil.copyfile(ROOT / 'panel/src/bin/install/database.sql', home / 'bin/install/database.sql')
        for relative in ['tmp/crons', 'tmp/cache/lines', 'tmp/cache/streams', 'tmp/cache/series', 'tmp/logs',
                         'tmp/signals', 'tmp/player', 'tmp/flood', 'tmp/sessions', 'storage', 'content', 'backups', 'config']:
            (home / relative).mkdir(mode=0o700, parents=True, exist_ok=True)
        (home / 'tmp/crontab').write_text('native-trend-local-fixture\n', encoding='utf-8')
        (work / 'sessions').mkdir(mode=0o700)
        user = pwd.getpwuid(os.geteuid()).pw_name
        sock = work / 'mysql.sock'
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--user=' + user,
                        '--auth-root-authentication-method=normal', '--skip-test-db'], stdout=log('mysql-install.private.log'), stderr=subprocess.STDOUT, check=True, timeout=90)
        database = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--socket=' + str(sock),
            '--pid-file=' + str(work / 'mysql.pid'), '--user=' + user, '--skip-networking', '--skip-log-bin',
            '--event-scheduler=OFF', '--local-infile=0', '--innodb-buffer-pool-size=64M', '--innodb-log-file-size=16M',
            '--max-connections=16', '--log-error=' + str(work / 'mysql.private.log')], stdin=subprocess.DEVNULL,
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
        processes.append(database)
        client = ['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(sock), '-u', 'root']
        deadline = time.monotonic() + 40
        while time.monotonic() < deadline:
            if database.poll() is not None:
                raise RuntimeError('Private native database exited')
            if sock.exists() and subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True, timeout=3).returncode == 0:
                break
            time.sleep(.1)
        else:
            raise RuntimeError('Private native database timeout')
        subprocess.run(client + ['-e', 'CREATE DATABASE native_trend_qa CHARACTER SET utf8mb4'], check=True, capture_output=True)
        with (home / 'bin/install/database.sql').open('rb') as source:
            subprocess.run(client + ['native_trend_qa'], stdin=source, check=True, capture_output=True, timeout=90)
        redis = subprocess.Popen(['redis-server', '--port', '0', '--unixsocket', str(work / 'redis.sock'), '--unixsocketperm', '700',
            '--save', '', '--appendonly', 'no', '--pidfile', str(work / 'redis.pid')], stdin=subprocess.DEVNULL,
            stdout=log('redis.private.log'), stderr=subprocess.STDOUT, start_new_session=True)
        processes.append(redis)
        deadline = time.monotonic() + 10
        while not (work / 'redis.sock').exists():
            if redis.poll() is not None or time.monotonic() > deadline:
                raise RuntimeError('Private Redis timeout')
            time.sleep(.1)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        env.update(XCVM_LAB_STATE=str(state), HORUS_NATIVE_TREND_WORK=str(work), HORUS_NATIVE_TREND_APP=str(app),
                   HORUS_NATIVE_TREND_SOCKET=str(sock), HORUS_NATIVE_TREND_DATABASE='native_trend_qa', HORUS_NATIVE_TREND_HTTP_PORT=str(port))
        manifest = {'work': str(work), 'app': str(app), 'state': str(state), 'socket': str(sock), 'database': 'native_trend_qa',
                    'http_port': port, 'production_contacted': False, 'runtime_live': True}
        (work / 'runtime.private.json').write_text(json.dumps(manifest), encoding='utf-8')
        for name in ['native-trend-seed.php', 'native-trend-migrations.php', 'native-trend-groups.php', 'native-trend-lifecycle.php', 'native-trend-contracts.php']:
            run_php(name)
        env['PHP_CLI_SERVER_WORKERS'] = '4'
        http = subprocess.Popen(['php', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' + str(work / 'http-errors.private.log'),
            '-d', 'session.save_path=' + str(work / 'sessions'), '-S', '127.0.0.1:' + str(port), '-t', str(home / 'Public'), str(ROOT / 'tests/native-trend-router.php')],
            env=env, stdin=subprocess.DEVNULL, stdout=log('http.private.log'), stderr=subprocess.STDOUT, start_new_session=True)
        processes.append(http)
        for _ in range(100):
            if http.poll() is not None:
                raise RuntimeError('Private native HTTP server exited')
            try:
                with socket.create_connection(('127.0.0.1', port), .2):
                    break
            except OSError:
                time.sleep(.1)
        else:
            raise RuntimeError('Private native HTTP server timeout')
        subprocess.run(['python3', str(ROOT / 'tests/native-trend-http.py'), str(work)], env=env, check=True, timeout=180)
        subprocess.run(['python3', str(ROOT / 'tests/activation-servers-e2e.py'), str(work)], env=env, check=True, timeout=240)
        subprocess.run(['python3', str(ROOT / 'tests/reseller-integration-http.py'), str(work)], env=env, check=True, timeout=180)
        subprocess.run(['python3', str(ROOT / 'tests/trend-profile-http.py'), str(work)], env=env, check=True, timeout=240)
        browser = env.get('HORUS_NATIVE_TREND_BROWSER_COMMAND')
        if browser:
            command = json.loads(browser)
            if not isinstance(command, list) or not command or any(not isinstance(item, str) for item in command):
                raise RuntimeError('Invalid native browser command')
            subprocess.run(command + [str(work), str(work / 'browser')], cwd=ROOT, env=env, check=True, timeout=180)
        success = True
        print(json.dumps({'native_trend_passed': True, 'real_database': True, 'real_http': True, 'production_contacted': False}), flush=True)
    finally:
        for process in reversed(processes):
            try:
                os.killpg(process.pid, signal.SIGTERM)
            except ProcessLookupError:
                pass
            try:
                process.wait(timeout=15)
            except subprocess.TimeoutExpired:
                os.killpg(process.pid, signal.SIGKILL)
                process.wait(timeout=5)
        for handle in handles:
            handle.close()
        if success:
            if work.parent != pathlib.Path('/tmp') or work.is_symlink() or work.resolve() != work:
                raise RuntimeError('Unsafe disposable cleanup target')
            shutil.rmtree(work)
        else:
            print('Stopped owned services; private diagnostics retained in ' + str(work), flush=True)


if __name__ == '__main__':
    main()
