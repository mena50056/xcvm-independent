"""Fresh-node private CA and renewable IP leaf; the Go front hot-reloads the leaf."""
import argparse
import ipaddress
import os
import pathlib
import re
import secrets
import subprocess
import tempfile


class NodeTLS:
    def __init__(self, root, ip, hostname=None):
        self.root = pathlib.Path(root)
        self.ip = str(ipaddress.IPv4Address(ip))
        if not self.root.is_absolute() or '..' in self.root.parts or not re.fullmatch(r'/[A-Za-z0-9_./-]+', str(self.root)):
            raise ValueError('INVALID_ROOT')
        if hostname and not re.fullmatch(r'[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?', hostname):
            raise ValueError('INVALID_HOSTNAME')
        self.hostname = hostname
        self.tls = self.root / 'tls'

    def run(self, args):
        return subprocess.run([str(v) for v in args], check=True, capture_output=True, timeout=45)

    def init(self):
        self.tls.mkdir(parents=True, exist_ok=True, mode=0o750)
        if any((self.tls / name).exists() for name in ['node-ca.crt', 'node-ca.key', 'server.crt', 'server.key']):
            raise ValueError('EXISTING_NODE_TLS_REFUSED')
        self.run(['openssl', 'req', '-x509', '-newkey', 'rsa:3072', '-nodes', '-days', '3650', '-sha256', '-subj', '/CN=Horus Node CA ' + self.ip, '-addext', 'basicConstraints=critical,CA:TRUE,pathlen:0', '-addext', 'keyUsage=critical,keyCertSign,cRLSign', '-addext', 'subjectKeyIdentifier=hash', '-keyout', self.tls / 'node-ca.key', '-out', self.tls / 'node-ca.crt'])
        self.run(['openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:2048', '-out', self.tls / 'server.key'])
        (self.tls / 'node-ca.key').chmod(0o600)
        (self.tls / 'server.key').chmod(0o640)
        self.renew(force=True)
        private = self.tls / 'front/private'
        private.mkdir(parents=True, mode=0o750)
        private.chmod(0o750)
        private.parent.chmod(0o750)
        (private / 'fullchain.pem').symlink_to('../../server.crt')
        (private / 'privkey.pem').symlink_to('../../server.key')
        (private.parent / 'current').symlink_to('private')

    def renew(self, force=False):
        certificate = self.tls / 'server.crt'
        if not force and certificate.exists():
            result = subprocess.run(['openssl', 'x509', '-in', str(certificate), '-noout', '-checkend', str(14 * 86400)], capture_output=True)
            if result.returncode == 0:
                return False
        with tempfile.TemporaryDirectory(prefix='.node-tls-', dir=self.tls) as temporary:
            stage = pathlib.Path(temporary)
            extensions = stage / 'extensions'
            san = 'IP:' + self.ip + (',DNS:' + self.hostname if self.hostname else '')
            extensions.write_text('subjectAltName=' + san + '\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\n')
            self.run(['openssl', 'req', '-new', '-key', self.tls / 'server.key', '-subj', '/CN=' + self.ip, '-out', stage / 'server.csr'])
            self.run(['openssl', 'x509', '-req', '-in', stage / 'server.csr', '-CA', self.tls / 'node-ca.crt', '-CAkey', self.tls / 'node-ca.key', '-set_serial', str(secrets.randbits(120) + 1), '-days', '45', '-sha256', '-extfile', extensions, '-out', stage / 'server.crt'])
            self.run(['openssl', 'verify', '-CAfile', self.tls / 'node-ca.crt', '-purpose', 'sslserver', '-verify_ip', self.ip, stage / 'server.crt'])
            (stage / 'server.crt').chmod(0o644)
            os.replace(stage / 'server.crt', certificate)
        return True

    def units(self):
        import shlex
        args = ['/usr/bin/python3', str(self.root / 'deployment/node_tls.py'), 'renew', '--root', str(self.root), '--ip', self.ip]
        if self.hostname:
            args += ['--hostname', self.hostname]
        service = '[Unit]\nDescription=Renew Horus node private TLS leaf\n[Service]\nType=oneshot\nExecStart=' + shlex.join(args) + '\nUMask=0077\nNoNewPrivileges=true\nPrivateTmp=true\nProtectHome=true\n'
        timer = '[Unit]\nDescription=Check Horus node TLS renewal daily\n[Timer]\nOnBootSec=15min\nOnCalendar=daily\nRandomizedDelaySec=30min\nPersistent=true\n[Install]\nWantedBy=timers.target\n'
        return service, timer


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['init', 'renew'])
    parser.add_argument('--root', default='/opt/horus_xc')
    parser.add_argument('--ip', required=True)
    parser.add_argument('--hostname')
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise SystemExit('Run as root')
    getattr(NodeTLS(args.root, args.ip, args.hostname), args.action)()
