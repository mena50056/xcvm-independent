"""Prepare the isolated platform-owner console, without reloading a live service."""
import argparse,json,os,pathlib,pwd,re,secrets,subprocess
from setup_manager_monitor import unit as monitor_unit

def configuration(app,php,fpm,state,web,registry,snapshots,lifecycle,origin,base='/manager',python='/usr/bin/python3'):
    import urllib.parse
    for p in [app,php,fpm,state,web,registry,snapshots,lifecycle,python]:
        if not re.fullmatch(r'/[A-Za-z0-9_./-]+',p) or '..' in pathlib.PurePosixPath(p).parts:raise ValueError('ABSOLUTE_PATH_REQUIRED')
    u=urllib.parse.urlsplit(origin)
    if u.scheme!='https' or not u.hostname or u.username or u.password or u.path or u.query or u.fragment or re.search(r'[\x00-\x20]',origin):raise ValueError('HTTPS_ORIGIN_REQUIRED')
    if not re.fullmatch(r'/[a-z][a-z0-9-]{2,23}',base):raise ValueError('INVALID_MANAGER_PATH')
    config=dict(app_root=app,php=php,fpm_binary=fpm,state=state,web_state=web,registry=registry,snapshots=snapshots,lifecycle_state=lifecycle,origin=origin,base_path=base,python=python)
    pool=f'''[global]
pid=/run/horus-ui-manager/fpm.pid
error_log=/var/log/horus-ui-manager-fpm.log
daemonize=no
[horus_manager]
user=horus_manager
group=horus_manager
listen=/run/horus-ui-manager/fpm.sock
listen.owner=www-data
listen.group=www-data
listen.mode=0600
pm=ondemand
pm.max_children=3
pm.process_idle_timeout=30s
pm.max_requests=500
clear_env=yes
env[HORUS_MANAGER_STATE]={web}
env[HORUS_MANAGER_BASE]={base}
security.limit_extensions=.php
request_terminate_timeout=30s
php_admin_flag[display_errors]=off
php_admin_flag[log_errors]=on
php_admin_value[error_log]={web}/logs/php.log
php_admin_value[open_basedir]={app}:{web}:/etc/ssl/certs:/usr/share/ca-certificates
php_admin_value[session.save_path]={web}/sessions
php_admin_value[upload_tmp_dir]={web}/tmp
php_admin_value[sys_temp_dir]={web}/tmp
php_admin_value[memory_limit]=64M
php_admin_value[disable_functions]=exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,posix_kill
'''
    location=f'''location = {base} {{ return 308 {base}/; }}
location ^~ {base}/ {{
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME {app}/hosted-ui/manager/router.php;
    fastcgi_param HTTPS on;
    fastcgi_param HTTP_PROXY "";
    fastcgi_next_upstream off;
    fastcgi_read_timeout 35s;
    client_max_body_size 40k;
    fastcgi_pass unix:/run/horus-ui-manager/fpm.sock;
}}
'''
    units={
      'horus-ui-manager-fpm':f'''[Unit]
Description=Horus platform owner console
After=network.target
[Service]
Type=simple
RuntimeDirectory=horus-ui-manager
ExecStart={fpm} --nodaemonize --fpm-config /etc/horus-ui/manager-fpm.conf
Restart=on-failure
RestartSec=3
NoNewPrivileges=true
PrivateTmp=true
ProtectHome=true
[Install]
WantedBy=multi-user.target
''',
      'horus-ui-manager-worker':f'''[Unit]
Description=Horus platform panel provisioning worker
After=network-online.target
[Service]
Type=simple
ExecStart={php} {app}/hosted-ui/manager/worker.php --config {state}/config.json
Restart=on-failure
RestartSec=3
TimeoutStopSec=180
KillMode=process
UMask=0077
Nice=10
[Install]
WantedBy=multi-user.target
'''}
    units['horus-ui-manager-monitor']=monitor_unit(config)
    return {'config':config,'pool':pool,'nginx':location,'units':units}

