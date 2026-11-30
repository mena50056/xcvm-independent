"""Finish a fresh node's firewall and native public TLS configuration."""
import ipaddress
import json
import pathlib
import shutil
import subprocess

ROOT = pathlib.Path('/opt/horus_xc')


def main():
    options = json.loads((ROOT / '.install-options.json').read_text())
    if options['role'] != 'node':
        raise ValueError('NODE_ONLY')
    if shutil.which('ufw') and 'Status: active' in subprocess.check_output(['ufw', 'status'], text=True):
        for port in [options.get('http_port', 80), options.get('https_port', 443)]:
            subprocess.run(['ufw', 'allow', str(int(port)) + '/tcp'], check=True, capture_output=True)
    if not options.get('tls_cert') and ipaddress.IPv4Address(options['server_ip']).is_global:
        if int(options.get('http_port', 80)) != 80:
            raise ValueError('Public IP TLS renewal requires HTTP port 80')
        from node_ip_tls import PublicNodeIPTLS
        PublicNodeIPTLS(ROOT, options['server_ip']).setup()


if __name__ == '__main__':
    main()
