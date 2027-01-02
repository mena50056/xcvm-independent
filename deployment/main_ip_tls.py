"""Public IP HTTPS and automatic renewal for MAIN, retaining its enrollment CA."""
import argparse
import datetime
import fcntl
import hashlib
import ipaddress
import os
import pathlib
import re
import shlex
import subprocess

from proxy_agent import atomic

CERTBOT = 'certbot==5.10.0'
MARKER = '# Horus MAIN HTTP-01'
ACTIVATION_HTTP_INCLUDE = 'include /etc/nginx/horus-activation-http-location.conf;'


def challenge_config(text, root, ip):
    webroot = pathlib.Path(root) / 'acme/main-ip/www'
    if MARKER in text:
        activation_gate = any(line.strip() == ACTIVATION_HTTP_INCLUDE for line in text.splitlines())
        if f'root {webroot};' not in text or not (activation_gate or 'location / { return 308 https://$host$request_uri; }' in text):
            raise ValueError('UNRECOGNIZED_ACME_CONFIGURATION')
        return text
    pattern = r'(?m)^server \{\s*listen 80;\s*server_name ' + re.escape(ip) + r';\s*return 308 https://\$host\$request_uri;\s*\}'
    replacement = f'''server {{
listen 80;
server_name {ip};
{MARKER}
location ^~ /.well-known/acme-challenge/ {{
    root {webroot};
    default_type text/plain;
    try_files $uri =404;
}}
location / {{ return 308 https://$host$request_uri; }}
}}'''
    changed, count = re.subn(pattern, lambda _: replacement, text)
    if count != 1:
        raise ValueError('UNRECOGNIZED_HTTP_REDIRECT')
    return changed


def certificate_config(text, root, directory):
    root, directory = pathlib.Path(root), pathlib.Path(directory)
    for directive, old, new in [('ssl_certificate', 'server.crt', 'fullchain.pem'), ('ssl_certificate_key', 'server.key', 'privkey.pem')]:
        pattern = r'(?m)^(\s*' + directive + r'\s+)([^;]+);'
        matches = list(re.finditer(pattern, text))
        if len(matches) != 1:
            raise ValueError('UNRECOGNIZED_TLS_CONFIGURATION')
        current = matches[0][2]
        allowed = current == str(root / 'tls' / old) or re.fullmatch(re.escape(str(root / 'tls/public-ip')) + r'/[a-f0-9]{64}/' + new, current)
        if not allowed:
            raise ValueError('UNRECOGNIZED_CERTIFICATE_PATH')
        text = re.sub(pattern, lambda m: m[1] + str(directory / new) + ';', text)
    return text


