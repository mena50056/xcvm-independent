"""Plan or install only the activation relay, preserving all playback services.

Default is read-only inspection. Apply binds the reviewed machine and plan hash.
The daemon runs as a dedicated system user; root is needed only for installation.
"""
import argparse
import copy
import fcntl
import hashlib
import ipaddress
import json
import os
import pathlib
import pwd
import re
import shutil
import socket
import ssl
import subprocess
import sys
import tempfile
import time

from activation_agent import atomic, decode_json
from activation_config import fingerprint, validate, validate_enrollment, validate_installation

SERVICE = 'horus-activation.service'
USER = 'horus-activation'
FILES = ('activation_agent.py', 'activation_config.py', 'install_activation.py', 'build_activation_package.py')


def run_command(arguments):
    # Never accept a shell command or dispatch an existing streaming unit.
    allowed = ((arguments[0] == 'systemctl' and arguments[1:] in (
        ['daemon-reload'], ['enable', SERVICE], ['disable', SERVICE], ['restart', SERVICE], ['stop', SERVICE], ['is-active', '--quiet', SERVICE])),
        arguments[:2] == ['useradd', '--system'])
    if not any(allowed): raise ValueError('COMMAND_NOT_ALLOWED')
    result = subprocess.run(arguments, capture_output=True, timeout=30)
    if result.returncode: raise RuntimeError('ACTIVATION_COMMAND_FAILED')
    return result


def system_unit(root):
    root = pathlib.PurePosixPath(str(root))
    if not re.fullmatch(r'/[A-Za-z0-9_./-]+', str(root)) or '..' in root.parts: raise ValueError('INVALID_INSTALL_ROOT')
    return f'''[Unit]
Description=Horus activation-only relay
After=network-online.target
Wants=network-online.target
[Service]
Type=simple
User={USER}
Group={USER}
ExecStart=/usr/bin/python3 {root}/activation_agent.py --root {root}/state
WorkingDirectory={root}
Restart=on-failure
RestartSec=5
UMask=0077
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths={root}/state
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
AmbientCapabilities=CAP_NET_BIND_SERVICE
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
RestrictSUIDSGID=true
LockPersonality=true
MemoryMax=512M
TasksMax=80
LimitNOFILE=256
TimeoutStopSec=20
[Install]
WantedBy=multi-user.target
'''


def machine_id():
    for name in ('/etc/machine-id', '/var/lib/dbus/machine-id'):
        value = pathlib.Path(name).read_text(encoding='ascii').strip() if pathlib.Path(name).exists() else ''
        if re.fullmatch('[a-f0-9]{32}', value): return value
    raise ValueError('MACHINE_ID_UNAVAILABLE')


