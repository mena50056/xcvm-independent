"""Finish a newly installed MAIN: firewall, public TLS and verified login readiness."""
import json
import pathlib
import shutil
import ssl
import subprocess
import time
import urllib.request
from ui_mode import readiness_path, verify_response

ROOT = pathlib.Path('/opt/horus_xc')


def main():
    options = json.loads((ROOT / '.install-options.json').read_text())
    if options['role'] != 'main':
        raise ValueError('MAIN_ONLY')
    active = shutil.which('ufw') and 'Status: active' in subprocess.check_output(['ufw', 'status'], text=True)
    if active:
        for port in [80, 443]:
            subprocess.run(['ufw', 'allow', str(port) + '/tcp'], check=True, capture_output=True)
    if not options.get('tls_cert'):
        if options.get('hostname'):
            raise ValueError('A DNS hostname requires --tls-cert and --tls-key; IP-only installs obtain public IP TLS automatically')
        from main_ip_tls import PublicMainIPTLS
        PublicMainIPTLS(ROOT, options['server_ip']).setup()
    from setup_activation_http import setup as setup_activation_http
    setup_activation_http(ROOT)
    context = ssl.create_default_context()
    context.load_verify_locations(cafile=str(ROOT / 'tls/server.crt'))
    host = options.get('hostname') or options['server_ip']
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=context))
    for attempt in range(20):
        try:
            with client.open('https://' + host + readiness_path(ROOT), timeout=5) as response:
                if response.status == 200:
                    verify_response(ROOT, response)
                    print('PASS: fresh MAIN HTTPS endpoint and certificate verification.', flush=True)
                    return
        except (OSError, ValueError):
            if attempt == 19:
                raise
            time.sleep(1)


if __name__ == '__main__':
    main()
