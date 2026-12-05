"""Register the fresh MAIN update worker; never copy or replace application pages."""
import json
import os
import pathlib
import pwd
import shutil
import sys


def setup(root, state='/var/lib/xcvm-independent-updates', units='/etc/systemd/system', workers='/usr/local/lib/xcvm-independent-updates'):
    root, state, units, workers = map(pathlib.Path, [root, state, units, workers])
    account = pwd.getpwnam('xcvm_lab')
    state.mkdir(mode=0o755, parents=True, exist_ok=True)
    state.chmod(0o755)
    requests = state / 'requests'
    requests.mkdir(mode=0o700, exist_ok=True)
    os.chown(requests, account.pw_uid, account.pw_gid)
    workers.mkdir(mode=0o755, parents=True, exist_ok=True)
    workers.chmod(0o755)
    for source, target in [('update_worker.py', 'worker.py'), ('update_worker.py', 'update_worker.py'), ('node_update.py', 'node_update.py'), ('platforms.py', 'platforms.py')]:
        shutil.copyfile(root / 'deployment' / source, workers / target)
        (workers / target).chmod(0o644)
    installed = json.loads((root / 'installed.json').read_text())
    (state / 'version.json').write_text(json.dumps({'version': installed['version']}))
    (state / 'version.json').chmod(0o644)
    units.mkdir(parents=True, exist_ok=True)
    (units / 'xcvm-independent-updates.service').write_text('[Unit]\nDescription=Check Horus releases and explicitly requested updates\nAfter=network-online.target\n[Service]\nType=oneshot\nExecStart=/usr/bin/python3 ' + str(workers / 'worker.py') + '\nTimeoutStartSec=900\nUMask=0022\nPrivateTmp=true\n')
    (units / 'xcvm-independent-updates.timer').write_text('[Unit]\nDescription=Process Horus update requests and periodic release checks\n[Timer]\nOnBootSec=30\nOnUnitInactiveSec=60\n[Install]\nWantedBy=timers.target\n')
    for path in units.glob('xcvm-independent-updates.*'):
        path.chmod(0o644)


if __name__ == '__main__':
    if os.geteuid() != 0:
        raise SystemExit('Run as root')
    setup(sys.argv[1])
