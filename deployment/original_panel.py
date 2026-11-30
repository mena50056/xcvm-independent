"""Original Horus panel relay configuration; keeps native MAIN authentication and pages."""
import argparse,datetime,ipaddress,json,os,pathlib,re,shutil,tempfile,urllib.parse


def configuration(panel,app,main,secret,ca='/etc/ssl/certs/ca-certificates.crt'):
    if not re.fullmatch(r'[A-Z][A-Z0-9_]{0,23}',panel):raise ValueError('Invalid panel ID')
    if not re.fullmatch(r'[a-f0-9]{64}',secret):raise ValueError('Use a random 32-byte relay key')
    for value in [app,ca]:
        if not re.fullmatch(r'/[A-Za-z0-9_./-]+',str(value)) or str(value)=='/':raise ValueError('Invalid private application/CA path')
    url=urllib.parse.urlsplit(main)
    if url.scheme!='https' or not url.hostname or url.username or url.password or url.query or url.fragment or url.path not in ['', '/'] or not re.fullmatch(r'[A-Za-z0-9.-]+',url.hostname):raise ValueError('Use an HTTPS MAIN origin')
    try:port=url.port or 443
    except ValueError:raise ValueError('Invalid MAIN port')
    if not 1<=port<=65535:raise ValueError('Invalid MAIN port')
    main=main.rstrip('/');base='/'+panel;internal='/__horus_original_'+panel
    return f'''# Original Horus pages; root-only file because it contains the relay key.
location = {base} {{return 308 {base}/;}}
location = {internal} {{
    internal;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME {app}/hosted-ui/server/OriginalAccess.php;
    fastcgi_param HORUS_ORIGINAL_ACCESS 1;
    fastcgi_param HTTPS on;
    fastcgi_param HTTP_PROXY "";
    fastcgi_param CONTENT_LENGTH "";
    fastcgi_pass_request_body off;
    fastcgi_pass unix:/run/horus-ui/{panel}.sock;
}}
location ^~ {base}/ {{
    auth_request {internal};
    client_max_body_size 128m;
    proxy_pass {main}/horus_xc/;
    proxy_ssl_server_name on;
    proxy_ssl_name {url.hostname};
    proxy_ssl_verify on;
    proxy_ssl_trusted_certificate {ca};
    proxy_ssl_verify_depth 5;
    proxy_http_version 1.1;
    proxy_set_header Connection "";
    proxy_set_header Host $http_host;
    proxy_set_header X-Horus-Original-Key {secret};
    proxy_set_header X-Horus-Original-Viewer $remote_addr;
    proxy_set_header X-Horus-Original-Host $http_host;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header Accept-Encoding "";
    proxy_connect_timeout 5s;
    proxy_read_timeout 180s;
    proxy_send_timeout 180s;
    proxy_next_upstream off;
    proxy_redirect {main}/horus_xc/ {base}/;
    proxy_redirect /horus_xc/ {base}/;
    proxy_cookie_path ~^/.*$ "{base}/; Secure; SameSite=Strict";
    sub_filter_once off;
    sub_filter_types application/javascript text/css application/json;
    sub_filter '/horus_xc/' '{base}/';
    sub_filter '"/horus_xc"' '"{base}"';
}}
'''


def private_write(target,data):
    target=pathlib.Path(target)
    if not target.is_absolute() or target.is_symlink() or not target.parent.is_dir():raise ValueError('Use a regular file in an existing absolute directory')
    if target.exists():
        stamp=datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%S%fZ')
        backup=target.with_name(target.name+'.before-original-'+stamp)
        shutil.copy2(target,backup);backup.chmod(0o600)
    owner=target.stat() if target.exists() else target.parent.stat()
    with tempfile.NamedTemporaryFile(dir=target.parent,prefix='.'+target.name+'.',delete=False) as out:
        staged=pathlib.Path(out.name);os.fchmod(out.fileno(),0o600);out.write(data.encode());out.flush();os.fsync(out.fileno());os.fchown(out.fileno(),owner.st_uid,owner.st_gid)
    os.replace(staged,target)


def install(role,settings,state,out=None):
    settings=pathlib.Path(settings);state=pathlib.Path(state)
    if not settings.is_file() or settings.is_symlink() or settings.stat().st_mode&0o077:raise ValueError('Settings must be a private regular file (0600)')
    if not state.is_absolute() or not state.is_dir() or state.is_symlink() or state.stat().st_mode&0o077:raise ValueError('State must be an existing private directory')
    data=json.loads(settings.read_text());secret=data['secret']
    if not re.fullmatch(r'[a-f0-9]{64}',secret):raise ValueError('Invalid relay key')
    if role=='main':
        origin=urllib.parse.urlsplit(data['ui_origin'])
        if origin.scheme!='https' or not origin.hostname or origin.username or origin.password or origin.path not in ['', '/'] or origin.query or origin.fragment:raise ValueError('Invalid UI origin')
        peers=data['peer_ips']
        if not peers or any(str(ipaddress.ip_address(ip))!=ip for ip in peers):raise ValueError('Use explicit UI peer IPs')
        private_write(state/'original-ui.json',json.dumps({'enabled':True,'peer_ips':peers,'secret':secret,'ui_origin':data['ui_origin'].rstrip('/')},indent=2))
    elif role=='ui':
        panel=data['panel'];app=data['app'];main=data['main'];fragment=configuration(panel,app,main,secret,data.get('ca','/etc/ssl/certs/ca-certificates.crt'))
        config=json.loads((state/'config.json').read_text());accounts=json.loads((state/'accounts.json').read_text());name=data.get('subscription_account','admin')
        if config.get('base_path')!='/'+panel or accounts.get(name,{}).get('main_url')!=main:raise ValueError('Existing registry panel/pairing differs')
        if not pathlib.Path(app,'hosted-ui/server/OriginalAccess.php').is_file():raise ValueError('Deploy OriginalAccess.php first')
        if not out:raise ValueError('Use an explicit nginx fragment output')
        private_write(state/'original.json',json.dumps({'main_url':main,'base_path':'/'+panel,'subscription_account':name}))
        private_write(out,fragment)
    else:raise ValueError('Invalid role')
    print('Original-panel '+role+' configuration written privately. Validate nginx before reloading; native MAIN login is unchanged.')


if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--role',choices=['main','ui'],required=True);parser.add_argument('--settings',required=True);parser.add_argument('--state',required=True);parser.add_argument('--out');args=parser.parse_args()
    if os.geteuid()!=0:raise SystemExit('Root is required to preserve configuration ownership')
    install(args.role,args.settings,args.state,args.out)
