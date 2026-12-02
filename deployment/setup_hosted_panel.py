"""Render/install one isolated PHP-FPM panel. Does not touch MAIN, AI or certificates."""
import argparse,json,os,pathlib,pwd,re,subprocess,shutil


def configuration(panel,app,state_root,php_version='8.3',fpm_binary=None):
    if not re.fullmatch(r'[A-Z][A-Z0-9_]{0,23}',panel):raise ValueError('Use an uppercase panel ID such as SER1')
    if not re.fullmatch(r'8\.[3-9]',php_version):raise ValueError('A supported PHP version is required')
    for path in [app,state_root]:
        if str(path)=='/' or not str(path).startswith('/') or not re.fullmatch(r'[A-Za-z0-9_./-]+',str(path)):raise ValueError('Use absolute application/state paths without config metacharacters')
    fpm_binary=fpm_binary or '/usr/sbin/php-fpm'+php_version
    if not re.fullmatch(r'/[A-Za-z0-9_./-]+',fpm_binary):raise ValueError('Invalid FPM executable path')
    user='horusui_'+panel.lower();state=pathlib.Path(state_root)/panel;socket='/run/horus-ui/'+panel+'.sock'
    pool=f'''[{user}]
user = {user}
group = {user}
listen = {socket}
listen.owner = www-data
listen.group = www-data
listen.mode = 0600
pm = ondemand
pm.max_children = 3
pm.process_idle_timeout = 30s
pm.max_requests = 500
clear_env = yes
env[HORUS_UI_STATE] = {state}
env[HORUS_UI_BASE_PATH] = /{panel}
request_terminate_timeout = 125s
security.limit_extensions = .php
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[open_basedir] = {app}:{state}:/etc/ssl/certs:/usr/share/ca-certificates
php_admin_value[upload_tmp_dir] = {state}/tmp
php_admin_value[sys_temp_dir] = {state}/tmp
php_admin_value[session.save_path] = {state}/sessions
php_admin_value[error_log] = {state}/logs/php.log
'''
    location=f'''location = /{panel} {{ return 308 /{panel}/; }}
location ^~ /{panel}/ {{
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME {app}/hosted-ui/server/router.php;
    fastcgi_param HTTPS on;
    fastcgi_param HTTP_PROXY "";
    fastcgi_read_timeout 125s;
    client_max_body_size 1m;
    client_body_buffer_size 1m;
    fastcgi_pass unix:{socket};
}}
'''
    master='[global]\npid = /run/horus-ui/fpm.pid\nerror_log = /var/log/horus-ui-fpm.log\ndaemonize = no\ninclude = /etc/horus-ui/fpm/pools/*.conf\n'
    unit=f'''[Unit]
Description=Horus independent graphical panel workers
After=network.target
[Service]
Type=simple
RuntimeDirectory=horus-ui
RuntimeDirectoryMode=0755
ExecStart={fpm_binary} --nodaemonize --fpm-config /etc/horus-ui/fpm.conf
ExecReload=/bin/kill -USR2 $MAINPID
Restart=on-failure
RestartSec=2
Nice=5
NoNewPrivileges=true
PrivateTmp=true
ProtectHome=true
[Install]
WantedBy=multi-user.target
'''
    return {'user':user,'state':str(state),'pool':pool,'nginx_location':location,'php_version':php_version,'fpm_master':master,'service_unit':unit,'fpm_binary':fpm_binary}


def install(config,app,panel,nginx_fragments):
    if os.geteuid()!=0:raise ValueError('Root is required to install an isolated pool')
    if not pathlib.Path(app,config.get('router','hosted-ui/server/router.php')).is_file():raise ValueError('Deploy the verified UI source before creating a pool')
    state=pathlib.Path(config['state']);parent=state.parent;parent.mkdir(mode=0o711,parents=True,exist_ok=True)
    if parent.is_symlink() or parent.stat().st_mode&0o022:raise ValueError('Use a protected panel-state container')
    try:user=pwd.getpwnam(config['user'])
    except KeyError:
        subprocess.run(['useradd','--system','--home-dir',str(state),'--no-create-home','--shell','/usr/sbin/nologin',config['user']],check=True);user=pwd.getpwnam(config['user'])
    state.mkdir(mode=0o700,exist_ok=True);os.chown(state,user.pw_uid,user.pw_gid);state.chmod(0o700)
    for name in ['sessions','tmp','logs']:
        path=state/name;path.mkdir(mode=0o700,exist_ok=True);os.chown(path,user.pw_uid,user.pw_gid);path.chmod(0o700)
    if not pathlib.Path(config['fpm_binary']).is_file():raise ValueError('Install the selected PHP-FPM runtime first')
    pool=pathlib.Path('/etc/horus-ui/fpm/pools',panel+'.conf');pool.parent.mkdir(parents=True,exist_ok=True)
    fragments=pathlib.Path(nginx_fragments);fragments.mkdir(parents=True,exist_ok=True)
    files=[(pool,config['pool']),(fragments/(panel+'.conf'),config['nginx_location']),(pathlib.Path('/etc/horus-ui/fpm.conf'),config['fpm_master']),(pathlib.Path('/etc/systemd/system/horus-ui-fpm.service'),config['service_unit'])]
    for path,content in files:
        if path.exists() and path.read_text()!=content:raise ValueError('Existing config differs; review the change before replacing '+str(path))
        path.write_text(content);path.chmod(0o644)
    subprocess.run([config['fpm_binary'],'-t','--fpm-config','/etc/horus-ui/fpm.conf'],check=True)
    # The operator includes the fragment in the correct TLS vhost and validates nginx.
    # Do not reload shared nginx or any AI/MAIN service automatically.
    print(json.dumps({'panel':panel,'pool_written':str(pool),'nginx_fragment':str(fragments/(panel+'.conf')),'state':str(state),'reload_required':'Only the dedicated UI FPM service after checking its config'}))


if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--panel',required=True);p.add_argument('--app-root',default='/opt/horus-ui/app');p.add_argument('--state-root',default='/var/lib/horus-ui/panels');p.add_argument('--php-version',default='8.3');p.add_argument('--fpm-binary');p.add_argument('--nginx-fragments',default='/etc/nginx/horus-ui-panels');p.add_argument('--plan',action='store_true');a=p.parse_args();c=configuration(a.panel,a.app_root,a.state_root,a.php_version,a.fpm_binary)
    if a.plan:print(json.dumps(c,indent=2))
    else:install(c,a.app_root,a.panel,a.nginx_fragments)
