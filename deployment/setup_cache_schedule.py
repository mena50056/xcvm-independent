"""Generate durable, separate MAIN cache schedules without starting any service.

Fresh installs call write_units(); an existing MAIN can install the same reviewed
files explicitly. Code-only updates preserve these units and never run this
generator implicitly. The PHP engine owns its resumable incremental checkpoints.
"""
import argparse
import json
import os
import pathlib
import re
import tempfile


LIGHT_SERVICE = 'xcvm-independent-maintenance.service'
LIGHT_TIMER = 'xcvm-independent-maintenance.timer'
ENGINE_SERVICE = 'xcvm-independent-cache-engine.service'
ENGINE_TIMER = 'xcvm-independent-cache-engine.timer'


def _root(value):
    root = pathlib.PurePosixPath(value)
    if not root.is_absolute() or '..' in root.parts or not re.fullmatch(r'/[A-Za-z0-9_./-]+', str(root)):
        raise ValueError('A fixed absolute installation path is required')
    return root


def _integer(value, low, high, label):
    if isinstance(value, bool) or not isinstance(value, int) or not low <= value <= high:
        raise ValueError('Invalid ' + label)
    return value


def files(root, unit_directory, *, interval_seconds=900, workers=1, max_seconds=240):
    """Reviewable deterministic file plan. No filesystem or systemd mutation."""
    root = _root(root)
    interval_seconds = _integer(interval_seconds, 60, 86400, 'cache interval')
    workers = _integer(workers, 1, 2, 'cache worker count')
    max_seconds = _integer(max_seconds, 10, 240, 'cache time budget')
    directory = pathlib.Path(unit_directory)
    source = root / 'panel/src'
    php = f'{source}/bin/php/bin/php -c {root}/php.ini'
    environment = f'''Environment=XCVM_LAB_STATE={root}/.runtime-state/main
Environment=PHPRC={root}/php.ini
Environment=PHP_INI_SCAN_DIR=
'''
    return {
        pathlib.Path(str(root / 'deployment/maintenance.sh')): (f'''#!/bin/sh
set -eu
export XCVM_LAB_STATE={root}/.runtime-state/main PHPRC={root}/php.ini PHP_INI_SCAN_DIR=
{php} {root}/deployment/maintenance.php
date +%s > {source}/config/signals.last
''', 0o755),
        directory / LIGHT_SERVICE: (f'''[Unit]
Description=Horus lightweight cache maintenance
After=mariadb.service redis-server.service
ConditionPathExists={root}/deployment/maintenance.php
[Service]
Type=oneshot
User=xcvm_lab
Group=xcvm_lab
{environment}ExecStart=/bin/sh {root}/deployment/maintenance.sh
Restart=no
TimeoutStartSec=120
TimeoutStopSec=30
Nice=10
IOWeight=10
CPUQuota=20%
NoNewPrivileges=true
UMask=0077
''', 0o644),
        directory / LIGHT_TIMER: ('''[Unit]
Description=Horus lightweight cache schedule
[Timer]
OnBootSec=15s
OnUnitInactiveSec=60s
AccuracySec=1s
Unit=xcvm-independent-maintenance.service
[Install]
WantedBy=timers.target
''', 0o644),
        directory / ENGINE_SERVICE: (f'''[Unit]
Description=Horus incremental library cache maintenance
After=mariadb.service redis-server.service
ConditionPathExists={root}/deployment/cache_incremental.php
[Service]
Type=oneshot
User=xcvm_lab
Group=xcvm_lab
{environment}Environment=HORUS_CACHE_WORKERS={workers}
Environment=HORUS_CACHE_MAX_SECONDS={max_seconds}
ExecStart={php} {root}/deployment/cache_incremental.php
Restart=no
TimeoutStartSec={max_seconds + 60}
TimeoutStopSec=60
KillMode=control-group
Nice=10
IOWeight=10
CPUQuota=40%
NoNewPrivileges=true
UMask=0077
''', 0o644),
        directory / ENGINE_TIMER: (f'''[Unit]
Description=Horus incremental library cache schedule
[Timer]
OnBootSec=2min
OnUnitInactiveSec={interval_seconds}s
AccuracySec=1s
Unit=xcvm-independent-cache-engine.service
[Install]
WantedBy=timers.target
''', 0o644),
    }


def _write(path, text, mode):
    path = pathlib.Path(path)
    if path.is_symlink():
        raise ValueError('Refusing a cache schedule symlink')
    content = text.encode('utf-8')
    if path.is_file() and path.read_bytes() == content and path.stat().st_mode & 0o777 == mode:
        return
    path.parent.mkdir(parents=True, exist_ok=True)
    descriptor, temporary = tempfile.mkstemp(prefix='.' + path.name + '-', dir=path.parent)
    try:
        with os.fdopen(descriptor, 'wb') as output:
            output.write(content)
            output.flush()
            os.fsync(output.fileno())
        os.chmod(temporary, mode)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def write_units(root, unit_directory, **options):
    """Write only the five owned files; caller controls daemon-reload/enrollment."""
    planned = files(root, unit_directory, **options)
    for path, (text, mode) in planned.items():
        _write(path, text, mode)
    return tuple(planned)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('root')
    parser.add_argument('--units-dir', default='/etc/systemd/system')
    parser.add_argument('--interval-seconds', type=int, default=900)
    parser.add_argument('--workers', type=int, default=1)
    parser.add_argument('--max-seconds', type=int, default=240)
    parser.add_argument('--plan', action='store_true')
    args = parser.parse_args(argv)
    options = {'interval_seconds': args.interval_seconds, 'workers': args.workers, 'max_seconds': args.max_seconds}
    planned = files(args.root, args.units_dir, **options)
    if not args.plan:
        write_units(args.root, args.units_dir, **options)
    print(json.dumps({'written': not args.plan, 'files': [str(p) for p in planned],
                      'interval_seconds_after_completion': args.interval_seconds,
                      'workers': args.workers, 'time_budget_seconds': args.max_seconds,
                      'services_started_or_restarted': False}))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
