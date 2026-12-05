"""Root customer-maintenance coordinator. No credentials, paths or hooks come from HTTP."""
import argparse
import fcntl
import hashlib
import ipaddress
import json
import os
import pathlib
import re
import subprocess
import sys
import time
import urllib.parse

import signed_release as signed
from maintenance_runtime import Executor, MaintenanceError, compatibility_sequence

ID = re.compile(r'[a-f0-9]{32}\Z')
RELEASE = re.compile(r'[a-f0-9]{64}\Z')
PANEL = re.compile(r'[A-Z][A-Z0-9_]{0,23}\Z')
REMOTE_RUNNER = '/opt/horus_xc/deployment/maintenance_runtime.py'
REMOTE_CONFIG = '/etc/horus-maintenance/config.json'
ACTIVE = {'queued', 'running', 'recovering', 'needs_attention'}


class HostBusy(ValueError):
    """A top-level busy refusal without a host job receipt."""


def host_response(value):
    # The CLI's top-level lock refusal has no job envelope. A full failed job
    # or a malformed extra field must retain the normal conservative handling.
    if isinstance(value, dict) and value == {'state': 'failed', 'error': 'MAINTENANCE_BUSY'}:
        raise HostBusy('MAINTENANCE_BUSY')
    return value


def host_call(operation, *args, **kwargs):
    try:
        value = operation(*args, **kwargs)
    except MaintenanceError as error:
        if str(error) == 'MAINTENANCE_BUSY':
            raise HostBusy('MAINTENANCE_BUSY') from None
        raise
    return host_response(value)


def write(path, value):
    path = pathlib.Path(path)
    if path.is_symlink():
        raise ValueError('MAINTENANCE_CONFIGURATION')
    path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
    temporary = path.with_name('.' + path.name + '-' + str(time.time_ns()))
    try:
        with temporary.open('x') as stream:
            temporary.chmod(0o600)
            json.dump(value, stream, sort_keys=True, separators=(',', ':'))
            stream.flush()
            os.fsync(stream.fileno())
        temporary.replace(path)
        fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)
    finally:
        temporary.unlink(missing_ok=True)


def load(path):
    signed.protected_path(path)
    if pathlib.Path(path).stat().st_size > 1024 * 1024:
        raise ValueError('MAINTENANCE_CONFIGURATION')
    return json.loads(pathlib.Path(path).read_text())


