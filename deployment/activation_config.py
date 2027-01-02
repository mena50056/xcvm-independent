"""Closed activation relay configuration. No nginx fragments or account data."""
import hashlib
import ipaddress
import json
import pathlib
import re
import urllib.parse

MAX_REQUEST = 32768
MAX_NATIVE_REQUEST = 16384
MAX_RESPONSE = 4 * 1024 * 1024
MAX_ENVELOPE = 6 * 1024 * 1024
PROTOCOLS = {'http', 'https'}


def integer(value, low, high, error):
    if type(value) is not int or not low <= value <= high:
        raise ValueError(error)
    return value


def host(value):
    if not isinstance(value, str) or len(value) > 253 or value != value.lower():
        raise ValueError('INVALID_HOST')
    try:
        return str(ipaddress.ip_address(value))
    except ValueError:
        if not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*', value):
            raise ValueError('INVALID_HOST')
    return value


def path(value):
    if not isinstance(value, str) or len(value) > 512 or not re.fullmatch(r'/[A-Za-z0-9_./-]*', value):
        raise ValueError('INVALID_PATH')
    if '//' in value or any(part in ('.', '..') for part in value.split('/')):
        raise ValueError('INVALID_PATH')
    reserved = ('/horus_xc', '/admin', '/cluster', '/horus-connect', '/horus-activation', '/horus-proxy',
                '/live', '/movie', '/series', '/play', '/auth', '/hls', '/key', '/config', '/bin', '/.well-known')
    if value == '/' or any(value == prefix or value.startswith(prefix + '/') for prefix in reserved):
        raise ValueError('RESERVED_PATH')
    return value


def absolute_file(value):
    if not isinstance(value, str) or not re.fullmatch(r'/[A-Za-z0-9_./-]+', value) or '..' in pathlib.PurePosixPath(value).parts:
        raise ValueError('INVALID_FILE_PATH')
    return value


def validate_enrollment(value):
    if not isinstance(value, dict) or value.get('schema') != 1:
        raise ValueError('INVALID_ENROLLMENT')
    if set(value) - {'schema', 'node_id', 'generation', 'key', 'main_url', 'main_ca'}:
        raise ValueError('INVALID_ENROLLMENT_FIELD')
    integer(value.get('node_id'), 1, 2147483647, 'INVALID_NODE_ID')
    integer(value.get('generation'), 1, 2147483647, 'INVALID_GENERATION')
    if not re.fullmatch('[0-9a-f]{64}', str(value.get('key', ''))):
        raise ValueError('INVALID_ACTIVATION_KEY')
    parsed = urllib.parse.urlsplit(value.get('main_url', ''))
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.path not in ('', '/') or parsed.query or parsed.fragment:
        raise ValueError('MAIN_REQUIRES_HTTPS_ORIGIN')
    host(parsed.hostname)
    try:
        if parsed.port is not None: integer(parsed.port, 1, 65535, 'INVALID_MAIN_PORT')
    except ValueError as error:
        raise ValueError('INVALID_MAIN_PORT') from error
    ca = value.get('main_ca', '')
    if not isinstance(ca, str) or len(ca) > 1048576 or (ca and ('-----BEGIN CERTIFICATE-----' not in ca or 'PRIVATE KEY' in ca)):
        raise ValueError('INVALID_MAIN_CA')
    return value


