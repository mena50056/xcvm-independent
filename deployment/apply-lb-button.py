"""Apply the independent LB-button adapter to an existing independent MAIN only."""
import argparse
import configparser
import hashlib
import json
import os
import pathlib
import pwd
import re
import shutil
import subprocess
import tempfile
import time
import urllib.request

ROOT=(pathlib.Path('/opt/horus_xc') if pathlib.Path('/opt/horus_xc').is_dir() else pathlib.Path('/opt/xcvm-independent-lab'))
FILES=[
    # The service generator can be reused by a later fresh install. Ship its
    # complete cache dependency set first, but do not enroll new cache jobs on
    # this existing MAIN as part of an unrelated LB-button patch.
    'deployment/setup_cache_schedule.py',
    'panel/src/Domain/External/CatalogMirrorOrder.php',
    'panel/src/Core/Cache/IncrementalCatalogCache.php',
    'panel/src/Cli/CronJobs/CacheCronJob.php','panel/src/Cli/CronJobs/CacheEngineCronJob.php',
    'deployment/maintenance.php','deployment/cache_incremental.php',
    'deployment/trusted-node.py','deployment/configure.py','deployment/setup_catalog_mirror.py','deployment/fetch_release.py','deployment/install.py','deployment/migration_runtime.py','deployment/platforms.py','deployment/runtime_compat.py',
    'panel/src/Cli/Commands/IndependentLbInstall.php','panel/src/Domain/Server/ServerService.php',
    # Publish fresh-MAIN HTTP gates and ACME-compatible TLS helpers before their consumers.
    'deployment/activation_http_nginx.py','deployment/setup_activation_http.py',
    'deployment/main_ip_tls.py','deployment/finish_main.py',
    'deployment/setup.sh','deployment/repository.json','deployment/bootstrap-main-ip.sh',
    'deployment/native-agent.json','runtime/LocalCore.php',
    'panel/src/Core/Database/QueryHelper.php','panel/src/Streaming/Codec/SourceProtection.php',
    'panel/src/Domain/Stream/StreamProcess.php',
    'panel/src/Domain/Cluster/ClusterRoute.php',
    'panel/src/Cli/Commands/ServerInstallCommand.php',
]
ROOT_HELPERS = frozenset({'deployment/activation_http_nginx.py', 'deployment/setup_activation_http.py',
                          'deployment/main_ip_tls.py', 'deployment/finish_main.py'})


def patch_owner(name, account):
    """Keep the fixed privileged MAIN HTTP/TLS consumers immutable to the service user."""
    return (0, 0) if name in ROOT_HELPERS else (account.pw_uid, account.pw_gid)


def signal_unit(root, units=pathlib.Path('/etc/systemd/system')):
    """Preserve a valid existing consumer, including its newer boot recovery policy."""
    unit=units/'xcvm-independent-signals.service'
    command=f'{root}/panel/src/bin/php/bin/php -c {root}/php.ini {root}/panel/src/console.php signals'
    if unit.exists():
        current=configparser.ConfigParser(interpolation=None,strict=False)
        current.read_string(unit.read_text())
        if current.get('Service','User',fallback='')!='xcvm_lab' or current.get('Service','ExecStart',fallback='')!=command:
            raise ValueError('Unexpected existing MAIN signal service')
        return False
    unit.write_text(f'''[Unit]
Description=Horus MAIN cache signal consumer
After=network-online.target mariadb.service redis-server.service nginx.service xcvm-independent-lab.service
[Service]
User=xcvm_lab
Group=xcvm_lab
Environment=XCVM_LAB_STATE={root}/.runtime-state/main
Environment=PHP_INI_SCAN_DIR=
ExecStart={command}
Restart=always
RestartSec=3
NoNewPrivileges=true
[Install]
WantedBy=multi-user.target
''')
    unit.chmod(0o644)
    return True


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--source',type=pathlib.Path,help='Use an already downloaded, pinned source checkout')
    args=parser.parse_args()
    if os.geteuid()!=0:raise SystemExit('Run as root')
    installed=json.loads((ROOT/'installed.json').read_text())
    if installed.get('role')!='main' or installed.get('repository')!='mena50056/xcvm-independent' or not (ROOT/'runtime/LocalCore.php').is_file():
        raise SystemExit('Only an existing independent MAIN may be updated')
    os.umask(0o077)
    account=pwd.getpwnam('xcvm_lab')
    backup=pathlib.Path(tempfile.mkdtemp(prefix='xcvm-lb-button-backup-',dir='/root'))
    configuration=json.loads((args.source/'deployment/repository.json' if args.source else pathlib.Path(__file__).with_name('repository.json')).read_text())
    revision=configuration['installer_ref']
    if configuration['repository']!='mena50056/xcvm-independent' or not re.fullmatch(r'[A-Za-z0-9_.-]+',revision):
        raise ValueError('Invalid pinned installer source')
    base='https://raw.githubusercontent.com/mena50056/xcvm-independent/'+revision+'/'
    def read(name):
        if args.source:return (args.source/name).read_bytes()
        with urllib.request.urlopen(base+name,timeout=30) as response:return response.read()
    manifest=json.loads(read('deployment/lb-button-manifest.json'))
    if set(manifest)!=set(FILES):raise ValueError('Unexpected patch file manifest')
    staged={};old={}
    try:
        # Stage and validate every file before activating any entry point.
        for name in FILES:
            data=read(name)
            if hashlib.sha256(data).hexdigest()!=manifest[name]:raise ValueError('Patch checksum mismatch: '+name)
            target=ROOT/name
            stage=target.with_name(target.name+'.lb-button-new')
            stage.write_bytes(data);stage.chmod(0o600)
            staged[name]=stage
            if name.endswith('.php'):
                subprocess.run([str(ROOT/'panel/src/bin/php/bin/php'),'-c',str(ROOT/'php.ini'),'-l',str(stage)],check=True)
            if target.exists():
                saved=backup/name.replace('/','__');shutil.copy2(target,saved);old[name]=saved
            else:old[name]=None
        for name in FILES:
            stage=staged[name];os.chown(stage,*patch_owner(name,account));stage.chmod(0o644)
            stage.replace(ROOT/name)
        # MAIN must consume cache signals from the node's authenticated events.
        signal_unit(ROOT)
        subprocess.run(['systemctl','daemon-reload'],check=True)
        subprocess.run(['systemctl','enable','--now','xcvm-independent-signals'],check=True)
        subprocess.run(['systemctl','is-active','--quiet','xcvm-independent-signals'],check=True)
        with urllib.request.urlopen('http://127.0.0.1:18080/horus_xc/login',timeout=15) as response:
            if response.status!=200:raise RuntimeError('MAIN login health check failed')
        (ROOT/'lb-button.json').write_text(json.dumps({'revision':revision,'installed_at':int(time.time()),'backup':str(backup)},indent=2))
        print('Independent LB button enabled; MAIN login HTTP 200. Backup: '+str(backup))
    except Exception:
        # Restore consumers before removing a newly introduced helper.
        for name,saved in reversed(list(old.items())):
            target=ROOT/name
            if saved is None:target.unlink(missing_ok=True)
            else:shutil.copy2(saved,target)
        raise
    finally:
        for stage in staged.values():stage.unlink(missing_ok=True)


if __name__=='__main__':main()
