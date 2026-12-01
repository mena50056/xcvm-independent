"""Add the read-only monitor to an existing owner deployment; never restart a service."""
import argparse,ipaddress,json,os,pathlib,re,urllib.parse

def unit(config,peer=None):
    for key in ['app_root','php','state','registry']:
        value=config[key]
        if not re.fullmatch(r'/[A-Za-z0-9_./-]+',value) or '..' in pathlib.PurePosixPath(value).parts:raise ValueError('PRIVATE_ABSOLUTE_PATH_REQUIRED')
    suffix=''
    if peer is not None:suffix=' --peer '+str(ipaddress.ip_address(peer))
    return f'''[Unit]
Description=Horus owner operations monitor
After=network-online.target horus-ui-manager-worker.service
Wants=network-online.target
[Service]
Type=simple
ExecStart={config['php']} -d memory_limit=192M {config['app_root']}/hosted-ui/manager/monitor-worker.php --config {config['state']}/config.json{suffix}
Restart=on-failure
RestartSec=5
KillMode=control-group
TimeoutStopSec=20
UMask=0077
Nice=10
NoNewPrivileges=true
PrivateTmp=true
ProtectHome=true
ProtectSystem=strict
ReadWritePaths={config['state']} {config['registry']}
MemoryMax=384M
[Install]
WantedBy=multi-user.target
'''

def install(config_path,peer=None,plan=False):
    path=pathlib.Path(config_path);stat=path.lstat()
    if path.is_symlink() or not path.is_file() or stat.st_uid!=0 or stat.st_mode&0o077:raise ValueError('ROOT_PRIVATE_CONFIGURATION_REQUIRED')
    config=json.loads(path.read_text());body=unit(config,peer);target=pathlib.Path('/etc/systemd/system/horus-ui-manager-monitor.service')
    if plan:print(json.dumps({'unit':body,'target':str(target),'services_restarted':False}));return
    if os.geteuid()!=0:raise ValueError('ROOT_REQUIRED')
    if target.is_symlink() or target.exists() and target.read_text()!=body:raise ValueError('PRESERVE_EXISTING_MONITOR_UNIT')
    for name in ['monitor-worker.php','monitor-probe.php','MonitorStore.php','MonitorProbe.php']:
        if not pathlib.Path(config['app_root'],'hosted-ui/manager',name).is_file():raise ValueError('DEPLOY_VERIFIED_MONITOR_SOURCE_FIRST')
    target.write_text(body);target.chmod(0o644)
    print(json.dumps({'installed':True,'services_restarted':False,'next':'Reload systemd and enable/start only horus-ui-manager-monitor after isolated acceptance.'}))

if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--config',required=True);parser.add_argument('--peer');parser.add_argument('--plan',action='store_true');args=parser.parse_args();install(args.config,args.peer,args.plan)
