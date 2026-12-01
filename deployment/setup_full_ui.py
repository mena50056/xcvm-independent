"""Plan/install dedicated original-GUI pools. Never restarts MAIN or shared AI services."""
import argparse,json,pathlib,re,subprocess
from setup_hosted_panel import configuration as basic,install as install_pool
BLOCKED='exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,posix_kill'
def configuration(panel,app,state_root,php_version='8.3',fpm_binary=None):
    result=basic(panel,app,state_root,php_version,fpm_binary)
    result['router']='hosted-ui/full/router.php'
    result['pool']=result['pool'].replace('request_terminate_timeout = 125s','request_terminate_timeout = 310s')
    result['pool']+='php_admin_value[memory_limit] = 256M\nphp_admin_value[upload_max_filesize] = 128M\nphp_admin_value[post_max_size] = 128M\nphp_admin_value[disable_functions] = '+BLOCKED+'\n'
    result['nginx_location']=result['nginx_location'].replace('/hosted-ui/server/router.php','/hosted-ui/full/router.php').replace('fastcgi_read_timeout 125s','fastcgi_read_timeout 310s').replace('client_max_body_size 1m','client_max_body_size 128m')
    # Management writes must not be retried against another FPM worker.
    result['nginx_location']=result['nginx_location'].replace('    fastcgi_pass unix:', '    fastcgi_next_upstream off;\n    fastcgi_max_temp_file_size 0;\n    fastcgi_pass unix:')
    return result
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--panel',required=True);p.add_argument('--app-root',default='/opt/horus-ui/full-app');p.add_argument('--state-root',default='/var/lib/horus-ui/panels');p.add_argument('--php-version',default='8.3');p.add_argument('--fpm-binary');p.add_argument('--php-cli',default='php8.3');p.add_argument('--nginx-fragments',default='/etc/nginx/horus-ui-panels');p.add_argument('--plan',action='store_true');a=p.parse_args();c=configuration(a.panel,a.app_root,a.state_root,a.php_version,a.fpm_binary)
    if a.plan:print(json.dumps(c,indent=2))
    else:
        root=pathlib.Path(a.app_root)
        for name in ['hosted-ui/full/router.php','generated-proxies/map.php','full-ui-source.json']:
            if not (root/name).is_file():raise ValueError('Deploy verified original-GUI source first')
        subprocess.run([a.php_cli,str(root/'hosted-ui/full/check_runtime.php')],check=True)
        install_pool(c,a.app_root,a.panel,a.nginx_fragments)