class Remote:
    """SSH transport uses independent pinned hosts and root-owned machine keys."""
    def __init__(self, config):
        self.config = config
        if config.get('role') not in ['main', 'node'] or not isinstance(config.get('host'), str):
            raise ValueError('MAINTENANCE_CONFIGURATION')
        address = ipaddress.ip_address(config['host'])
        if '%' in config['host'] or type(config.get('port', 22)) is not int or not 1 <= config.get('port', 22) <= 65535:
            raise ValueError('MAINTENANCE_CONFIGURATION')
        for field in ['identity', 'known_hosts']:
            signed.protected_path(config[field])
        if pathlib.Path(config['identity']).stat().st_mode & 0o077:
            raise ValueError('MAINTENANCE_CONFIGURATION')
        # The machine key and pinned host file are the sole transport identity
        # and route. Ambient ssh_config, agents, global keys, multiplex sockets
        # and forwarding must not silently substitute a different connection.
        self.options = ['-F', '/dev/null', '-i', config['identity'], '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes',
                        '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' + config['known_hosts'],
                        '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'KnownHostsCommand=none',
                        '-o', 'IdentityAgent=none', '-o', 'PreferredAuthentications=publickey',
                        '-o', 'PasswordAuthentication=no', '-o', 'KbdInteractiveAuthentication=no',
                        '-o', 'ProxyCommand=none', '-o', 'ProxyJump=none', '-o', 'ControlMaster=no',
                        '-o', 'ControlPath=none', '-o', 'CanonicalizeHostname=no',
                        '-o', 'ClearAllForwardings=yes', '-o', 'ForwardAgent=no', '-o', 'ForwardX11=no',
                        '-o', 'PermitLocalCommand=no',
                        '-o', 'ConnectTimeout=10', '-o', 'ServerAliveInterval=10', '-o', 'ServerAliveCountMax=3']
        self.peer = 'root@' + str(address)
        self.sftp_peer = 'root@[' + str(address) + ']' if address.version == 6 else self.peer

    def python(self, code, timeout=90):
        result = subprocess.run(['ssh', *self.options, '-p', str(self.config.get('port', 22)), self.peer,
                                 '/usr/bin/python3 -I -'], input=code, text=True, capture_output=True, timeout=timeout)
        try:
            response = signed.strict_json(result.stdout.encode('utf-8'))
        except (ValueError, UnicodeError):
            if result.returncode == 255:
                raise ConnectionError('MAINTENANCE_CONNECTION') from None
            raise ValueError('MAINTENANCE_INVALID_RESPONSE') from None
        if result.returncode and response.get('state') not in ['failed', 'needs_attention']:
            raise ValueError('MAINTENANCE_INVALID_RESPONSE')
        return host_response(response)

    def _preamble(self):
        # Check installed remote control files before reading any path from
        # them or invoking Python as root. This code uses stdlib only; it does
        # not import a potentially replaced remote application module first.
        return ("import json,pathlib,subprocess,os,stat,secrets\n"
                "def guard(value,directory=False):\n"
                " p=pathlib.Path(value);assert p.is_absolute() and '..' not in p.parts\n"
                " for index,a in enumerate([p,*p.parents]):\n"
                "  s=a.lstat();assert not stat.S_ISLNK(s.st_mode) and s.st_uid==0 and s.st_mode&0o022==0\n"
                "  assert stat.S_ISDIR(s.st_mode) if index or directory else stat.S_ISREG(s.st_mode)\n"
                " return p\n"
                "def unique(pairs):\n"
                " out={}\n"
                " for key,value in pairs:\n"
                "  assert key not in out;out[key]=value\n"
                " return out\n"
                "control=guard(" + repr(REMOTE_CONFIG) + ");assert 0<control.stat().st_size<=65536\n"
                "c=json.loads(control.read_text(),object_pairs_hook=unique);assert type(c.get('schema')) is int and c['schema']==1 and c.get('role')==" + repr(self.config['role']) + "\n"
                "assert c.get('root')=='/opt/horus_xc'\n"
                "guard(c['root'],True);guard(c['state'],True);guard(c['catalog'],True);guard(c['trust'])\n"
                "guard(" + repr(REMOTE_RUNNER) + ")\n")

    def inspect(self):
        return self.call('inspect')

    def lease(self,job,active):
        if self.config['role']!='main' or not ID.fullmatch(job) or type(active) is not bool:
            raise ValueError('INVALID_MAINTENANCE_REQUEST')
        code=self._preamble()+"import hashlib\np=guard(c.get('update_state','/var/lib/xcvm-independent-updates'),True)/'maintenance-active.json';job="+repr(job)+"\n"
        code+="if p.exists() or p.is_symlink():\n guard(p);old=json.loads(p.read_text())\n if old.get('job_id')!=job:\n  print(json.dumps({'state':'failed','error':'MAINTENANCE_BUSY'}));raise SystemExit(0)\n"
        if active:
            code+="tmp=p.with_name('.'+p.name+'-'+secrets.token_hex(8));tmp.write_text(json.dumps({'schema':1,'job_id':job}));tmp.chmod(0o644);tmp.replace(p)\n"
        else:
            code+="p.unlink(missing_ok=True)\n"
        code+="print(json.dumps({'leased':"+repr(active)+"}))\n"
        result=self.python(code)
        if result.get('leased') is not active:raise ValueError('MAINTENANCE_BUSY')
        return result

    def call(self, operation, job=None, release=None, checkpoint=None, receipt=None):
        if operation not in ['inspect', 'checkpoint', 'apply', 'restore', 'status']:
            raise ValueError('INVALID_MAINTENANCE_REQUEST')
        if operation != 'inspect' and (not isinstance(job, str) or not ID.fullmatch(job)):
            raise ValueError('INVALID_MAINTENANCE_REQUEST')
        if release is not None and not RELEASE.fullmatch(release):
            raise ValueError('INVALID_MAINTENANCE_REQUEST')
        if checkpoint is not None and not ID.fullmatch(checkpoint):
            raise ValueError('INVALID_MAINTENANCE_REQUEST')
        arguments = ['/usr/bin/python3', '-E', '-s', REMOTE_RUNNER, '--config', REMOTE_CONFIG, operation]
        if job:
            arguments += ['--job', job]
        if release:
            arguments += ['--release', release]
        if checkpoint:
            arguments += ['--checkpoint', checkpoint]
        code = self._preamble()
        if receipt is not None:
            # Only the trusted SSH result from this MAIN enters the handoff.
            if not isinstance(receipt, dict):
                raise ValueError('MAINTENANCE_CHECKPOINT')
            data = json.dumps(receipt, sort_keys=True, separators=(',', ':'))
            if len(data.encode('utf-8')) > 65536:
                raise ValueError('MAINTENANCE_CHECKPOINT')
            code += "p=guard(c['state'],True)/'handoff';p.mkdir(mode=0o700,exist_ok=True);guard(p,True);assert p.stat().st_mode&0o077==0;p=p/" + repr(job + '.json') + '\ndata=' + repr(data) + "\n"
            code += "if p.exists() or p.is_symlink():\n guard(p);assert p.read_text()==data\nelse:\n tmp=p.with_name('.'+p.name+'-'+secrets.token_hex(8))\n with tmp.open('x') as f:\n  tmp.chmod(0o600);f.write(data);f.flush();os.fsync(f.fileno())\n tmp.replace(p)\n fd=os.open(p.parent,os.O_RDONLY|os.O_DIRECTORY)\n try:os.fsync(fd)\n finally:os.close(fd)\n"
            code += 'args=' + repr(arguments) + ";args+=['--main-checkpoint',str(p)]\n"
        else:
            code += 'args=' + repr(arguments) + '\n'
        code += "r=subprocess.run(args,capture_output=True,text=True,timeout=1200);print(r.stdout,end='');raise SystemExit(r.returncode)\n"
        # A repeated command uses the same durable host journal, never a new job.
        return self.python(code, 1250)

    def stage(self, directory, document):
        rid = signed.release_id(document)
        code = self._preamble() + "p=guard(c['catalog'],True)/" + repr(rid) + ";p.mkdir(mode=0o755,exist_ok=True);guard(p,True);print(json.dumps({'directory':str(p)}))"
        target = self.python(code)['directory']
        if not re.fullmatch(r'/[A-Za-z0-9_./-]+', target):
            raise ValueError('MAINTENANCE_CONFIGURATION')
        roles = {'main': ('main_manifest', 'main_payload', 'node_installer', 'bootstrap'),
                 'node': ('node_manifest', 'node_payload', 'bootstrap')}[self.config['role']]
        names = [signed.MANIFEST, signed.SIGNATURE] + [document['artifacts'][role]['file'] for role in roles]
        batch = []
        for name in names:
            source = pathlib.Path(directory) / name
            signed.protected_path(source)
            # Quoted SFTP paths accept spaces without shell evaluation.
            batch.append('put ' + json.dumps(str(source)) + ' ' + json.dumps(target + '/' + name + '.part'))
        result = subprocess.run(['sftp', *self.options, '-P', str(self.config.get('port', 22)), '-b', '-', self.sftp_peer],
                                input='\n'.join(batch) + '\n', capture_output=True, text=True, timeout=900)
        if result.returncode:
            raise ConnectionError('MAINTENANCE_CONNECTION')
        checks = {document['artifacts'][role]['file']: document['artifacts'][role]['sha256'] for role in roles}
        checks.update({n: hashlib.sha256((pathlib.Path(directory) / n).read_bytes()).hexdigest() for n in [signed.MANIFEST, signed.SIGNATURE]})
        code = self._preamble() + 'import hashlib\np=guard(pathlib.Path(c["catalog"])/' + repr(rid) + ',True);assert str(p)==' + repr(target) + ';checks=' + repr(checks) + "\nfor n,h in checks.items():\n q=guard(p/(n+'.part'));assert hashlib.sha256(q.read_bytes()).hexdigest()==h;q.chmod(0o644);q.replace(p/n)\nfd=os.open(p,os.O_RDONLY|os.O_DIRECTORY)\ntry:os.fsync(fd)\nfinally:os.close(fd)\nprint(json.dumps({'verified':True}))"
        if not self.python(code)['verified']:
            raise ValueError('MAINTENANCE_SIGNATURE')


