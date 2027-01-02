"""Install the fixed MAIN HTTP activation map watcher. It never processes codes."""
import argparse
import json
import os
import pathlib
import re
import subprocess
from activation_http_nginx import ActivationHttpNginx, atomic

UNIT = 'horus-activation-http'


def unit_files(root, unit_directory='/etc/systemd/system'):
    root = pathlib.Path(root)
    for parent in [root,root/'deployment']:
        if parent.is_symlink() or parent.stat().st_uid!=0 or parent.stat().st_mode&0o022:raise ValueError('TRUSTED_HTTP_SETUP_SOURCE_REQUIRED')
    if not root.is_absolute() or not re.fullmatch(r'/[A-Za-z0-9_./-]+',str(root)) or '..' in root.parts: raise ValueError('INVALID_ROOT')
    registry = root / 'panel/src/config/horus_activation/registry.json'
    return {
        pathlib.Path(unit_directory)/(UNIT+'.service'):'''[Unit]
Description=Reconcile exact MAIN HTTP activation routes
After=nginx.service
[Service]
Type=oneshot
ExecStart=/usr/bin/python3 ROOT/deployment/setup_activation_http.py --root ROOT --sync
UMask=0077
Nice=15
CPUQuota=10%
MemoryMax=128M
TimeoutStartSec=30
PrivateTmp=true
NoNewPrivileges=true
'''.replace('ROOT',str(root)),
        pathlib.Path(unit_directory)/(UNIT+'.path'):'''[Unit]
Description=Watch MAIN activation route configuration
After=nginx.service
[Path]
PathChanged=REGISTRY
Unit=horus-activation-http.service
[Install]
WantedBy=multi-user.target
'''.replace('REGISTRY',str(registry))}


def setup(root, nginx_directory='/etc/nginx', unit_directory='/etc/systemd/system', runner=None):
    if os.geteuid()!=0: raise ValueError('ROOT_REQUIRED')
    root = pathlib.Path(root)
    for name in ['activation_http_nginx.py','setup_activation_http.py']:
        p=root/'deployment'/name
        if not p.is_file() or p.is_symlink() or p.stat().st_uid!=0 or p.stat().st_mode&0o022:raise ValueError('TRUSTED_HTTP_SETUP_SOURCE_REQUIRED')
    run = runner or (lambda argv:subprocess.run(argv,check=True,capture_output=True,timeout=25))
    output = ActivationHttpNginx(root,nginx_directory,run).apply()
    for path,body in unit_files(root,unit_directory).items():atomic(path,body.encode())
    for argv in [['systemctl','daemon-reload'],['systemctl','enable','--now',UNIT+'.path'],['systemctl','start',UNIT+'.service']]:
        r=run(argv)
        if getattr(r,'returncode',0):raise ValueError('HTTP_WATCHER_SETUP_FAILED')
    return output


def main():
    parser=argparse.ArgumentParser();parser.add_argument('--root',type=pathlib.Path,required=True);parser.add_argument('--sync',action='store_true');args=parser.parse_args()
    if os.geteuid()!=0:raise SystemExit('ROOT_REQUIRED')
    result=ActivationHttpNginx(args.root).apply() if args.sync else setup(args.root)
    print(json.dumps({'ok':True,**result}))


if __name__=='__main__':main()
