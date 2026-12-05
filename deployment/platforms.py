"""Exact supported host and release-platform contract for MAIN and native nodes.

The legacy ``platform`` remains the runtime's Ubuntu 22.04 ABI baseline. New
packages explicitly declare their tested host list; older packages remain 22.04
only even when consumed by a newer installer.
"""
import argparse
import json
import os
import pathlib

LEGACY_PLATFORM = 'ubuntu-22.04-amd64'
SUPPORTED_PLATFORMS = (LEGACY_PLATFORM, 'ubuntu-24.04-amd64')
SUPPORTED_VERSIONS = ('22.04', '24.04')


def identify(release, machine):
    if not isinstance(release, dict):
        raise ValueError('Ubuntu 22.04 or 24.04 amd64 is required')
    values = {key: str(value).strip().strip('"\'') for key, value in release.items()}
    version = values.get('VERSION_ID', '')
    if values.get('ID') != 'ubuntu' or version not in SUPPORTED_VERSIONS or machine != 'x86_64':
        raise ValueError('Ubuntu 22.04 or 24.04 amd64 is required')
    return {'id': 'ubuntu', 'version': version, 'architecture': 'amd64',
            'platform': 'ubuntu-' + version + '-amd64', 'label': 'Ubuntu ' + version + ' amd64'}


def host(release_path='/etc/os-release', machine=None):
    release = dict(line.split('=', 1) for line in pathlib.Path(release_path).read_text().splitlines()
                   if '=' in line and not line.lstrip().startswith('#'))
    return identify(release, os.uname().machine if machine is None else machine)


def release_platforms(metadata):
    """Validate publisher declarations; never infer new support for old assets."""
    if not isinstance(metadata, dict) or metadata.get('platform') != LEGACY_PLATFORM:
        raise ValueError('Unsupported release platform baseline')
    if 'supported_platforms' not in metadata:
        return (LEGACY_PLATFORM,)
    platforms = metadata['supported_platforms']
    if (not isinstance(platforms, list) or not platforms
            or any(not isinstance(value, str) or value not in SUPPORTED_PLATFORMS for value in platforms)
            or len(platforms) != len(set(platforms)) or LEGACY_PLATFORM not in platforms):
        raise ValueError('Invalid supported release platforms')
    return tuple(platforms)


def require_release(metadata, target=None):
    platform = host()['platform'] if target is None else target
    if platform not in SUPPORTED_PLATFORMS or platform not in release_platforms(metadata):
        raise ValueError('Release does not support this host platform')
    return platform


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--id', action='store_true')
    args = parser.parse_args()
    result = host()
    print(result['platform'] if args.id else json.dumps(result))
