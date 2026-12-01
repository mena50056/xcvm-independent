"""Dedicated loopback application backplane; never changes IPTV service units."""
import argparse,ipaddress,json,os,pathlib,pwd,re,subprocess
def configuration(root,state,php,peer,user,port=19081,workers=16):
    for value in [root,state,php]:
        if not re.fullmatch(r'/[A-Za-z0-9_./-]+',str(value)) or str(value)=='/' or '..' in pathlib.PurePosixPath(value).parts:raise ValueError('Use absolute normalized deployment paths')
    peer=str(ipaddress.ip_address(peer))
    if not re.fullmatch(r'[a-z_][a-z0-9_-]{0,31}',user) or not 1024<=int(port)<=65535 or not 1<=int(workers)<=64:raise ValueError('Invalid service identity/capacity')
    unit=f'''[Unit]
Description=Horus private MAIN data and operations
After=network.target
[Service]
User={user}
Group={user}
WorkingDirectory={root}
Environment=PHP_INI_SCAN_DIR=
Environment=PHPRC={root}/php.ini
ExecStart={root}/runtime/bin/horus-management --state {state} --root {root} --php {php} --listen 127.0.0.1:{port} --max-workers {workers}
Restart=on-failure
RestartSec=2
TimeoutStopSec=330
# MAIN console jobs and media producers are supervised independently.
# Do not kill those detached MAIN children when stopping management access.
KillMode=process
NoNewPrivileges=true
[Install]
WantedBy=multi-user.target
'''
    nginx=f'''location = /horus-connect/v2/runtime {{
    allow {peer};
    deny all;
    proxy_pass http://127.0.0.1:{port};
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header X-Horus-Transport-Peer $remote_addr;
    proxy_buffering off;
    proxy_request_buffering off;
    proxy_next_upstream off;
    proxy_read_timeout 305s;
    proxy_send_timeout 305s;
}}
'''
    return {'service_unit':unit,'nginx_location':nginx,'root':root,'state':state,'php':php,'peer':peer,'user':user}
def install(config,unit_file,nginx_file):
    if os.geteuid()!=0:raise ValueError('Root required for service configuration')
    root=pathlib.Path(config['root']);state=pathlib.Path(config['state']);owner=pwd.getpwnam(config['user'])
    for name in ['runtime/bin/horus-management','runtime/ui-main/worker.php','runtime/ui-shared/Services.php','php.ini']:
        if not (root/name).is_file() or (root/name).is_symlink():raise ValueError('Deploy verified MAIN runtime files first')
    if not pathlib.Path(config['php']).is_file() or not (state/'master.key').is_file() or state.stat().st_uid!=owner.pw_uid:raise ValueError('Existing MAIN runtime owner/profile required')
    files=[(pathlib.Path(unit_file),config['service_unit']),(pathlib.Path(nginx_file),config['nginx_location'])]
    for file,content in files:
        if not file.is_absolute() or file.is_symlink():raise ValueError('Use absolute regular configuration paths')
        if file.exists() and file.read_text()!=content:raise ValueError('Existing config differs; preserve and review '+str(file))
    for file,content in files:file.parent.mkdir(parents=True,exist_ok=True);file.write_text(content);file.chmod(0o644)
    print('Management configuration written. Include the exact location in the TLS vhost, validate nginx, then enable only horus-main-management. IPTV services were not restarted.')
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--root',default='/opt/horus_xc');p.add_argument('--state',default='/opt/horus_xc/.runtime-state/main');p.add_argument('--php',default='/opt/horus_xc/panel/src/bin/php/bin/php');p.add_argument('--peer',required=True);p.add_argument('--user',default='xcvm_lab');p.add_argument('--port',type=int,default=19081);p.add_argument('--max-workers',type=int,default=16);p.add_argument('--unit-file',default='/etc/systemd/system/horus-main-management.service');p.add_argument('--nginx-file',default='/etc/nginx/horus-management.conf');p.add_argument('--plan',action='store_true');a=p.parse_args();c=configuration(a.root,a.state,a.php,a.peer,a.user,a.port,a.max_workers)
    if a.plan:print(json.dumps(c,indent=2))
    else:install(c,a.unit_file,a.nginx_file)
