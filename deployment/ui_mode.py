"""Read MAIN's local routing mode without contacting the hosted management UI."""
import json
import pathlib
import urllib.parse
import re

def ui_origin(value):
    if not isinstance(value,str) or re.search(r'[\x00-\x20\x7f]',value):raise ValueError('HTTPS UI origin required')
    url=urllib.parse.urlsplit(value)
    if url.scheme!='https' or not url.hostname or url.username is not None or url.password is not None or url.path not in ('','/') or url.query or url.fragment or (url.port is not None and not 1<=url.port<=65535):raise ValueError('HTTPS UI origin required')
    return value.rstrip('/')


def management_mode(root):
    file = pathlib.Path(root) / '.runtime-state/main/management.json'
    mode = json.loads(file.read_text()).get('mode') if file.exists() else 'local'
    if mode not in ('local', 'hosted'):
        raise ValueError('Invalid MAIN management mode')
    return mode


def readiness_path(root):
    return '/.well-known/horus-main' if management_mode(root) == 'hosted' else '/horus_xc/login'


def verify_response(root, response):
    if response.status != 200:
        raise ValueError('MAIN HTTPS endpoint is not ready')
    if management_mode(root) == 'hosted':
        data = json.load(response)
        if data != {'service': 'horus-main', 'management': 'hosted', 'status': 'ok'}:
            raise ValueError('MAIN hosted management readiness failed')
