"""Public IP TLS for the native Go LB front; certificate rotation needs no restart."""
import argparse
import fcntl
import hashlib
import os
import pathlib
import pwd

from main_ip_tls import PublicMainIPTLS
from proxy_agent import atomic


class PublicNodeIPTLS(PublicMainIPTLS):
    certificate_name = 'horus-node-ip'
    unit_basename = 'horus-node-ip-tls'
    hook_script = 'node_ip_tls.py'
    component_name = 'Node'

    def __init__(self, root, ip, config='/etc/nginx/sites-available/xcvm-independent'):
        super().__init__(root, ip, config)
        self.acme = self.root / 'acme/node-ip'
        self.webroot = self.acme / 'www'
        self.client = self.acme / 'venv/bin/certbot'
        self.live = self.acme / 'production/config/live' / self.certificate_name

    def prepare(self):
        for path in [self.root / 'acme', self.acme, self.webroot]:
            path.mkdir(parents=True, exist_ok=True)
            path.chmod(0o755)

    def deploy(self):
        self.acme.mkdir(parents=True, exist_ok=True)
        with open(self.acme / 'deploy.lock', 'a') as lock:
            os.chmod(lock.name, 0o600); fcntl.flock(lock, fcntl.LOCK_EX)
            self.run(['openssl', 'verify', '-CApath', self.ca_path, '-untrusted', self.live / 'chain.pem', '-purpose', 'sslserver', '-verify_ip', self.ip, self.live / 'cert.pem'])
            self.run(['openssl', 'x509', '-in', self.live / 'cert.pem', '-noout', '-checkend', '86400'])
            if self.run(['openssl', 'x509', '-in', self.live / 'cert.pem', '-pubkey', '-noout']) != self.run(['openssl', 'pkey', '-in', self.live / 'privkey.pem', '-pubout']):
                raise ValueError('CERTIFICATE_KEY_MISMATCH')
            chain = (self.live / 'fullchain.pem').read_text(); key = (self.live / 'privkey.pem').read_text()
            front = self.root / 'tls/front'; directory = front / hashlib.sha256(chain.encode()).hexdigest()
            directory.mkdir(parents=True, exist_ok=True, mode=0o750)
            group = pwd.getpwnam('xcvm_lab').pw_gid
            for path in [front, directory]:
                path.chmod(0o750); os.chown(path, os.geteuid(), group)
            atomic(directory / 'fullchain.pem', chain, 0o644)
            atomic(directory / 'privkey.pem', key, 0o640)
            os.chown(directory / 'privkey.pem', os.geteuid(), group)
            link = front / '.current.next'; link.unlink(missing_ok=True); link.symlink_to(directory.name)
            os.replace(link, front / 'current')
            atomic(self.root / 'tls/public-server.crt', chain, 0o644)
            print('Native LB public IP certificate installed atomically; the Go front hot-reloads it.', flush=True)

    def renewal_units(self):
        service, timer = super().renewal_units()
        service = service.replace('MAIN', 'node').replace('nginx.service', 'xcvm-independent-fanout.service')
        return service, timer.replace('MAIN', 'node')


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['setup', 'deploy'])
    parser.add_argument('--root', default='/opt/horus_xc')
    parser.add_argument('--ip', required=True)
    parser.add_argument('--nginx-config', default='/etc/nginx/sites-available/xcvm-independent')
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise SystemExit('Run as root')
    getattr(PublicNodeIPTLS(args.root, args.ip, args.nginx_config), args.action)()
