"""Pinned SSH transport, remote root guards and durable handoff boundary tests."""
import hashlib
import json
import os
import pathlib
import subprocess
import tempfile
import unittest
from unittest.mock import patch

import maintenance_coordinator as coordinator
import maintenance_runtime as runtime
import signed_release as signed


class TransportTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='.horus-transport-',dir=pathlib.Path.home());self.root=pathlib.Path(self.temp.name)
        self.identity=self.root/'machine-key';self.identity.write_text('private fixture placeholder');self.identity.chmod(0o600)
        self.hosts=self.root/'known-hosts';self.hosts.write_text('pinned fixture placeholder');self.hosts.chmod(0o644)
        self.config={'host':'192.0.2.44','port':22,'role':'main','identity':str(self.identity),'known_hosts':str(self.hosts)}
        self.guard=None
        if os.name!='posix' or os.geteuid()!=0:
            self.guard=patch.object(signed,'protected_path',side_effect=lambda p,directory=False:pathlib.Path(p));self.guard.start()

    def tearDown(self):
        if self.guard:self.guard.stop()
        self.temp.cleanup()

    def remote(self,role='main'):
        return coordinator.Remote(dict(self.config,role=role))

    def document(self):
        data={role:('artifact '+role).encode() for role in signed.ARTIFACTS}
        doc={'schema':1,'kind':'horus-signed-release','repository':signed.REPOSITORY,'version':'v0.1.0-lab.15','source_commit':'a'*40,'source_sha256':'b'*64,'signing_key':'c'*64,'sequence':15,'issued_at':1800000000,'expires_at':1800003600,'from_versions':{r:['v0.1.0-lab.14'] for r in ['main','node','gui']},'compatibility':{'management_profile':'hosted-full','database_migrations':[]},'artifacts':{r:{'file':signed.ARTIFACTS[r][0],'sha256':hashlib.sha256(v).hexdigest(),'bytes':len(v)} for r,v in data.items()}}
        for r,v in data.items():(self.root/signed.ARTIFACTS[r][0]).write_bytes(v)
        (self.root/signed.MANIFEST).write_bytes(signed.canonical(doc));(self.root/signed.SIGNATURE).write_bytes(b's'*64)
        return doc

    def test_only_pinned_key_hostfile_and_direct_transport_are_used(self):
        remote=self.remote();opts=remote.options
        self.assertEqual(opts[:2],['-F','/dev/null'])
        for value in ['GlobalKnownHostsFile=/dev/null','KnownHostsCommand=none','IdentityAgent=none','ProxyCommand=none','ProxyJump=none','ControlMaster=no','ControlPath=none','CanonicalizeHostname=no','ClearAllForwardings=yes','ForwardAgent=no','ForwardX11=no','PermitLocalCommand=no','PreferredAuthentications=publickey','PasswordAuthentication=no','KbdInteractiveAuthentication=no','StrictHostKeyChecking=yes','UserKnownHostsFile='+str(self.hosts),'IdentitiesOnly=yes']:
            self.assertIn(value,opts)
        with patch.object(coordinator.subprocess,'run',return_value=subprocess.CompletedProcess([],0,'{"role":"main"}','')) as run:
            self.assertEqual(remote.python('fixture'),{'role':'main'})
        self.assertEqual(run.call_args.args[0][-1],'/usr/bin/python3 -I -')
        self.assertIn('root@192.0.2.44',run.call_args.args[0])

    def test_remote_failure_receipts_are_not_misreported_as_transport_loss(self):
        remote=self.remote()
        for state in ['failed','needs_attention']:
            with patch.object(coordinator.subprocess,'run',return_value=subprocess.CompletedProcess([],1,json.dumps({'state':state,'error':'HEALTH_FAILED'}),'')):
                self.assertEqual(remote.python('fixture')['state'],state)
        with patch.object(coordinator.subprocess,'run',return_value=subprocess.CompletedProcess([],255,'','connection closed')):
            with self.assertRaises(ConnectionError):remote.python('fixture')
        for code,body in [(1,''),(0,'not json'),(1,'{"verified":true}'),(0,'{"state":"failed","state":"succeeded"}')]:
            with patch.object(coordinator.subprocess,'run',return_value=subprocess.CompletedProcess([],code,body,'')):
                with self.assertRaisesRegex(ValueError,'INVALID_RESPONSE'):remote.python('fixture')

    def test_inspect_busy_cli_failure_is_preserved_before_identity_validation(self):
        # This is the exact nonzero JSON response from maintenance_runtime's
        # MaintenanceError handler when another process holds Executor.lock().
        remote = self.remote()
        body = json.dumps({'state': 'failed', 'error': 'MAINTENANCE_BUSY'})
        with patch.object(coordinator.subprocess, 'run', return_value=subprocess.CompletedProcess([], 1, body, '')):
            with self.assertRaisesRegex(coordinator.HostBusy, '^MAINTENANCE_BUSY$'):
                remote.inspect()

    def test_only_exact_top_level_busy_reply_is_transient_across_all_remote_calls(self):
        remote = self.remote()
        body = json.dumps({'state': 'failed', 'error': 'MAINTENANCE_BUSY'})
        with patch.object(coordinator.subprocess, 'run', return_value=subprocess.CompletedProcess([], 1, body, '')):
            for operation in ['checkpoint', 'apply', 'restore', 'status']:
                with self.subTest(operation=operation), self.assertRaises(coordinator.HostBusy):
                    remote.call(operation, 'a' * 32, release='b' * 64, checkpoint='c' * 32)
            with self.assertRaises(coordinator.HostBusy):
                remote.lease('a' * 32, True)
        for response in [{'state': 'failed', 'error': 'MAINTENANCE_BUSY', 'id': 'a' * 32},
                         {'state': 'failed', 'error': 'MAINTENANCE_BUSY', 'extra': None},
                         {'state': 'needs_attention', 'error': 'MAINTENANCE_BUSY'}]:
            with self.subTest(response=response), patch.object(
                    coordinator.subprocess, 'run', return_value=subprocess.CompletedProcess([], 1, json.dumps(response), '')):
                self.assertEqual(remote.python('fixture'), response)

    def test_role_host_and_private_identity_are_not_http_controlled_options(self):
        for extra in [{'host':'-oProxyCommand=untrusted'},{'host':'example.com'},{'host':'fe80::1%eth0'},{'port':True},{'port':'22'},{'role':'gui'}]:
            with self.assertRaises(ValueError):coordinator.Remote(dict(self.config,**extra))
        self.identity.chmod(0o644)
        with self.assertRaises(ValueError):self.remote()

    def test_ipv6_sftp_destination_is_bracketed_without_changing_ssh_host(self):
        remote=coordinator.Remote(dict(self.config,host='2001:db8::4'))
        self.assertEqual(remote.peer,'root@2001:db8::4');self.assertEqual(remote.sftp_peer,'root@[2001:db8::4]')

    def test_call_checks_remote_control_paths_before_invoking_fixed_runner(self):
        remote=self.remote('node');captured=[]
        with patch.object(remote,'python',side_effect=lambda code,timeout:captured.append(code) or {'state':'succeeded'}):
            remote.call('apply','a'*32,'b'*64,receipt={'job':'a'*32,'verified':True})
        code=captured[0];compile(code,'remote-control','exec')
        self.assertLess(code.index('control=guard('),code.index('subprocess.run(args'))
        self.assertIn('guard('+repr(coordinator.REMOTE_RUNNER)+')',code)
        self.assertIn("assert p.read_text()==data",code)
        self.assertIn('tmp.replace(p)',code);self.assertIn('os.fsync',code)
        self.assertIn("'/usr/bin/python3', '-E', '-s'",code)
        with self.assertRaises(ValueError):remote.call('apply','a'*32,receipt=['untrusted'])
        with self.assertRaises(ValueError):remote.call('apply','a'*32,receipt={'oversized':'x'*65536})

    def test_node_staging_transfers_only_its_signed_role_without_GUI_or_MAIN_payload(self):
        remote=self.remote('node');document=self.document();rid=signed.release_id(document);target='/var/lib/horus-maintenance/releases/'+rid
        with patch.object(remote,'python',side_effect=[{'directory':target},{'verified':True}]) as python,patch.object(coordinator.subprocess,'run',return_value=subprocess.CompletedProcess([],0,'','')) as run:
            remote.stage(self.root,document)
        batch=run.call_args.kwargs['input']
        for role in ['node_manifest','node_payload','bootstrap']:self.assertIn(document['artifacts'][role]['file'],batch)
        for role in ['main_payload','node_installer','gui']:self.assertNotIn(document['artifacts'][role]['file'],batch)
        self.assertIn(signed.MANIFEST,batch);self.assertIn(signed.SIGNATURE,batch)
        for call in python.call_args_list:compile(call.args[0],'remote-stage','exec');self.assertIn('control=guard(',call.args[0])