def install(c,receipt,username):
    if os.geteuid()!=0:raise ValueError('ROOT_REQUIRED')
    cfg=c['config'];app=pathlib.Path(cfg['app_root']);paths={pathlib.Path('/etc/horus-ui/manager-fpm.conf'):c['pool'],pathlib.Path('/etc/nginx/horus-ui-manager.conf'):c['nginx']}
    for key in ['php','fpm_binary','python']:cfg[key]=str(pathlib.Path(cfg[key]).resolve(strict=True))
    for n,v in c['units'].items():paths[pathlib.Path('/etc/systemd/system')/(n+'.service')]=v
    for p,body in paths.items():
        if p.is_symlink() or (p.exists() and p.read_text()!=body):raise ValueError('PRESERVE_EXISTING_MANAGER_CONFIGURATION')
    if pathlib.Path(cfg['state'],'config.json').exists():raise ValueError('MANAGER_ALREADY_CONFIGURED')
    for name in ['hosted-ui/manager/router.php','hosted-ui/manager/monitor-worker.php','hosted-ui/manager/monitor-probe.php','deployment/setup_manager_monitor.py','deployment/manager_pool.py','deployment/manage_manager.php']:
        if not (app/name).is_file():raise ValueError('DEPLOY_VERIFIED_MANAGER_SOURCE_FIRST')
    try:owner=pwd.getpwnam('horus_manager')
    except KeyError:
        subprocess.run(['useradd','--system','--home-dir',cfg['web_state'],'--no-create-home','--shell','/usr/sbin/nologin','horus_manager'],check=True);owner=pwd.getpwnam('horus_manager')
    if owner.pw_uid==0 or owner.pw_dir!=cfg['web_state'] or owner.pw_shell not in ['/usr/sbin/nologin','/sbin/nologin']:raise ValueError('PRESERVE_EXISTING_SYSTEM_ACCOUNT')
    for name in [cfg['state'],cfg['web_state']]:
        p=pathlib.Path(name);p.mkdir(mode=0o700,parents=True,exist_ok=True)
        if p.is_symlink() or p.stat().st_mode&0o077 or (name==cfg['state'] and p.stat().st_uid!=0):raise ValueError('PRIVATE_STATE_REQUIRED')
    web=pathlib.Path(cfg['web_state']);os.chown(web,owner.pw_uid,owner.pw_gid)
    for name in ['sessions','tmp','logs']:
        p=web/name;p.mkdir(mode=0o700,exist_ok=True);os.chown(p,owner.pw_uid,owner.pw_gid)
    result=subprocess.run([cfg['php'],str(app/'deployment/manage_manager.php'),'--state',cfg['state'],'--web-state',cfg['web_state'],'--username',username,'--receipt',receipt],check=True,capture_output=True,text=True)
    public=json.loads(result.stdout)['worker_public'];cfg['request_key']=secrets.token_hex(32)
    for p,data,uid,gid in [(pathlib.Path(cfg['state'])/'config.json',cfg,0,0),(web/'control.json',{'origin':cfg['origin'],'base_path':cfg['base_path'],'request_key':cfg['request_key'],'worker_public':public},owner.pw_uid,owner.pw_gid)]:
        p.write_text(json.dumps(data));p.chmod(0o600);os.chown(p,uid,gid)
    for p,body in paths.items():p.parent.mkdir(parents=True,exist_ok=True);p.write_text(body);p.chmod(0o644)
    subprocess.run([cfg['fpm_binary'],'-t','--fpm-config','/etc/horus-ui/manager-fpm.conf'],check=True,capture_output=True)
    print(json.dumps({'configured':True,'nginx_fragment':'/etc/nginx/horus-ui-manager.conf','receipt':receipt,'services_restarted':False,'next':'Include the manager fragment in the verified TLS vhost, nginx -t, then enable the owner FPM, worker and monitor units.'}))

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--app-root',default='/opt/horus-ui/full-app');p.add_argument('--php',required=True);p.add_argument('--fpm',required=True);p.add_argument('--state',default='/var/lib/horus-ui/manager');p.add_argument('--web-state',default='/var/lib/horus-ui/manager-web');p.add_argument('--registry',default='/var/lib/horus-ui/registry');p.add_argument('--snapshots',default='/var/lib/horus-ui/panels');p.add_argument('--lifecycle-state',default='/var/lib/horus-ui/lifecycle');p.add_argument('--origin',required=True);p.add_argument('--base',default='/manager');p.add_argument('--receipt');p.add_argument('--username',default='owner');p.add_argument('--plan',action='store_true');a=p.parse_args();c=configuration(a.app_root,a.php,a.fpm,a.state,a.web_state,a.registry,a.snapshots,a.lifecycle_state,a.origin,a.base)
    if a.plan:print(json.dumps(c,indent=2))
    elif not a.receipt:p.error('--receipt is required')
    else:install(c,a.receipt,a.username)