class Installer:
    def __init__(self, root='/opt/horus_activation', *, source=None, unit_dir='/etc/systemd/system',
                 command=run_command, machine=None, markers=None, owner=None, health_timeout=25, trust_ca=None, reuse_candidates=None):
        self.root = pathlib.Path(root)
        self.source = pathlib.Path(source or pathlib.Path(__file__).resolve().parent)
        self.unit_dir = pathlib.Path(unit_dir)
        self.command, self.machine = command, machine or machine_id()
        self.markers = markers if markers is not None else ['/opt/horus_xc', '/home/xc_vm', '/opt/horus_proxy']
        self.owner = owner
        self.health_timeout = health_timeout
        self.trust_ca = trust_ca
        self.reuse_candidates = reuse_candidates

    def current(self):
        marker = self.root / 'installation-owner.json'
        if not self.root.exists(): return None
        if self.root.is_symlink() or not marker.is_file() or marker.is_symlink(): raise ValueError('UNOWNED_INSTALL_ROOT')
        return decode_json(marker.read_text(encoding='utf-8'))

    def owned_ports(self, identity):
        current = self.current()
        if not current: return set()
        if any(current.get(k) != identity.get(k) for k in ('node_id', 'main_origin', 'machine_id')):
            raise ValueError('EXISTING_INSTALL_IDENTITY_MISMATCH')
        try:
            self.command(['systemctl', 'is-active', '--quiet', SERVICE])
            installation = decode_json((self.root / 'state/installation.json').read_text(encoding='utf-8'))
            return set(installation.get('http_ports', []) + installation.get('https_ports', []))
        except (RuntimeError, FileNotFoundError): return set()

    def resolve_tls(self, config):
        tls = config['tls']
        if tls.get('mode') == 'provided' and pathlib.Path(tls['cert_file']).is_file() and pathlib.Path(tls['key_file']).is_file():
            return pathlib.Path(tls['cert_file']).resolve(), pathlib.Path(tls['key_file']).resolve(), False
        default_paths = tls.get('cert_file') == '/opt/horus_activation/tls/server.crt' and tls.get('key_file') == '/opt/horus_activation/tls/server.key'
        automatic = tls.get('mode') in ('auto', 'reuse_existing') or (default_paths and all(r.get('tls_certificate', 'auto') == 'auto' for r in config['routes']))
        if automatic and config['install_mode'] == 'existing':
            candidates = self.reuse_candidates
            if candidates is None:
                candidates = [('/opt/horus_proxy/tls/public-ip.crt', '/opt/horus_proxy/tls/public-ip.key')] if config['target_role'] == 'proxy' else [
                    ('/opt/horus_xc/tls/front/current/fullchain.pem', '/opt/horus_xc/tls/front/current/privkey.pem')]
            for certificate, private in candidates:
                if pathlib.Path(certificate).is_file() and pathlib.Path(private).is_file():
                    return pathlib.Path(certificate).resolve(), pathlib.Path(private).resolve(), True
        raise ValueError('TLS_CERTIFICATE_FILES_REQUIRED')

    def check_tls(self, config):
        if not config.get('https_ports'): return '', None
        cert, key, reused = self.resolve_tls(config)
        if not cert.is_file() or not key.is_file():
            raise ValueError('TLS_CERTIFICATE_FILES_REQUIRED')
        if cert.stat().st_size > 1048576 or key.stat().st_size > 65536: raise ValueError('TLS_FILES_TOO_LARGE')
        if key.stat().st_mode & 0o037 or cert.stat().st_mode & 0o022 or key.stat().st_uid not in (0, os.geteuid()):
            raise ValueError('TLS_PRIVATE_KEY_PERMISSIONS')
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        try:
            context.load_cert_chain(str(cert), str(key))
            decoded = ssl._ssl._test_decode_cert(str(cert))
            if ssl.cert_time_to_seconds(decoded['notAfter']) < time.time() + 86400:
                raise ValueError('TLS_CERTIFICATE_EXPIRES_SOON')
            if ssl.cert_time_to_seconds(decoded['notBefore']) > time.time(): raise ValueError('TLS_CERTIFICATE_NOT_YET_VALID')
            # A new node is normally disabled, so its signed edge DTO has no
            # active hosts yet. Public chain trust must still be checked now.
            arguments = ['openssl', 'verify', '-purpose', 'sslserver', '-untrusted', str(cert)]
            if self.trust_ca: arguments += ['-CAfile', str(self.trust_ca)]
            arguments.append(str(cert))
            if subprocess.run(arguments, capture_output=True, timeout=10).returncode:
                raise ValueError('TLS_CERTIFICATE_UNTRUSTED_OR_HOST_MISMATCH')
            for hostname in {r['host'] for r in config['routes'] if r.get('protocol', 'https') == 'https'}:
                try: ipaddress.ip_address(hostname); flag = '-verify_ip'
                except ValueError: flag = '-verify_hostname'
                arguments = ['openssl', 'verify', '-purpose', 'sslserver', flag, hostname, '-untrusted', str(cert)]
                if self.trust_ca: arguments += ['-CAfile', str(self.trust_ca)]
                arguments.append(str(cert))
                if subprocess.run(arguments, capture_output=True, timeout=10).returncode:
                    raise ValueError('TLS_CERTIFICATE_UNTRUSTED_OR_HOST_MISMATCH')
        except (ssl.SSLError, ssl.CertificateError, KeyError) as error:
            raise ValueError('TLS_CERTIFICATE_INVALID') from error
        return hashlib.sha256(cert.read_bytes() + key.read_bytes()).hexdigest(), dict(cert_file=str(cert), key_file=str(key), reused=reused)

    def inspect(self, payload):
        if not isinstance(payload, dict): raise ValueError('INVALID_PLAN')
        enrollment, config = validate_enrollment(payload.get('enrollment')), validate(payload.get('config'))
        validate(config, enrollment)
        validate_installation(config, config)
        direct = config['target_role'] == 'main'
        identity = dict(node_id=enrollment['node_id'], main_origin=enrollment['main_url'].rstrip('/'), machine_id=self.machine)
        owned = self.owned_ports(identity)
        conflicts = []
        if config['install_mode'] == 'fresh' and any(pathlib.Path(p).exists() for p in self.markers):
            conflicts.append('FRESH_HOST_HAS_EXISTING_PLAYBACK_INSTALLATION')
        ports = [] if direct else config.get('http_ports', []) + config.get('https_ports', [])
        for port in ports:
            family = socket.AF_INET6 if ':' in config.get('listen_host', '0.0.0.0') else socket.AF_INET
            try:
                with socket.socket(family, socket.SOCK_STREAM) as probe:
                    probe.bind((config.get('listen_host', '0.0.0.0'), port))
            except OSError:
                if port not in owned: conflicts.append('LISTENER_PORT_IN_USE:' + str(port))
        local_config = dict(config, tls=payload.get('tls', config.get('tls')))
        validate_installation(local_config, config)
        cert_hash, resolved_tls = ('', None) if direct else self.check_tls(local_config)
        code_hashes = {}
        for filename in FILES:
            if not (self.source / filename).is_file(): raise ValueError('PACKAGE_FILE_MISSING')
            code_hashes[filename] = hashlib.sha256((self.source / filename).read_bytes()).hexdigest()
        plan = dict(install_mode=config['install_mode'], target_role=config['target_role'], listeners=ports,
                    main_origin=identity['main_origin'], inventory_id=enrollment['node_id'], node_id=enrollment['node_id'],
                    revision=config['revision'], config_version=config['config_version'], config_sha256=fingerprint(payload),
                    machine_id=self.machine, root=str(self.root), tls_fingerprint=cert_hash,
                    delivery='direct_main_php' if direct else 'dedicated_activation_service',
                    existing_playback_services='preserved', public_tls=('reused_existing_certificate' if resolved_tls['reused'] else 'provided_certificate') if cert_hash else 'not_applicable',
                    certificate_file=resolved_tls['cert_file'] if resolved_tls else '', code_sha256=fingerprint(code_hashes))
        plan_hash = fingerprint(plan)
        return dict(ok=not conflicts, plan=plan, plan_sha256=plan_hash, machine_id=self.machine,
                    conflicts=conflicts, impact=[] if direct else [SERVICE, str(self.root)],
                    requires_confirmation=not direct, configured_revision=config['revision'],
                    applied_revision='', health=False, state='direct_main_no_sidecar' if direct else 'planned', error_code='')

    def health(self, revision):
        deadline = time.monotonic() + self.health_timeout
        while time.monotonic() < deadline:
            try:
                status = decode_json((self.root / 'state/health.json').read_text(encoding='utf-8'))
                if status.get('applied_revision') == revision and status.get('ready') and status.get('checked_at', 0) >= int(time.time()) - 30:
                    return status
            except (FileNotFoundError, ValueError): pass
            time.sleep(.2)
        raise RuntimeError('ACTIVATION_HEALTH_NOT_CONFIRMED')

    def apply(self, payload, expected_plan_sha256, expected_machine_id):
        preview = self.inspect(payload)
        if expected_machine_id != self.machine: raise ValueError('PINNED_MACHINE_MISMATCH')
        if expected_plan_sha256 != preview['plan_sha256']: raise ValueError('PINNED_PLAN_CHANGED')
        if not preview['ok']: raise ValueError('INSTALLATION_CONFLICT')
        if payload['config']['target_role'] == 'main': return preview
        self.root.parent.mkdir(parents=True, exist_ok=True)
        lock_path = self.root.parent / ('.' + self.root.name + '.install.lock')
        descriptor = os.open(lock_path, os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW, 0o600)
        try:
            if os.fstat(descriptor).st_uid != os.geteuid() or os.fstat(descriptor).st_mode & 0o077:
                raise ValueError('PRIVATE_INSTALL_LOCK_REQUIRED')
            try: fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError as error: raise ValueError('ACTIVATION_INSTALL_BUSY') from error
            return self._apply(payload, expected_plan_sha256, expected_machine_id)
        finally: os.close(descriptor)

    def _apply(self, payload, expected_plan_sha256, expected_machine_id):
        result = self.inspect(payload)
        if expected_machine_id != self.machine: raise ValueError('PINNED_MACHINE_MISMATCH')
        if expected_plan_sha256 != result['plan_sha256']: raise ValueError('PINNED_PLAN_CHANGED')
        if not result['ok']: raise ValueError('INSTALLATION_CONFLICT')
        if payload['config']['target_role'] == 'main': return result
        config, enrollment = copy.deepcopy(payload['config']), payload['enrollment']
        marker = self.current()
        if marker and marker.get('payload_sha256') == fingerprint(payload) and marker.get('tls_fingerprint') == result['plan']['tls_fingerprint'] and marker.get('code_sha256') == result['plan']['code_sha256']:
            try:
                status = self.health(config['revision'])
                return dict(result, state='already_applied', health=True, applied_revision=status['applied_revision'])
            except RuntimeError: pass
        self.root.parent.mkdir(parents=True, exist_ok=True)
        stage = pathlib.Path(tempfile.mkdtemp(prefix='.horus-activation-stage-', dir=self.root.parent))
        backup = self.root.with_name('.' + self.root.name + '.rollback')
        if backup.exists():
            shutil.rmtree(stage)
            raise ValueError('INTERRUPTED_INSTALL_REQUIRES_REVIEW')
        unit = self.unit_dir / SERVICE
        old_unit = unit.read_bytes() if unit.exists() else None
        activated = False
        swapped = False
        previous_stopped = False
        try:
            stage.chmod(0o755)
            for filename in FILES:
                if not (self.source / filename).is_file(): raise ValueError('PACKAGE_FILE_MISSING')
                shutil.copyfile(self.source / filename, stage / filename)
                (stage / filename).chmod(0o644)
            state = stage / 'state'
            state.mkdir(mode=0o700)
            installation = copy.deepcopy(config)
            if config.get('https_ports'):
                _, resolved_tls = self.check_tls(dict(config, tls=payload.get('tls', config.get('tls'))))
                tls_dir = state / 'tls'
                tls_dir.mkdir(mode=0o700, exist_ok=True)
                for field, name in (('cert_file', 'server.crt'), ('key_file', 'server.key')):
                    shutil.copyfile(resolved_tls[field], tls_dir / name)
                    (tls_dir / name).chmod(0o600)
                installation['tls_runtime'] = dict(cert_file=str(self.root / 'state/tls/server.crt'), key_file=str(self.root / 'state/tls/server.key'))
            for name, value in (('enrollment.json', enrollment), ('config.json', config), ('installation.json', installation)):
                atomic(state / name, json.dumps(value, separators=(',', ':')))
            (state / 'health.json').unlink(missing_ok=True)
            identity = dict(node_id=enrollment['node_id'], main_origin=enrollment['main_url'].rstrip('/'), machine_id=self.machine,
                            payload_sha256=fingerprint(payload), tls_fingerprint=result['plan']['tls_fingerprint'],
                            code_sha256=result['plan']['code_sha256'], managed_by='horus-activation-installer-v1')
            atomic(stage / 'installation-owner.json', json.dumps(identity))
            if self.owner is None:
                try: account = pwd.getpwnam(USER)
                except KeyError:
                    self.command(['useradd', '--system', '--no-create-home', '--home-dir', '/nonexistent', '--shell', '/usr/sbin/nologin', USER])
                    account = pwd.getpwnam(USER)
                owner = (account.pw_uid, account.pw_gid)
            else: owner = self.owner
            for directory, directories, files in os.walk(state):
                os.chown(directory, *owner)
                for name in files: os.chown(pathlib.Path(directory) / name, *owner)
            if self.root.exists():
                self.command(['systemctl', 'stop', SERVICE])
                previous_stopped = True
                self.root.rename(backup)
            stage.rename(self.root)
            swapped = True
            self.unit_dir.mkdir(parents=True, exist_ok=True)
            atomic(unit, system_unit(self.root), 0o644)
            self.command(['systemctl', 'daemon-reload'])
            self.command(['systemctl', 'enable', SERVICE])
            activated = True
            self.command(['systemctl', 'restart', SERVICE])
            status = self.health(config['revision'])
            if backup.exists(): shutil.rmtree(backup)
            return dict(result, ok=True, state='applied', health=True, applied_revision=status['applied_revision'], requires_confirmation=False)
        except Exception:
            if swapped and self.root.exists() and (self.root / 'installation-owner.json').exists():
                if activated:
                    try: self.command(['systemctl', 'stop', SERVICE])
                    except Exception: pass
                shutil.rmtree(self.root)
            if backup.exists(): backup.rename(self.root)
            if old_unit is None:
                try: self.command(['systemctl', 'disable', SERVICE])
                except Exception: pass
                unit.unlink(missing_ok=True)
            else: atomic(unit, old_unit.decode('utf-8'), 0o644)
            try:
                self.command(['systemctl', 'daemon-reload'])
                if marker and (swapped or previous_stopped): self.command(['systemctl', 'restart', SERVICE])
            except Exception: pass
            raise
        finally:
            if stage.exists(): shutil.rmtree(stage)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--plan-json', required=True)
    parser.add_argument('--root', default='/opt/horus_activation')
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--expected-plan-sha256')
    parser.add_argument('--expected-machine-id')
    args = parser.parse_args()
    try:
        if not re.fullmatch(r'/opt/horus_activation(?:_[a-z0-9_-]+)?', args.root): raise ValueError('INVALID_INSTALL_ROOT')
        if os.geteuid() != 0: raise ValueError('INSTALLATION_INSPECTION_REQUIRES_ROOT')
        release = dict(line.split('=', 1) for line in pathlib.Path('/etc/os-release').read_text().splitlines() if '=' in line)
        if release.get('ID', '').strip('"') != 'ubuntu' or release.get('VERSION_ID', '').strip('"') not in ('22.04', '24.04'):
            raise ValueError('UBUNTU_22_OR_24_REQUIRED')
        if args.plan_json == '-': raw = sys.stdin.buffer.read(1048577)
        else:
            private = pathlib.Path(args.plan_json)
            if private.is_symlink() or private.stat().st_mode & 0o077: raise ValueError('PRIVATE_PLAN_REQUIRES_MODE_0600')
            raw = private.read_bytes()
        if len(raw) > 1048576: raise ValueError('PLAN_TOO_LARGE')
        payload = decode_json(raw)
        installer = Installer(args.root)
        if args.apply:
            result = installer.apply(payload, args.expected_plan_sha256, args.expected_machine_id)
        else: result = installer.inspect(payload)
        print(json.dumps(result, separators=(',', ':')))
        return 0 if result['ok'] else 1
    except Exception as error:
        code = str(error) if re.fullmatch('[A-Z0-9_:.-]{1,120}', str(error)) else 'ACTIVATION_INSTALL_FAILED'
        print(json.dumps(dict(ok=False, state='failed', error_code=code, health=False, applied_revision='')))
        return 1


if __name__ == '__main__': raise SystemExit(main())
