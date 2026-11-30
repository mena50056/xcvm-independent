"""Live nginx executable upgrade with systemd PID handoff and draining old workers."""
import argparse
import datetime
import fcntl
import hashlib
import os
import pathlib
import re
import shlex
import shutil
import signal
import subprocess
import time

from proxy_agent import atomic
from proxy_nginx import binary


def command(args, **kwargs):
    return subprocess.check_output([str(a) for a in args], timeout=20, stderr=subprocess.PIPE, **kwargs).decode().strip()


def upgrade(root, unit='horus-proxy-nginx.service', legacy='/usr/sbin/nginx'):
    root, legacy = pathlib.Path(root), pathlib.Path(legacy).resolve(strict=True)
    if not root.is_absolute() or '..' in root.parts or not re.fullmatch(r'/[A-Za-z0-9_./-]+', str(root)) or not re.fullmatch(r'[A-Za-z0-9_.@-]+\.service', unit):
        raise ValueError('INVALID_UPGRADE_TARGET')
    managed = pathlib.Path(binary(root))
    if managed == legacy or not managed.is_file():
        raise ValueError('STAGE_MANAGED_NGINX_FIRST')
    config = root / 'nginx.conf'
    pidfile = root / 'run/nginx.pid'
    old = int(pidfile.read_text())
    if command(['systemctl', 'show', unit, '-p', 'MainPID', '--value']) != str(old):
        raise ValueError('SERVICE_PID_MISMATCH')
    digest = lambda path: hashlib.sha256(pathlib.Path(path).read_bytes()).hexdigest()
    if digest(legacy) != digest(f'/proc/{old}/exe'):
        raise ValueError('LEGACY_EXECUTABLE_MISMATCH')
    command([managed, '-t', '-c', config])
    backup = root / ('nginx-upgrade-' + datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d-%H%M%S-%f'))
    backup.mkdir(mode=0o700)
    shutil.copy2(legacy, backup / 'nginx')
    dropin = pathlib.Path('/etc/systemd/system') / (unit + '.d/20-horus-managed-nginx.conf')
    previous = dropin.read_bytes() if dropin.exists() else None
    if previous is not None:
        (backup / 'dropin.conf').write_bytes(previous)
    text = '[Service]\nNotifyAccess=all\nExecStartPre=\nExecStartPre=' + str(managed) + ' -t -c ' + str(config) + '\nExecStart=\nExecStart=' + str(managed) + ' -c ' + str(config) + '\nExecReload=\nExecReload=' + str(managed) + ' -t -c ' + str(config) + '\nExecReload=/bin/kill -HUP $MAINPID\n'
    new = None
    handed_over = False
    with open(root / 'apply.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        try:
            atomic(dropin, text, 0o644)
            command(['systemctl', 'daemon-reload'])
            # The old master re-execs its original argv[0]. A brief wrapper
            # selects the managed executable and gives future upgrades its path.
            atomic(legacy, '#!/bin/sh\nexec ' + shlex.quote(str(managed)) + ' "$@"\n', 0o755)
            os.kill(old, signal.SIGUSR2)
            for _ in range(100):
                if pidfile.exists() and int(pidfile.read_text()) != old:
                    new = int(pidfile.read_text())
                    if pathlib.Path(f'/proc/{new}/exe').resolve() == managed.resolve():
                        break
                time.sleep(.1)
            else:
                raise RuntimeError('NEW_MASTER_NOT_CONFIRMED')
            if pathlib.Path(f'/proc/{new}/cgroup').read_text() != pathlib.Path(f'/proc/{old}/cgroup').read_text():
                raise RuntimeError('NEW_MASTER_LEFT_SERVICE')
            command(['systemd-notify', '--pid=' + str(new), '--ready'], env=dict(os.environ, NOTIFY_SOCKET='/run/systemd/notify'))
            for _ in range(50):
                if command(['systemctl', 'show', unit, '-p', 'MainPID', '--value']) == str(new):
                    break
                time.sleep(.1)
            else:
                raise RuntimeError('SERVICE_PID_HANDOFF_FAILED')
            handed_over = True
            os.kill(old, signal.SIGQUIT)
            if command(['systemctl', 'is-active', unit]) != 'active':
                raise RuntimeError('SERVICE_NOT_ACTIVE')
        except Exception:
            if new and not handed_over:
                try:
                    os.kill(new, signal.SIGQUIT)
                except ProcessLookupError:
                    pass
            if not handed_over:
                if previous is None:
                    dropin.unlink(missing_ok=True)
                else:
                    atomic(dropin, previous.decode(), 0o644)
                command(['systemctl', 'daemon-reload'])
            raise
        finally:
            temporary = legacy.with_name('.nginx.horus-restore')
            shutil.copy2(backup / 'nginx', temporary)
            os.replace(temporary, legacy)
    return {'backup': str(backup), 'old_master': old, 'new_master': new, 'systemd_pid_handoff': True, 'old_workers_draining': True, 'distro_binary_preserved': digest(legacy) == digest(backup / 'nginx')}


if __name__ == '__main__':
    import json
    parser = argparse.ArgumentParser()
    parser.add_argument('--root', default='/opt/horus_proxy')
    parser.add_argument('--unit', default='horus-proxy-nginx.service')
    parser.add_argument('--legacy-binary', default='/usr/sbin/nginx')
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise SystemExit('Run as root')
    print(json.dumps(upgrade(args.root, args.unit, args.legacy_binary)))