class Coordinator:
    def __init__(self, config_path):
        self.config_path = pathlib.Path(config_path)
        self.config = load(self.config_path)
        if self.config.get('schema') != 1:
            raise ValueError('MAINTENANCE_CONFIGURATION')
        self.state = pathlib.Path(self.config['state'])
        for field in ['state', 'catalog', 'snapshots', 'app_root']:
            signed.protected_path(self.config[field], directory=True)
        signed.protected_path(self.config['trust'])
        self.job = None

    def panel(self, panel):
        if not PANEL.fullmatch(panel) or panel not in self.config['panels']:
            raise ValueError('MAINTENANCE_NOT_CONFIGURED')
        return self.config['panels'][panel]

    def authorize(self, job):
        args = [self.config['php'], str(pathlib.Path(self.config['app_root']) / 'hosted-ui/maintenance/authorize.php'),
                '--config', str(self.config_path), '--request', str(self.state / ('request-' + job['id'] + '.json'))]
        result = subprocess.run(args, capture_output=True, text=True, timeout=30,
                                env=dict(os.environ, PHP_INI_SCAN_DIR=self.config.get('php_scan_dir', ''),
                                         PHPRC=self.config.get('php_ini', '')))
        if result.returncode:
            raise PermissionError('ACCOUNT_OR_SUBSCRIPTION_REVOKED')

    def _release_stamps(self,folder,document):
        paths=[folder/signed.MANIFEST,folder/signed.SIGNATURE,pathlib.Path(self.config['trust'])]
        paths.extend(folder/value['file'] for value in document['artifacts'].values())
        result={}
        for path in paths:
            path=signed.protected_path(path);info=path.stat()
            result[str(path)]={name:getattr(info,'st_'+name) for name in ['dev','ino','size','mtime_ns','ctime_ns','mode','uid','gid']}
        return result

    def release(self, rid, *, use_status_cache=False):
        if not isinstance(rid, str) or not RELEASE.fullmatch(rid):
            raise ValueError('MAINTENANCE_SIGNATURE')
        folder = pathlib.Path(self.config['catalog']) / rid
        document = signed.verify_release(folder / signed.MANIFEST, folder / signed.SIGNATURE, self.config['trust'])
        if signed.release_id(document) != rid:
            raise ValueError('MAINTENANCE_SIGNATURE')
        # Signature, expiry and independently pinned key/revocation policy are
        # always checked. This cache saves payload I/O for display refresh only;
        # run/apply continue through the unconditional full verification below.
        cache_path=None;stamps=None
        if use_status_cache:
            directory=self.state/'release-cache'
            if not directory.exists():directory.mkdir(mode=0o700,exist_ok=True)
            signed.protected_path(directory,directory=True);cache_path=directory/(rid+'.json')
            stamps=self._release_stamps(folder,document)
            if cache_path.exists() or cache_path.is_symlink():
                try:cached=load(cache_path)
                except (ValueError,OSError):cached={}
                if cached.get('schema')==1 and cached.get('release_id')==rid and cached.get('stamps')==stamps and type(cached.get('checked_at')) is int and 0<cached['checked_at']<=int(time.time())+300:
                    self._release_checked_at=cached['checked_at'];return folder,document
        for role, value in document['artifacts'].items():
            signed.verify_artifact(document, role, folder / value['file'])
        self._release_checked_at=int(time.time())
        if cache_path is not None:
            if self._release_stamps(folder,document)!=stamps:raise ValueError('MAINTENANCE_SIGNATURE')
            write(cache_path,{'schema':1,'release_id':rid,'stamps':stamps,'checked_at':self._release_checked_at})
        return folder, document

    def targets(self, panel):
        p = self.panel(panel)
        gui = Executor(load(p['gui_config']))
        if gui.config.get('panel_id')!=panel or gui.config.get('main_instance')!=p['main_instance']:
            raise ValueError('MAINTENANCE_TARGET_CHANGED')
        return [('main', Remote(dict(p['main'], role='main')))] + [('node:' + str(n['id']), Remote(dict(n, role='node'))) for n in p.get('nodes', [])] + [('gui', gui)]

    def route_digest(self,panel):
        value=self.panel(panel)
        fingerprints={str(t[field]):hashlib.sha256(pathlib.Path(t[field]).read_bytes()).hexdigest()
                      for t in [value['main'],*value.get('nodes',[])] for field in ['identity','known_hosts']}
        record={'targets':value,'GUI':load(value['gui_config']),'pins':fingerprints}
        return hashlib.sha256(json.dumps(record,sort_keys=True,separators=(',',':')).encode()).hexdigest()

    def save(self, **values):
        self.job.update(values, updated_at=int(time.time()))
        write(self.state / 'runs' / (self.job['id'] + '.json'), self.job)

    def public_current(self, inspected):
        main, gui = inspected['main'], inspected['gui']
        return {'main': {'version': main.get('version'), 'status': 'ready'},
                'ui': {'version': gui.get('version'), 'status': 'ready'},
                'nodes': [{'id': int(name.split(':')[1]), 'name': name, 'version': data.get('version'), 'status': 'ready'}
                          for name, data in inspected.items() if name.startswith('node:')]}

    @staticmethod
    def release_installed(document, release_id, inspected):
        """Presentation evidence only; never authorize applying a release.

        Equal version labels alone cannot distinguish a completed update from
        partial work or rollback. Every actual target must retain the exact
        signed-release ledger and a successful receipt for that component.
        """
        if not inspected:
            return False
        for name, current in inspected.items():
            role = 'node' if name.startswith('node:') else name
            if (current.get('version') != document['version']
                    or type(current.get('sequence')) is not int
                    or current['sequence'] != document['sequence']
                    or current.get('highwater_release_id') != release_id):
                return False
            jobs = current.get('jobs')
            if (not isinstance(jobs, list) or any(not isinstance(job, dict) for job in jobs)
                    or any(job.get('state') in ACTIVE or job.get('needs_attention') is True for job in jobs)):
                return False
            if not any(isinstance(job.get('id'), str) and ID.fullmatch(job['id'])
                       and job.get('role') == role and job.get('operation') == 'update'
                       and job.get('release_id') == release_id and job.get('version') == document['version']
                       and job.get('state') == 'succeeded' and job.get('signed') is True
                       and job.get('rollback') is False and job.get('needs_attention') is False
                       and job.get('error') in (None, '') for job in jobs):
                return False
        return True

    @staticmethod
    def inspect_response(value):
        # The remote CLI returns a failed receipt when the executor's lock is
        # held. It is an operation result, not an inventory with a new identity.
        # Apply this boundary to local GUI results too, before comparing pins.
        value = host_response(value)
        if not isinstance(value, dict):
            raise ValueError('MAINTENANCE_INVALID_RESPONSE')
        if 'state' in value or 'error' in value:
            error = value.get('error')
            if value.get('state') in ['failed', 'needs_attention'] and isinstance(error, str) and re.fullmatch(r'[A-Z][A-Z0-9_]{0,95}', error):
                raise ValueError(error)
            raise ValueError('MAINTENANCE_INVALID_RESPONSE')
        return value

    def inspect(self, panel):
        inspected = {name: self.inspect_response(host_call(target.inspect)) for name, target in self.targets(panel)}
        expected = self.panel(panel)
        main = inspected['main']
        if main.get('main_instance') != expected['main_instance']:
            raise ValueError('MAIN_IDENTITY_CHANGED')
        gui=inspected['gui']
        if gui.get('panel_id')!=panel or gui.get('scope')!='tenant' or gui.get('main_instance')!=expected['main_instance'] or gui.get('root')!='/opt/horus-ui/tenants/'+panel+'/app':
            raise ValueError('MAINTENANCE_TARGET_CHANGED')
        nodes = main.get('nodes', [])
        eligible = {int(n.get('server_id', n.get('id', 0))) for n in nodes if n.get('enabled', True)}
        configured = {int(n['id']) for n in expected.get('nodes', [])}
        if eligible != configured:
            raise ValueError('MAINTENANCE_NODE_NOT_CONFIGURED')
        for node in expected.get('nodes', []):
            data = inspected['node:' + str(node['id'])]
            inventory=next(n for n in nodes if int(n.get('server_id',n.get('id',0)))==int(node['id']))
            if int(data.get('server_id', 0)) != int(node['id']) or data.get('node_instance') != node['node_instance'] or data.get('main_instance')!=expected['main_instance'] or data.get('node_uuid')!=inventory.get('node_uuid') or data.get('panel_sign_fingerprint')!=main.get('panel_sign_fingerprint'):
                raise ValueError('NODE_IDENTITY_CHANGED')
        return inspected

    def refresh(self, panel):
        view = {'enabled': True, 'paired': True, 'current': {'main': None, 'ui': None, 'nodes': []}, 'release': None, 'checkpoints': []}
        try:
            inspected = self.inspect(panel)
            view['current'] = self.public_current(inspected)
            index = load(pathlib.Path(self.config['catalog']) / 'current.json')
            rid = index['release_id']
            _, doc = self.release(rid,use_status_cache=True)
            compatible = True
            for name, current in inspected.items():
                role = 'node' if name.startswith('node:') else name
                try:
                    signed.assert_compatible(doc, role, current['version'], compatibility_sequence(doc,current))
                except ValueError:
                    compatible = False
            view['release'] = {'id': rid, 'version': doc['version'], 'signed': True, 'compatible': compatible,
                               'installed': self.release_installed(doc, rid, inspected),
                               'source_commit': doc['source_commit'], 'created_at': doc['issued_at'],
                               'checked_at':self._release_checked_at,
                               'components': [{'role': role, 'version': doc['version']} for role in ['main', 'node', 'gui']]}
            for path in sorted((self.state / 'runs').glob('*.json'), key=lambda p: p.stat().st_mtime, reverse=True):
                j = load(path)
                if j.get('panel') == panel and j.get('state') == 'succeeded' and j.get('operation') == 'update':
                    view['checkpoints'].append({'id': j['id'], 'created_at': j['created'], 'version': j.get('previous_version', ''),
                                                'verified': True, 'restorable': j.get('id') == self.latest_applied(panel),
                                                'backup_location': 'main', 'scope': 'software'})
            view['checkpoints'] = view['checkpoints'][:12]
        except Exception as error:
            view['error'] = self.safe_error(error)
        write(self.state / 'views' / (panel + '.json'), view)
        return view

    def latest_applied(self, panel):
        p = self.state / 'active' / (panel + '.json')
        return load(p).get('job_id') if p.exists() else None

    @staticmethod
    def safe_error(error):
        allowed = {'MAIN_IDENTITY_CHANGED', 'NODE_IDENTITY_CHANGED', 'MAINTENANCE_NODE_NOT_CONFIGURED',
                   'MAINTENANCE_CONFIGURATION', 'MAINTENANCE_CONNECTION', 'MAINTENANCE_SIGNATURE',
                   'ACCOUNT_OR_SUBSCRIPTION_REVOKED', 'MAINTENANCE_CHECKPOINT', 'MAINTENANCE_NOT_CONFIGURED','MAINTENANCE_TARGET_CHANGED',
                   'MAINTENANCE_BUSY', 'MAINTENANCE_INVALID_RESPONSE'}
        text = str(error)
        if text in allowed:
            return text
        if isinstance(error, (ConnectionError, subprocess.TimeoutExpired)):
            return 'MAINTENANCE_CONNECTION'
        if isinstance(error, PermissionError):
            return 'ACCOUNT_OR_SUBSCRIPTION_REVOKED'
        return 'MAINTENANCE_FAILED'

    def invoke(self, name, target, operation, job_id, *, rid=None, checkpoint=None, receipt=None):
        if isinstance(target, Remote):
            for attempt in range(2):
                try:
                    return host_call(target.call, operation, job_id, rid, checkpoint, receipt)
                except (ConnectionError, subprocess.TimeoutExpired):
                    if attempt:
                        raise
        if operation == 'apply':
            return host_call(target.apply, job_id, rid, main_checkpoint=receipt)
        if operation == 'restore':
            return host_call(target.restore, job_id, checkpoint, main_checkpoint=receipt)
        raise ValueError('INVALID_MAINTENANCE_REQUEST')

    @staticmethod
    def receipt_matches(answer, name, operation, job_id, target):
        field = 'release_id' if operation == 'update' else 'restore_checkpoint_id'
        return (isinstance(answer, dict) and answer.get('id') == job_id
                and answer.get('role') == ('node' if name.startswith('node:') else name)
                and answer.get('operation') == operation and answer.get(field) == target)

    def failed_host(self, name, answer):
        operation = self.job['operation']
        target = self.job.get('release_id' if operation == 'update' else 'checkpoint_id')
        matches = self.receipt_matches(answer, name, operation, self.job['id'], target)
        if (matches and answer.get('state') == 'failed' and answer.get('needs_attention') is False
                and answer.get('rollback') is True):
            self.save(inflight=None, uncertain_target=None, host_auto_rollback=True)
        elif (matches and answer.get('state') == 'failed' and answer.get('needs_attention') is False
              and answer.get('rollback') is False and answer.get('unchanged') is True
              and answer.get('mutation_started') is False):
            self.save(inflight=None, uncertain_target=None,
                      unchanged_targets=list(dict.fromkeys(self.job.get('unchanged_targets', []) + [name])))
        else:
            self.save(uncertain_target=name)
        raise ValueError('MAINTENANCE_FAILED')

    def reconcile(self, targets):
        """Reconcile a lost reply using the host's journal before auth/new writes."""
        inflight = self.job.get('inflight')
        if not inflight:
            return
        target = dict(targets)[inflight]
        answer = (host_call(target.call, 'status', self.job['id']) if isinstance(target, Remote)
                  else host_call(target.status, self.job['id']))
        state = answer.get('state')
        if answer.get('error') == 'MAINTENANCE_JOB_NOT_FOUND':
            # Retry the same operation if authorized. Absence alone is not an
            # explicit nonmutation receipt if another failure requires rollback.
            return
        if state == 'succeeded' and answer.get('operation') != 'checkpoint':
            target_id = self.job.get('release_id' if self.job['operation'] == 'update' else 'checkpoint_id')
            if not self.receipt_matches(answer, inflight, self.job['operation'], self.job['id'], target_id):
                self.failed_host(inflight, answer)
            self.save(completed=list(dict.fromkeys(self.job['completed'] + [inflight])), inflight=None)
        elif state in ['failed', 'needs_attention']:
            self.failed_host(inflight, answer)
        # A running host journal is resumed through the same operation/id. Its
        # executor recovers the checkpoint rather than launching a second update.

    def rollback(self, targets, receipt):
        names = self.job.get('rollback_targets', [])
        done = self.job.get('rolled_back', [])
        failed = []
        for name, target in reversed(targets):
            if name not in names or name in done:
                continue
            rollback_id = hashlib.sha256((self.job['id'] + ':rollback:' + name).encode()).hexdigest()[:32]
            answer = self.invoke(name, target, 'restore', rollback_id, checkpoint=self.job['id'],
                                 receipt=None if name == 'main' else receipt)
            if (not self.receipt_matches(answer, name, 'restore', rollback_id, self.job['id'])
                    or answer.get('state') != 'succeeded'):
                # A failed restore never counts as completed rollback, even if
                # the original journal lacks a checkpoint or reports no error.
                failed.append(name)
                self.save(rollback_failed_targets=failed)
                continue
            done = done + [name]
            self.save(rolled_back=done, inflight=None)
        if failed:
            self.save(state='needs_attention', phase='needs_attention', rollback=False)
            return
        self.save(state='failed', phase='failed', rollback=bool(names) or self.job.get('host_auto_rollback', False), rollback_required=False)

    def run(self, request):
        job = load(request)
        if not ID.fullmatch(job.get('id', '')) or not PANEL.fullmatch(job.get('panel', '')) or job.get('operation') not in ['update', 'restore']:
            raise ValueError('INVALID_MAINTENANCE_REQUEST')
        expected_request = self.state / ('request-' + job['id'] + '.json')
        if pathlib.Path(request) != expected_request:
            raise ValueError('INVALID_MAINTENANCE_REQUEST')
        lock = (self.state / ('panel-' + job['panel'] + '.lock')).open('a')
        try:
            os.chmod(lock.name, 0o600)
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            return self._run_locked(job)
        finally:
            lock.close()

    def _run_locked(self, job):
        fields=['id','panel','operation','actor','actor_version','main_url','binding_revision','release_id' if job['operation']=='update' else 'checkpoint_id']
        request_digest=hashlib.sha256(json.dumps({k:job[k] for k in fields},sort_keys=True,separators=(',',':')).encode()).hexdigest()
        output = self.state / 'runs' / (job['id'] + '.json')
        if output.exists():
            previous = load(output)
            if previous.get('request_digest')!=request_digest:
                raise ValueError('IDEMPOTENCY_CONFLICT')
            if previous['state'] in ['succeeded', 'failed', 'needs_attention']:
                if previous['state']=='succeeded' and previous.get('error') is not None:
                    self.job=previous;self.save(error=None,retry_at=0);return self.job
                return previous
            self.job = previous
        else:
            self.job = {k: job[k] for k in ['id', 'panel', 'operation', 'actor', 'actor_version', 'main_url', 'binding_revision']}
            self.save(state='running', phase='verifying', created=int(time.time()), request_id=job['id'],
                      progress={'completed': 0, 'total': 4}, completed=[], rollback=False,request_digest=request_digest)
        targets = self.targets(job['panel'])
        routing=self.route_digest(job['panel'])
        if urllib.parse.urlsplit(job['main_url']).hostname!=self.panel(job['panel'])['main']['host'] or self.job.get('route_digest',routing)!=routing:
            self.save(state='needs_attention',phase='needs_attention',error='MAINTENANCE_TARGET_CHANGED');return self.job
        self.save(route_digest=routing)
        receipt = self.job.get('main_checkpoint')
        lease_released=False
        try:
            if self.job.get('phase')=='releasing':
                host_call(targets[0][1].lease,job['id'],False)
                lease_released=True
                terminal=self.job['terminal_state'];self.save(state=terminal,phase='completed' if terminal=='succeeded' else 'failed',error=None if terminal=='succeeded' else self.job.get('terminal_error',self.job.get('error')),retry_at=0);return self.job
            if self.job.get('rollback_required'):
                self.rollback(targets, receipt)
                return self.job
            self.reconcile(targets)
            self.authorize(job)
            host_call(targets[0][1].lease,job['id'],True)
            self.save(state='running',error=None,retry_at=0)
            if job['operation'] == 'update':
                rid = job['release_id']
                directory, doc = self.release(rid)
                self.save(release_id=rid)
                # Fresh jobs check every target before taking a backup or making changes.
                if not self.job.get('preflight_complete'):
                    current = self.inspect(job['panel'])
                    for name, item in current.items():
                        signed.assert_compatible(doc, 'node' if name.startswith('node:') else name, item['version'], compatibility_sequence(doc,item))
                    self.save(previous_version=current['main']['version'], preflight_complete=True)
                self.save(phase='backing_up')
                receipt = receipt or host_call(targets[0][1].call, 'checkpoint', job['id'])['main_checkpoint']
                if not receipt.get('verified') or receipt['main_instance'] != self.panel(job['panel'])['main_instance']:
                    raise ValueError('MAINTENANCE_CHECKPOINT')
                self.save(main_checkpoint=receipt, backup={'location': 'main', 'verified': True})
                for index, (name, target) in enumerate(targets):
                    self.authorize(job)
                    if name in self.job['completed']:
                        continue
                    self.save(phase='updating_nodes' if name.startswith('node:') else 'updating_' + ('ui' if name == 'gui' else 'main'),
                              inflight=name, progress={'completed': index, 'total': len(targets)})
                    if isinstance(target, Remote):
                        host_call(target.stage, directory, doc)
                    answer = self.invoke(name, target, 'apply', job['id'], rid=rid, receipt=None if name == 'main' else receipt)
                    if answer.get('state') != 'succeeded':
                        self.failed_host(name, answer)
                    self.save(completed=self.job['completed'] + [name], inflight=None)
                self.authorize(job)
                self.save(phase='health')
                current = self.inspect(job['panel'])
                if any(v.get('version') != doc['version'] for v in current.values()):
                    raise ValueError('MAINTENANCE_FAILED')
                write(self.state / 'active' / (job['panel'] + '.json'), {'job_id': job['id'], 'release_id': rid})
            else:
                checkpoint = job['checkpoint_id']
                if self.latest_applied(job['panel']) != checkpoint:
                    raise ValueError('MAINTENANCE_CHECKPOINT')
                original = load(self.state / 'runs' / (checkpoint + '.json'))
                if original.get('panel') != job['panel'] or original.get('state') != 'succeeded' or original.get('operation') != 'update':
                    raise ValueError('MAINTENANCE_CHECKPOINT')
                self.save(phase='backing_up', checkpoint_id=checkpoint)
                receipt = receipt or host_call(targets[0][1].call, 'checkpoint', job['id'])['main_checkpoint']
                self.save(main_checkpoint=receipt, backup={'location': 'main', 'verified': True})
                for name, target in reversed(targets):
                    self.authorize(job)
                    if name in self.job['completed']:
                        continue
                    self.save(phase='restoring', inflight=name)
                    answer = self.invoke(name, target, 'restore', job['id'], checkpoint=checkpoint,
                                         receipt=None if name == 'main' else receipt)
                    if answer.get('state') != 'succeeded':
                        self.failed_host(name, answer)
                    self.save(completed=self.job['completed'] + [name], inflight=None)
                write(self.state / 'active' / (job['panel'] + '.json'), {'job_id': None, 'restored_from': checkpoint})
            self.save(state='succeeded', phase='completed', inflight=None, error=None,retry_at=0,progress={'completed': len(targets), 'total': len(targets)})
        except (ConnectionError, subprocess.TimeoutExpired, HostBusy) as error:
            # BUSY refused this attempt before an operation receipt; network
            # loss leaves its outcome unknown. Preserve request/inflight/lease,
            # resume the same host journal and leave its high-water unchanged.
            self.save(state='recovering', error=self.safe_error(error), retry_at=int(time.time()) + 15)
        except Exception as error:
            names=list(self.job['completed'])
            if self.job.get('inflight') or self.job.get('uncertain_target'):
                names.append(self.job.get('inflight') or self.job['uncertain_target'])
            self.save(phase='rolling_back', error=self.safe_error(error), rollback_required=True,
                      rollback_targets=list(dict.fromkeys(names)))
            try:
                self.rollback(targets, receipt)
            except (ConnectionError, subprocess.TimeoutExpired, HostBusy) as recovery_error:
                self.save(state='recovering', phase='rolling_back', error=self.safe_error(recovery_error), retry_at=int(time.time())+15)
            except Exception:
                self.save(state='needs_attention', phase='needs_attention', rollback=False)
        finally:
            if self.job.get('state') in ['succeeded','failed'] and not lease_released:
                try:host_call(targets[0][1].lease,job['id'],False)
                except (ConnectionError,subprocess.TimeoutExpired,HostBusy) as error:self.save(terminal_state=self.job['state'],terminal_error=self.job.get('error'),state='recovering',phase='releasing',error=self.safe_error(error),retry_at=int(time.time())+15)
                except Exception:self.save(state='needs_attention',phase='needs_attention',error='MAINTENANCE_BUSY')
            self.refresh(job['panel'])
        return self.job


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=pathlib.Path, required=True)
    commands = parser.add_subparsers(dest='operation', required=True)
    refresh = commands.add_parser('refresh')
    refresh.add_argument('--panel', required=True)
    run = commands.add_parser('run')
    run.add_argument('--request', type=pathlib.Path, required=True)
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise SystemExit('Root maintenance worker required')
    try:
        worker = Coordinator(args.config)
        result = worker.refresh(args.panel) if args.operation == 'refresh' else worker.run(args.request)
        # Full journals stay private. CLI output is a compact receipt, not credentials.
        print(json.dumps({k: result[k] for k in ['id', 'state', 'phase', 'error'] if k in result}))
    except Exception:
        print(json.dumps({'state': 'failed', 'error': 'MAINTENANCE_WORKER_FAILED'}))
        raise SystemExit(1)


if __name__ == '__main__':
    main()