@unittest.skipUnless(os.name=='posix' and os.geteuid()==0,'Root remote guard integration')
class RemoteGuardTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='.horus-remote-guard-',dir=pathlib.Path.home());self.base=pathlib.Path(self.temp.name);self.root=self.base/'owned-root';self.root.mkdir()
        self.control=self.base/'config.json';self.runner=self.root/'deployment/maintenance_runtime.py';self.runner.parent.mkdir();self.runner.write_text('# reviewed trusted runner')
        self.state=self.base/'state';self.state.mkdir(mode=0o700);self.catalog=self.base/'catalog';self.catalog.mkdir();self.trust=self.base/'trust.json';self.trust.write_text('{}')
        self.control.write_text(json.dumps({'schema':1,'role':'node','root':str(self.root),'state':str(self.state),'catalog':str(self.catalog),'trust':str(self.trust)}));self.control.chmod(0o600)
        key=self.base/'key';key.write_text('private fixture');key.chmod(0o600);hosts=self.base/'hosts';hosts.write_text('public fixture')
        self.remote=coordinator.Remote({'host':'192.0.2.44','role':'node','identity':str(key),'known_hosts':str(hosts)})

    def tearDown(self):self.temp.cleanup()

    def preamble(self):
        with patch.object(coordinator,'REMOTE_CONFIG',str(self.control)),patch.object(coordinator,'REMOTE_RUNNER',str(self.runner)):
            code=self.remote._preamble()
        # Only the fixture's dedicated root path substitutes the product's fixed
        # /opt root; the actual POSIX guard code then executes without mocks.
        return code.replace("'/opt/horus_xc'",repr(str(self.root)))

    def test_real_root_control_guard_accepts_its_installed_files(self):
        namespace={};exec(self.preamble(),namespace);self.assertEqual(namespace['c']['role'],'node')

    def test_actual_executor_lock_busy_survives_inspect_transport_and_validation(self):
        # No installed runtime or host service is used. A real POSIX lock on
        # this private fixture makes inspect fail before any backend is read.
        executor = runtime.Executor.__new__(runtime.Executor)
        executor.state, executor.role = self.state, 'gui'
        with executor.lock():
            with self.assertRaisesRegex(runtime.MaintenanceError, '^MAINTENANCE_BUSY$') as raised:
                executor.inspect()
        body = json.dumps({'state': 'failed', 'error': str(raised.exception)})
        with patch.object(coordinator.subprocess, 'run', return_value=subprocess.CompletedProcess([], 1, body, '')):
            with self.assertRaisesRegex(coordinator.HostBusy, '^MAINTENANCE_BUSY$') as propagated:
                self.remote.inspect()
        self.assertEqual(coordinator.Coordinator.safe_error(propagated.exception), 'MAINTENANCE_BUSY')

    def test_writable_or_symlinked_remote_config_runner_and_catalog_are_refused(self):
        for path in [self.control,self.runner,self.catalog]:
            old=path.stat().st_mode&0o777;path.chmod(0o777)
            with self.assertRaises(AssertionError):exec(self.preamble(),{})
            path.chmod(old)
        original=self.control.read_text();self.control.unlink();other=self.base/'other.json';other.write_text(original);self.control.symlink_to(other)
        with self.assertRaises(AssertionError):exec(self.preamble(),{})


if __name__=='__main__':unittest.main()
