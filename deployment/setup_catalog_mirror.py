"""MAIN-only bounded catalog discovery/import worker. Never starts media producers."""
import pathlib
import re


def write_units(root, directory):
    root = pathlib.PurePosixPath(root)
    if not root.is_absolute() or '..' in root.parts or not re.fullmatch(r'/[A-Za-z0-9_./-]+', str(root)):
        raise ValueError('A fixed absolute installation path is required')
    directory = pathlib.Path(directory)
    directory.mkdir(parents=True, exist_ok=True)
    service = directory / 'xcvm-catalog-mirror.service'
    timer = directory / 'xcvm-catalog-mirror.timer'
    service.write_text(f'''[Unit]
Description=Synchronize external content catalogs
After=network-online.target mariadb.service redis-server.service
ConditionPathExists={root}/runtime/catalog-mirror.php
[Service]
Type=oneshot
User=xcvm_lab
Environment=XCVM_LAB_STATE={root}/.runtime-state/main
Environment=PHP_INI_SCAN_DIR=
ExecStart={root}/panel/src/bin/php/bin/php -c {root}/php.ini {root}/runtime/catalog-mirror.php
TimeoutStartSec=180
Nice=10
IOWeight=10
CPUQuota=50%
NoNewPrivileges=true
PrivateTmp=true
UMask=0077
''', encoding='utf-8')
    timer.write_text('''[Unit]
Description=Process automatic catalog synchronization
[Timer]
OnBootSec=30s
OnUnitInactiveSec=5s
AccuracySec=1s
[Install]
WantedBy=timers.target
''', encoding='utf-8')
    for path in (service, timer):
        path.chmod(0o644)
    return service, timer


if __name__ == '__main__':
    import argparse
    parser = argparse.ArgumentParser()
    parser.add_argument('root')
    parser.add_argument('--units-dir', default='/etc/systemd/system')
    args = parser.parse_args()
    write_units(args.root, args.units_dir)