def validate(value, enrollment=None):
    if not isinstance(value, dict) or value.get('schema') != 1 or not re.fullmatch('[0-9a-f]{64}', str(value.get('revision', ''))):
        raise ValueError('INVALID_CONFIG')
    allowed = {'schema', 'node_id', 'generation', 'revision', 'config_version', 'enabled', 'install_mode',
               'target_role', 'listen_host', 'http_ports', 'https_ports', 'tls', 'routes', 'limits'}
    if set(value) - allowed: raise ValueError('INVALID_CONFIG_FIELD')
    integer(value.get('node_id'), 1, 2147483647, 'INVALID_NODE_ID')
    integer(value.get('generation'), 1, 2147483647, 'INVALID_GENERATION')
    if enrollment and any(value.get(k) != enrollment.get(k) for k in ('node_id', 'generation')):
        raise ValueError('ENROLLMENT_MISMATCH')
    if type(value.get('enabled')) is not bool:
        raise ValueError('INVALID_ENABLED')
    integer(value.get('config_version'), 1, 9223372036854775807, 'INVALID_CONFIG_VERSION')
    routes = value.get('routes')
    if not isinstance(routes, list) or len(routes) > 128:
        raise ValueError('INVALID_ROUTES')
    ids, authorities = set(), set()
    for route in routes:
        if not isinstance(route, dict) or set(route) - {'route_id', 'id', 'host', 'port', 'path', 'protocol', 'tls_certificate', 'revision', 'request_body_limit', 'enabled'}:
            raise ValueError('INVALID_ROUTE_FIELD')
        rid = route.get('id', route.get('route_id', '')) if isinstance(route, dict) else ''
        if not re.fullmatch('[0-9a-f]{24}', str(rid)) or rid in ids:
            raise ValueError('INVALID_ROUTE_ID')
        ids.add(rid)
        authority = (host(route.get('host')), integer(route.get('port'), 1, 65535, 'INVALID_ROUTE_PORT'), path(route.get('path')))
        if authority in authorities: raise ValueError('ROUTE_COLLISION')
        authorities.add(authority)
        # Older HTTPS-only configurations did not always materialize this field.
        # Its absence never grants a plaintext listener or route.
        if type(route.get('enabled', True)) is not bool or route.get('protocol', 'https') not in PROTOCOLS:
            raise ValueError('INVALID_ROUTE')
        if route.get('revision', value['revision']) != value['revision']:
            raise ValueError('ROUTE_REVISION_MISMATCH')
        if route.get('request_body_limit', MAX_REQUEST) not in (MAX_NATIVE_REQUEST, MAX_REQUEST):
            raise ValueError('INVALID_ROUTE_BODY_LIMIT')
        if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_-]{0,63}', route.get('tls_certificate', 'auto')):
            raise ValueError('INVALID_TLS_ALIAS')
    limits = value.get('limits', {})
    for name, low, high in (('max_concurrency', 1, 64), ('requests_per_second', 1, 100), ('burst', 1, 200), ('timeout_seconds', 1, 30)):
        integer(limits.get(name), low, high, 'INVALID_LIMITS')
    # Scope, native groups, imported pools and accounts belong exclusively to MAIN.
    forbidden = {'database', 'mysql', 'proxy_key', 'wire_key', 'wirekey', 'password', 'group_ids', 'pool_ids', 'scope', 'activation_key', 'key'}
    if forbidden.intersection(value) or any(forbidden.intersection(r) for r in routes):
        raise ValueError('FORBIDDEN_LOCAL_POLICY')
    return value


def validate_installation(value, config):
    if not isinstance(value, dict) or value.get('install_mode') not in ('fresh', 'existing') or value.get('target_role') not in ('activation', 'main', 'lb', 'node', 'proxy'):
        raise ValueError('INVALID_INSTALLATION')
    if value['target_role'] == 'main':
        if value['install_mode'] != 'existing': raise ValueError('INVALID_MAIN_INSTALL_MODE')
        return value
    if value['install_mode'] == 'fresh' and value['target_role'] != 'activation':
        raise ValueError('FRESH_REQUIRES_ACTIVATION_ROLE')
    listen_host = value.get('listen_host', '0.0.0.0')
    try: ipaddress.ip_address(listen_host)
    except (ValueError, TypeError) as error: raise ValueError('INVALID_LISTEN_HOST') from error
    ports = []
    for name in ('http_ports', 'https_ports'):
        values = value.get(name, [])
        if not isinstance(values, list) or len(values) > 8: raise ValueError('INVALID_LISTEN_PORTS')
        for port in values: integer(port, 1, 65535, 'INVALID_LISTEN_PORT')
        ports += values
    if not ports or len(ports) > 8 or len(set(ports)) != len(ports): raise ValueError('INVALID_LISTEN_PORTS')
    if value['install_mode'] == 'existing' and any(p < 1024 for p in ports):
        raise ValueError('EXISTING_REQUIRES_DEDICATED_PORT')
    if any(r['port'] not in ports for r in config['routes']): raise ValueError('ROUTE_LISTENER_MISMATCH')
    if value.get('https_ports'):
        tls = value.get('tls', {})
        if tls.get('mode') not in ('provided', 'reuse_existing', 'auto'): raise ValueError('PUBLIC_TLS_PROVISION_REQUIRED')
        if tls.get('mode') == 'provided':
            absolute_file(tls.get('cert_file')); absolute_file(tls.get('key_file'))
    for route in config['routes']:
        if route['port'] not in value.get('https_ports' if route.get('protocol', 'https') == 'https' else 'http_ports', []):
            raise ValueError('ROUTE_PROTOCOL_MISMATCH')
    return value


def fingerprint(value):
    return hashlib.sha256(json.dumps(value, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode('utf-8')).hexdigest()


def authority(value, default_port):
    """Parse one Host header without normalizing ambiguous or encoded authorities."""
    if not isinstance(value, str) or len(value) > 265 or any(c in value for c in ' /\\@?#\r\n\t,'):
        raise ValueError('INVALID_HOST_HEADER')
    if value.startswith('['):
        match = re.fullmatch(r'\[([^]]+)\](?::([0-9]{1,5}))?', value)
    else:
        match = re.fullmatch(r'([^:]+)(?::([0-9]{1,5}))?', value)
    if not match: raise ValueError('INVALID_HOST_HEADER')
    hostname = host(match.group(1).lower())
    port = int(match.group(2)) if match.group(2) else default_port
    integer(port, 1, 65535, 'INVALID_HOST_PORT')
    return hostname, port
