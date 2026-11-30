"""Stage the verified IP-SAN-capable nginx for the UI host only; no restart here."""
import argparse,pathlib,re,subprocess
from proxy_nginx import install as install_nginx


def service_override(binary,config):
    if any(not re.fullmatch(r'/[A-Za-z0-9_./-]+',str(p)) for p in [binary,config]):raise ValueError('Invalid runtime/config path')
    return f'''[Service]
ExecStartPre=
ExecStartPre={binary} -t -q -c {config}
ExecStart=
ExecStart={binary} -c {config}
ExecReload=
ExecReload={binary} -c {config} -s reload
ExecStop=
ExecStop=/bin/kill -s QUIT $MAINPID
'''


def nginx_configuration(text):
    # Distro dynamic modules have a different ABI; retain site/TLS and relative include paths.
    return re.sub(r'^\s*include\s+/etc/nginx/modules-enabled/\*\.conf\s*;\s*$', '',text,flags=re.M)


def stage(root='/opt/horus-ui/runtime/nginx',source='/etc/nginx/nginx.conf'):
    binary=install_nginx(root);config=pathlib.Path('/etc/nginx/horus-ui-main.conf');config.parent.mkdir(parents=True,exist_ok=True)
    pathlib.Path('/var/cache/nginx').mkdir(mode=0o755,parents=True,exist_ok=True)
    text=nginx_configuration(pathlib.Path(source).read_text())
    if config.exists() and config.read_text()!=text:raise ValueError('Existing UI nginx config differs; review before replacing')
    config.write_text(text);config.chmod(0o644);subprocess.run([binary,'-t','-c',str(config)],check=True,capture_output=True)
    output=pathlib.Path('/etc/systemd/system/nginx.service.d/horus-ui-runtime.conf');output.parent.mkdir(parents=True,exist_ok=True)
    override=service_override(binary,config)
    if output.exists() and output.read_text()!=override:raise ValueError('Existing service override differs; review before replacing')
    output.write_text(override);output.chmod(0o644)
    print('Verified UI nginx staged. Review the backup/config, then daemon-reload and restart nginx on the UI host only.')
    return binary


if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--root',default='/opt/horus-ui/runtime/nginx');parser.add_argument('--source',default='/etc/nginx/nginx.conf');args=parser.parse_args();stage(args.root,args.source)