class PublicMainIPTLS:
    certificate_name = 'horus-main-ip'
    unit_basename = 'horus-main-ip-tls'
    hook_script = 'main_ip_tls.py'
    component_name = 'MAIN'
    def __init__(self, root, ip, config='/etc/nginx/sites-available/xcvm-independent'):
        self.root = pathlib.Path(root)
        if not self.root.is_absolute() or '..' in self.root.parts or not re.fullmatch(r'/[A-Za-z0-9_./-]+', str(self.root)):
            raise ValueError('INVALID_ROOT')
        address = ipaddress.IPv4Address(ip)
        if not address.is_global:
            raise ValueError('PUBLIC_IPV4_REQUIRED')
        self.ip, self.config = str(address), pathlib.Path(config)
        self.acme = self.root / 'acme/main-ip'
        self.webroot = self.acme / 'www'
        self.client = self.acme / 'venv/bin/certbot'
        self.live = self.acme / 'production/config/live' / self.certificate_name
        self.ca_path = pathlib.Path('/etc/ssl/certs')

    def run(self, args, **kwargs):
        return subprocess.run([str(v) for v in args], check=True, capture_output=True, timeout=900, **kwargs).stdout

    def arguments(self, staging=False):
        base = self.acme / ('staging' if staging else 'production')
        return ['--config-dir', str(base / 'config'), '--work-dir', str(base / 'work'), '--logs-dir', str(base / 'logs')]

    def activate(self, text):
        """Validate and gracefully reload; retain the original config on failure."""
        old = self.config.read_text()
        if old == text:
            return False
        stat = self.config.stat()
        backup = self.acme / ('nginx-' + datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d-%H%M%S-%f') + '.conf')
        atomic(backup, old, 0o600)
        atomic(self.config, text, stat.st_mode & 0o777)
        try:
            self.run(['nginx', '-t'])
            self.run(['systemctl', 'reload', 'nginx'])
        except Exception:
            atomic(self.config, old, stat.st_mode & 0o777)
            self.run(['nginx', '-t'])
            self.run(['systemctl', 'reload', 'nginx'])
            raise
        return True

    def prepare(self):
        for directory in [self.root / 'acme', self.acme, self.webroot]:
            directory.mkdir(parents=True, exist_ok=True)
            directory.chmod(0o755)
        self.activate(challenge_config(self.config.read_text(), self.root, self.ip))

    def deploy(self):
        self.acme.mkdir(parents=True, exist_ok=True)
        with open(self.acme / 'deploy.lock', 'a') as lock:
            os.chmod(lock.name, 0o600)
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.run(['openssl', 'verify', '-CApath', self.ca_path, '-untrusted', self.live / 'chain.pem', '-purpose', 'sslserver', '-verify_ip', self.ip, self.live / 'cert.pem'])
            self.run(['openssl', 'x509', '-in', self.live / 'cert.pem', '-noout', '-checkend', '86400'])
            cert_key = self.run(['openssl', 'x509', '-in', self.live / 'cert.pem', '-pubkey', '-noout'])
            private_key = self.run(['openssl', 'pkey', '-in', self.live / 'privkey.pem', '-pubout'])
            if cert_key != private_key:
                raise ValueError('CERTIFICATE_KEY_MISMATCH')
            chain = (self.live / 'fullchain.pem').read_text()
            key = (self.live / 'privkey.pem').read_text()
            fingerprint = hashlib.sha256(chain.encode()).hexdigest()
            directory = self.root / 'tls/public-ip' / fingerprint
            directory.mkdir(parents=True, exist_ok=True, mode=0o700)
            atomic(directory / 'fullchain.pem', chain, 0o644)
            atomic(directory / 'privkey.pem', key, 0o600)
            changed = self.activate(certificate_config(self.config.read_text(), self.root, directory))
            # Certificate only: the web/SSH installer can transfer current public
            # trust without reading Certbot's private lineage or TLS private key.
            atomic(self.root / 'tls/public-server.crt', chain, 0o644)
            print('MAIN public certificate validated; ' + ('nginx gracefully reloaded.' if changed else 'active certificate unchanged.'), flush=True)

    def renewal_units(self):
        command = shlex.join([str(self.client), 'renew', *self.arguments(), '--quiet'])
        service = '[Unit]\nDescription=Renew Horus MAIN public IP certificate\nAfter=network-online.target nginx.service\n[Service]\nType=oneshot\nExecStart=' + command + '\nUMask=0077\nPrivateTmp=true\nProtectHome=true\nNoNewPrivileges=true\nTimeoutStartSec=900\n'
        timer = '[Unit]\nDescription=Check Horus MAIN certificate renewal every four hours\n[Timer]\nOnCalendar=*-*-* 00,04,08,12,16,20:00:00 UTC\nRandomizedDelaySec=10m\nPersistent=true\n[Install]\nWantedBy=timers.target\n'
        return service, timer

    def setup(self):
        self.prepare()
        if not self.client.exists():
            self.run(['/usr/bin/python3', '-m', 'venv', self.acme / 'venv'])
            self.run([self.acme / 'venv/bin/python', '-m', 'pip', 'install', CERTBOT])
        service, timer = self.renewal_units()
        atomic('/etc/systemd/system/' + self.unit_basename + '.service', service, 0o644)
        atomic('/etc/systemd/system/' + self.unit_basename + '.timer', timer, 0o644)
        self.run(['systemctl', 'daemon-reload'])
        self.run(['systemctl', 'enable', '--now', self.unit_basename + '.timer'])
        hook = shlex.join(['/usr/bin/python3', str(self.root / 'deployment' / self.hook_script), 'deploy', '--root', str(self.root), '--ip', self.ip, '--nginx-config', str(self.config)])
        for staging in [True, False]:
            args = [self.client, 'certonly', *self.arguments(staging), '--non-interactive', '--agree-tos', '--register-unsafely-without-email', '--required-profile', 'shortlived', '--webroot', '--webroot-path', self.webroot, '--ip-address', self.ip, '--cert-name', self.certificate_name]
            args += ['--staging'] if staging else ['--deploy-hook', hook]
            self.run(args)
            print(('Staging' if staging else 'Trusted') + ' IP certificate request succeeded.', flush=True)
        self.deploy()
        print(self.component_name + ' public HTTPS and automatic renewal are ready.', flush=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['prepare', 'setup', 'deploy'])
    parser.add_argument('--root', default='/opt/horus_xc')
    parser.add_argument('--ip', required=True)
    parser.add_argument('--nginx-config', default='/etc/nginx/sites-available/xcvm-independent')
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise SystemExit('Run as root')
    try:
        getattr(PublicMainIPTLS(args.root, args.ip, args.nginx_config), args.action)()
    except subprocess.CalledProcessError as error:
        raise SystemExit((error.stderr or error.stdout or b'Certificate operation failed').decode(errors='replace')[-3000:])


if __name__ == '__main__':
    main()
