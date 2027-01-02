"""Root-controlled exact HTTP activation routing; unrelated HTTP keeps its redirect.

Only validated public tuples are rendered. No account, key, body, SQL or client
authentication logic is present here. MAIN relay and management remain HTTPS.
"""
import fcntl
import ipaddress
import json
import os
import pathlib
import re
import stat
import subprocess
import tempfile

MAP_NAME = 'horus-activation-http-map.conf'
LOCATION_NAME = 'horus-activation-http-location.conf'
LOCATION_INCLUDE = 'include /etc/nginx/' + LOCATION_NAME + ';'
MAX_REGISTRY = 4 * 1024 * 1024


def pairs(items):
    output = {}
    for key, value in items:
        if key in output: raise ValueError('DUPLICATE_ACTIVATION_POLICY_KEY')
        output[key] = value
    return output


def host(value):
    if not isinstance(value, str) or len(value) > 253 or not re.fullmatch(r'[A-Za-z0-9.:[\]-]+', value): raise ValueError('INVALID_ACTIVATION_HOST')
    value = value.lower().rstrip('.')
    try: return str(ipaddress.ip_address(value.strip('[]')))
    except ValueError: pass
    if not re.fullmatch(r'[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?', value): raise ValueError('INVALID_ACTIVATION_HOST')
    if any(not part or len(part) > 63 or part.startswith('-') or part.endswith('-') for part in value.split('.')):
        raise ValueError('INVALID_ACTIVATION_HOST')
    return value


def route_path(value):
    if not isinstance(value, str) or len(value) > 200 or not re.fullmatch(r'/[A-Za-z0-9][A-Za-z0-9_./-]*', value) or '..' in value or '//' in value:
        raise ValueError('INVALID_ACTIVATION_PATH')
    if re.match(r'^/(?:horus_xc|admin|horus-connect|horus-proxy|horus-activation|cluster|xc_fanout[^/]*|play|auth|vauth|hls|key|live|movie|series|timeshift|playlist|epg|metrics|config|bin|status|nginx_status|api/reseller)(?:/|$)', value) or value in ['/get.php','/player_api.php','/playlist.php','/api/playlist','/xmltv.php','/enigma2.php']:
        raise ValueError('RESERVED_ACTIVATION_PATH')
    return value


def atomic(path, content, mode=0o644, owner=None):
    path = pathlib.Path(path)
    if path.is_symlink(): raise ValueError('SYMLINK_ACTIVATION_CONFIGURATION')
    path.parent.mkdir(parents=True, exist_ok=True)
    descriptor, temporary = tempfile.mkstemp(prefix='.' + path.name + '-', dir=path.parent)
    try:
        with os.fdopen(descriptor, 'wb') as stream:
            stream.write(content); stream.flush(); os.fsync(stream.fileno())
        os.chmod(temporary, mode)
        if owner is not None: os.chown(temporary, *owner)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary): os.unlink(temporary)


def masked(source):
    """Mask strings/comments so only structural nginx braces are inspected."""
    chars = list(source); quote = None; comment = False; escape = False
    for index, char in enumerate(source):
        if comment:
            if char == '\n': comment = False
            else: chars[index] = ' '
        elif escape:
            chars[index] = ' '; escape = False
        elif char == '\\':
            chars[index] = ' '; escape = True
        elif quote:
            chars[index] = ' '
            if char == quote: quote = None
        elif char in ['"', "'"]:
            chars[index] = ' '; quote = char
        elif char == '#':
            chars[index] = ' '; comment = True
    if quote: raise ValueError('UNRECOGNIZED_MAIN_HTTP_CONFIGURATION')
    return ''.join(chars)


