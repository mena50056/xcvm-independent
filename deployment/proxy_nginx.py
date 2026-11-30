"""Pinned official nginx with IP SAN verification, separate from distro services."""
import argparse
import hashlib
import os
import pathlib
import platform
import re
import subprocess
import tempfile
import urllib.request

VERSION = '1.31.10'
# SHA256 from the nginx.org signed mainline repository Release/Packages chain.
# Repository signing fingerprint: 8540A6F18833A80E9C1653A42FD21310B49F6B46.
PACKAGES = {
    '22.04': ('jammy', '0a5dd7b35407ff278d06b488edcbe8e546ab0ef33f0c0de0480002d61d1fbabf'),
    '24.04': ('noble', '7321a08124881bfef18b82afdfaef201efa867e815a209349ec18fd718643cbe'),
}


def binary(root):
    managed = pathlib.Path(root) / 'bin/nginx'
    return str(managed) if managed.is_file() else '/usr/sbin/nginx'


def install(root):
    root = pathlib.Path(root)
    if not root.is_absolute() or '..' in root.parts or not re.fullmatch(r'/[A-Za-z0-9_./-]+', str(root)):
        raise ValueError('INVALID_ROOT')
    release = dict(line.split('=', 1) for line in pathlib.Path('/etc/os-release').read_text().splitlines() if '=' in line)
    version = release.get('VERSION_ID', '').strip('"')
    if release.get('ID', '').strip('"') != 'ubuntu' or version not in PACKAGES or platform.machine() != 'x86_64':
        raise ValueError('SUPPORTED_UBUNTU_AMD64_REQUIRED')
    suite, checksum = PACKAGES[version]
    destination = root / 'nginx' / VERSION
    executable = destination / 'usr/sbin/nginx'
    stamp = destination / '.package-sha256'
    if not (executable.exists() and stamp.exists() and stamp.read_text().strip() == checksum):
        destination.parent.mkdir(parents=True, exist_ok=True)
        url = f'https://nginx.org/packages/mainline/ubuntu/pool/nginx/n/nginx/nginx_{VERSION}-1~{suite}_amd64.deb'
        client = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        with client.open(url, timeout=60) as response:
            package = response.read(32 * 1024 * 1024 + 1)
        if len(package) > 32 * 1024 * 1024 or hashlib.sha256(package).hexdigest() != checksum:
            raise ValueError('NGINX_PACKAGE_CHECKSUM_MISMATCH')
        with tempfile.TemporaryDirectory(prefix='.nginx-', dir=destination.parent) as stage:
            archive = pathlib.Path(stage) / 'nginx.deb'
            archive.write_bytes(package)
            subprocess.run(['dpkg-deb', '-x', str(archive), str(destination)], check=True, capture_output=True)
        stamp.write_text(checksum + '\n')
    result = subprocess.run([str(executable), '-V'], check=True, capture_output=True, text=True)
    if f'nginx/{VERSION}' not in result.stderr or '--with-http_sub_module' not in result.stderr:
        raise ValueError('NGINX_CAPABILITIES_MISSING')
    bindir = root / 'bin'
    bindir.mkdir(parents=True, exist_ok=True)
    link = bindir / '.nginx.next'
    link.unlink(missing_ok=True)
    link.symlink_to(executable)
    os.replace(link, bindir / 'nginx')
    print(f'Official nginx {VERSION} verified and staged; no service was restarted.', flush=True)
    return str(bindir / 'nginx')


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--root', default='/opt/horus_proxy')
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise SystemExit('Run as root')
    install(args.root)