class ActivationHttpNginx:
    def __init__(self, root, nginx_directory='/etc/nginx', runner=None, backend_port=18080):
        self.root = pathlib.Path(root)
        self.nginx_directory = pathlib.Path(nginx_directory)
        self.site = self.nginx_directory / 'sites-available/xcvm-independent'
        self.map = self.nginx_directory / 'conf.d' / MAP_NAME
        self.location = self.nginx_directory / LOCATION_NAME
        self.registry = self.root / 'panel/src/config/horus_activation/registry.json'
        self.config = self.root / 'panel/src/config'
        self.runner = runner or (lambda argv: subprocess.run(argv, check=True, capture_output=True, timeout=20))
        if not isinstance(backend_port, int) or not 1 <= backend_port <= 65535: raise ValueError('INVALID_LOCAL_BACKEND_PORT')
        self.backend_port = backend_port
        installed = json.loads((self.root / 'installed.json').read_text(encoding='utf-8'), object_pairs_hook=pairs)
        if installed.get('role') != 'main': raise ValueError('MAIN_ONLY')
        self.ip = host(installed['server_ip'])
        self.http_port = installed.get('http_port', 80)
        if type(self.http_port) is not int or not 1 <= self.http_port <= 65535: raise ValueError('INVALID_MAIN_HTTP_PORT')

    def policy(self):
        if self.registry.is_symlink() or self.registry.parent.is_symlink() or self.config.is_symlink():
            raise ValueError('PRIVATE_ACTIVATION_REGISTRY_REQUIRED')
        if not self.registry.exists(): return []
        info = self.registry.lstat()
        if self.registry.parent.is_symlink() or self.config.is_symlink() or self.registry.is_symlink() or not self.registry.is_file() or info.st_size > MAX_REGISTRY or info.st_mode & 0o077 or info.st_uid != self.config.stat().st_uid:
            raise ValueError('PRIVATE_ACTIVATION_REGISTRY_REQUIRED')
        data = json.loads(self.registry.read_text(encoding='utf-8'), object_pairs_hook=pairs)
        nodes = data.get('nodes')
        if data.get('schema') != 1 or not isinstance(nodes, (dict, list)) or isinstance(nodes, list) and nodes or len(nodes) > 128:
            raise ValueError('INVALID_ACTIVATION_REGISTRY')
        selected = []; main_nodes = 0
        for node in nodes.values() if isinstance(nodes, dict) else []:
            if not isinstance(node, dict): raise ValueError('INVALID_ACTIVATION_NODE')
            if node.get('target_role') != 'main': continue
            if host(node.get('server_ip')) != self.ip: raise ValueError('MAIN_ACTIVATION_IDENTITY_MISMATCH')
            main_nodes += 1
            if main_nodes > 1: raise ValueError('DUPLICATE_MAIN_ACTIVATION_NODE')
            routes = node.get('routes')
            if not isinstance(routes, list) or len(routes) > 64: raise ValueError('INVALID_ACTIVATION_ROUTES')
            for route in routes:
                if not isinstance(route, dict) or route.get('protocol', 'https') not in ['http','https']:
                    raise ValueError('INVALID_ACTIVATION_PROTOCOL')
                if route.get('protocol', 'https') != 'http': continue
                port = route.get('port')
                if type(port) is not int or port != self.http_port: raise ValueError('MAIN_HTTP_LISTENER_NOT_CONFIGURED')
                item = (host(route.get('host')), port, route_path(route.get('path')))
                if item in selected: raise ValueError('DUPLICATE_ACTIVATION_ROUTE')
                selected.append(item)
        return sorted(selected)

    @staticmethod
    def map_text(tuples):
        rows = ['# Managed exact HTTP activation tuples. No authentication data.', 'map "$host|$server_port|$uri" $horus_activation_http_allowed {', '    default 0;']
        for hostname, port, path in tuples:
            names = [hostname, '[' + hostname + ']'] if ':' in hostname else [hostname]
            for name in names:
                # Literal map keys share nginx's global hash bucket size. A
                # valid long host/path can exceed it even with only two routes.
                # At most 64 tuples are registered: exact anchored expressions
                # avoid that global setting and keep unrelated HTTP denied.
                # nginx consumes one quoting layer before compiling the regex.
                pattern = r'\A' + re.escape(name + '|' + str(port) + '|' + path) + r'\z'
                rows.append('    "~' + pattern.replace('\\', '\\\\') + '" 1;')
        return '\n'.join(rows + ['}', ''])

    def location_text(self, code=308):
        if code not in [301,308]: raise ValueError('UNRECOGNIZED_MAIN_HTTP_REDIRECT')
        return '''# Managed activation HTTP entry. All other requests retain HTTPS redirect.
location / {
    if ($horus_activation_http_allowed = 0) { return REDIRECT https://$host$request_uri; }
    proxy_pass http://127.0.0.1:BACKEND;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-Proto http;
    proxy_set_header X-Horus-Public-Port $server_port;
    proxy_set_header X-Horus-Public-Scheme $scheme;
    proxy_set_header X-Horus-Activation-HTTP-Entry 1;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_read_timeout 35s;
    proxy_request_buffering on;
}
'''.replace('REDIRECT', str(code)).replace('BACKEND', str(self.backend_port))

    def patch_site(self, source):
        text = masked(source); blocks = []
        for match in re.finditer(r'\bserver\s*\{', text):
            begin = match.end(); depth = 1; end = begin
            while end < len(text) and depth:
                if text[end] == '{': depth += 1
                elif text[end] == '}': depth -= 1
                end += 1
            if depth: raise ValueError('UNRECOGNIZED_MAIN_HTTP_CONFIGURATION')
            body = source[begin:end-1]
            listens = re.findall(r'\blisten\s+([^;]+);', masked(body))
            if any(re.fullmatch(r'(?:\[::\]:|[0-9.]+:)?' + str(self.http_port) + r'(?:\s+(?:default_server|reuseport|ipv6only=on))*', value.strip()) for value in listens):
                if any('ssl' in value.split() for value in listens): raise ValueError('HTTP_LISTENER_IS_TLS')
                blocks.append((begin,end-1,body))
        if len(blocks) != 1: raise ValueError('UNRECOGNIZED_MAIN_HTTP_LISTENER')
        begin,end,body = blocks[0]
        include = 'include ' + str(self.location) + ';'
        if include in body:
            if body.count(include) != 1: raise ValueError('DUPLICATE_HTTP_GATE_INCLUDE')
            return source
        local = re.compile(r'location\s+/\s*\{\s*return\s+(301|308)\s+https://\$host\$request_uri;\s*\}')
        found = list(local.finditer(body))
        if not found:
            found = list(re.finditer(r'(?m)^\s*return\s+(301|308)\s+https://\$host\$request_uri;', body))
        if len(found) != 1: raise ValueError('UNRECOGNIZED_MAIN_HTTP_REDIRECT')
        self.redirect_code = int(found[0][1])
        patched = body[:found[0].start()] + include + body[found[0].end():]
        return source[:begin] + patched + source[end:]

    def apply(self):
        for path in [self.site,self.map,self.location]:
            if path.is_symlink() or path.exists() and not stat.S_ISREG(path.lstat().st_mode):
                raise ValueError('SYMLINK_ACTIVATION_CONFIGURATION')
            parent = path.parent
            while parent.is_relative_to(self.nginx_directory):
                if parent.is_symlink():raise ValueError('SYMLINK_ACTIVATION_CONFIGURATION')
                if parent==self.nginx_directory:break
                parent=parent.parent
        lock = self.root / 'acme/main-ip/deploy.lock'
        lock.parent.mkdir(parents=True, exist_ok=True)
        if lock.is_symlink(): raise ValueError('SYMLINK_ACTIVATION_LOCK')
        with lock.open('a') as held:
            os.chmod(lock, 0o600); fcntl.flock(held, fcntl.LOCK_EX)
            tuples = self.policy(); original = self.site.read_text(encoding='utf-8')
            patched = self.patch_site(original)
            old = {p: p.read_bytes() if p.exists() else None for p in [self.map,self.location,self.site]}
            if self.location.is_file() and patched == original:
                code = re.search(r'return (301|308) https://\$host\$request_uri;', self.location.read_text(encoding='utf-8'))
                if not code: raise ValueError('UNRECOGNIZED_HTTP_GATE_REDIRECT')
                self.redirect_code = int(code[1])
            desired = {self.map:self.map_text(tuples).encode(),self.location:self.location_text(getattr(self,'redirect_code',308)).encode(),self.site:patched.encode()}
            changed = [p for p,b in desired.items() if old[p] != b]
            if not changed: return {'changed':False,'entries':len(tuples)}
            meta = {p:(p.stat().st_mode & 0o777,(p.stat().st_uid,p.stat().st_gid)) if p.exists() else (0o644,None) for p in desired}
            reload_attempted = False
            try:
                for p in changed: atomic(p,desired[p],*meta[p])
                result = self.runner(['nginx','-t'])
                if getattr(result,'returncode',0): raise ValueError('NGINX_ACTIVATION_TEST_FAILED')
                reload_attempted = True
                result = self.runner(['systemctl','reload','nginx'])
                if getattr(result,'returncode',0): raise ValueError('NGINX_ACTIVATION_RELOAD_FAILED')
            except BaseException:
                for p in reversed(changed):
                    if old[p] is None:
                        if p.is_file() and p.read_bytes()==desired[p]:p.unlink()
                    else:atomic(p,old[p],*meta[p])
                if reload_attempted:
                    try:
                        self.runner(['nginx','-t'])
                        self.runner(['systemctl','reload','nginx'])
                    except Exception:
                        pass
                raise
            return {'changed':True,'entries':len(tuples)}
