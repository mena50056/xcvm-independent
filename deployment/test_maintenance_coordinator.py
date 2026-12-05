"""Durable multi-host maintenance tests with real signatures and root state.

Only remote host operations are faked. The coordinator uses its actual release
verification, request path checks, journal writes, authorization subprocess,
reconciliation and rollback state machine. No live server is contacted.
"""
import hashlib
import contextlib
import io
import json
import os
import pathlib
import shutil
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

import build_signed_release as builder
import maintenance_coordinator as coordinator
import signed_release as signed
from maintenance_runtime import MaintenanceError


class Host:
    def __init__(self, directory, role, nodes=None):
        self.directory, self.role, self.nodes = directory, role, nodes or []
        directory.mkdir(mode=0o700)
        self.version = 'v0.1.0-lab.14'
        self.sequence = 0
        self.highwater_release_id = None
        self.applies = self.restores = self.backups = 0
        self.checkpoints, self.jobs, self.drop = {}, {}, {}
        self.failed_apply = self.failed_restore = None
        self.prepare_receipt_overrides = {}
        self.restore_attempts = 0
        self.on_apply = None
        self.leased_job = None
        self.always_unknown = False
        self.inspect_extra = {}
        self.customer = {'lines': ['existing subscriber'], 'streams': ['existing channel']}

    def save(self):
        coordinator.write(self.directory / 'host.json', {'version': self.version, 'sequence': self.sequence,
                          'jobs': self.jobs, 'checkpoints': self.checkpoints, 'customer': self.customer,
                          'leased_job': self.leased_job, 'highwater_release_id': self.highwater_release_id})

    def inspect(self):
        result = {'version': self.version, 'sequence': self.sequence, 'main_instance': 'b' * 64,
                  'identity': ('b' if self.role == 'main' else 'c') * 64, 'nodes': self.nodes,
                  'highwater_release_id': self.highwater_release_id, 'jobs': list(self.jobs.values())}
        if self.role == 'node':
            result.update(server_id=2, node_instance='c' * 64, node_uuid='owned-node', enrolled=True)
        if self.role == 'gui':
            result.update(panel_id='TEST', scope='tenant', root='/opt/horus-ui/tenants/TEST/app')
        result['panel_sign_fingerprint'] = 'd' * 64
        result.update(self.inspect_extra)
        return result

    def receipt(self, job):
        return {'main_instance': 'b' * 64, 'checkpoint_id': job, 'job_id': job,
                'sql_sha256': 'a' * 64, 'verified': True, 'sql_file': '/main/private-backup.sql'}

    def checkpoint(self, job):
        if job not in self.checkpoints:
            self.backups += 1
            self.checkpoints[job] = self.version
            self.jobs[job] = {'id': job, 'state': 'succeeded', 'phase': 'succeeded', 'operation': 'checkpoint',
                              'checkpoint_id': job, 'main_checkpoint': self.receipt(job), 'rollback': False}
            self.save()
        return self.jobs[job]

    def status(self, job):
        if self.always_unknown:
            raise ConnectionError('MAINTENANCE_CONNECTION')
        return self.jobs.get(job, {'state': 'failed', 'phase': 'failed', 'error': 'MAINTENANCE_JOB_NOT_FOUND'})

    def apply(self, job, rid, receipt=None):
        old = self.jobs.get(job)
        if old and old.get('operation') == 'update':
            result = old
        elif self.failed_apply == 'prepare':
            result = {'id': job, 'role': self.role, 'operation': 'update', 'release_id': rid,
                      'state': 'failed', 'phase': 'failed', 'error': 'MAINTENANCE_FAILED',
                      'rollback': False, 'needs_attention': False, 'mutation_started': False, 'unchanged': True}
            result.update(self.prepare_receipt_overrides)
            self.jobs[job] = result
            self.save()
        else:
            self.checkpoints.setdefault(job, self.version)
            self.version, self.sequence = 'v0.1.0-lab.15', 15
            self.highwater_release_id = rid
            self.applies += 1
            result = {'id': job, 'role': self.role, 'operation': 'update', 'release_id': rid,
                      'state': 'succeeded', 'phase': 'succeeded', 'mutation_started': True,
                      'checkpoint_id': job, 'version': self.version, 'rollback': False, 'needs_attention': False,
                      'signed': True}
            if self.failed_apply:
                result['state'] = 'failed' if self.failed_apply == 'rollback' else 'needs_attention'
                result['phase'] = 'failed'
                if self.failed_apply == 'rollback':
                    self.version = self.checkpoints[job]
                    result['rollback'] = True
                else:
                    result['needs_attention'] = True
            self.jobs[job] = result
            self.save()
            if self.on_apply:
                self.on_apply()
        if self.drop.get('apply', 0):
            self.drop['apply'] -= 1
            raise ConnectionError('MAINTENANCE_CONNECTION')
        return dict(result)

    def restore(self, job, checkpoint, receipt=None):
        self.restore_attempts += 1
        if job in self.jobs and self.jobs[job].get('operation') == 'restore':
            result = self.jobs[job]
        elif checkpoint not in self.checkpoints:
            result = {'id': job, 'role': self.role, 'state': 'failed', 'phase': 'failed', 'operation': 'restore',
                      'restore_checkpoint_id': checkpoint, 'error': 'CHECKPOINT_NOT_FOUND', 'needs_attention': False,
                      'rollback': False, 'mutation_started': False, 'unchanged': True}
        else:
            self.checkpoints.setdefault(job, self.version)
            before = self.version
            self.version = self.checkpoints[checkpoint]
            self.restores += 1
            result = {'id': job, 'role': self.role, 'operation': 'restore', 'state': 'succeeded', 'phase': 'succeeded',
                      'version': self.version, 'checkpoint_id': job, 'restore_checkpoint_id': checkpoint,
                      'rollback': False, 'needs_attention': False, 'mutation_started': True}
            if self.failed_restore:
                result['state'] = 'failed' if self.failed_restore == 'rollback' else 'needs_attention'
                result['phase'] = 'failed'
                if self.failed_restore == 'rollback':
                    self.version = before
                    result['rollback'] = True
                    self.failed_restore = None
                else:
                    result['needs_attention'] = True
            self.jobs[job] = result
            self.save()
        if self.drop.get('restore', 0):
            self.drop['restore'] -= 1
            raise ConnectionError('MAINTENANCE_CONNECTION')
        return dict(result)


class FakeRemote:
    hosts = {}
    def __init__(self, config):
        self.config = config
        self.host = self.hosts[config['host']]

    def inspect(self):
        return self.host.inspect()

    def stage(self, directory, document):
        # The actual coordinator has already verified every source artifact.
        self.staged_release = signed.release_id(document)

    def lease(self, job, active):
        if self.host.role != 'main':
            raise AssertionError('Only MAIN owns the transaction lease')
        if self.host.leased_job not in (None, job):
            raise ValueError('MAINTENANCE_BUSY')
        if not active and self.host.drop.get('lease_release', 0):
            self.host.drop['lease_release'] -= 1
            raise ConnectionError('MAINTENANCE_CONNECTION')
        self.host.leased_job = job if active else None
        self.host.save()
        return {'leased': active}

    def call(self, operation, job=None, release=None, checkpoint=None, receipt=None):
        if operation == 'inspect':
            return self.inspect()
        if operation == 'status':
            return self.host.status(job)
        if operation == 'checkpoint':
            return self.host.checkpoint(job)
        if operation == 'apply':
            return self.host.apply(job, release, receipt)
        return self.host.restore(job, checkpoint, receipt)


class FakeLocal:
    host = None
    def __init__(self, config):
        self.config = config

    def inspect(self):
        return self.host.inspect()

    def apply(self, job, rid, main_checkpoint=None):
        return self.host.apply(job, rid, main_checkpoint)

    def restore(self, job, checkpoint, main_checkpoint=None):
        return self.host.restore(job, checkpoint, main_checkpoint)

    def status(self, job):
        return self.host.status(job)


@unittest.skipUnless(hasattr(os, 'geteuid') and os.geteuid() == 0 and shutil.which('php'),
                     'Root protected-state and real PHP authorization tests')
class CoordinatorTests(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='horus-coordinator-test-', dir='/root')
        self.addCleanup(self.temporary.cleanup)
        self.base = pathlib.Path(self.temporary.name)
        self.state, self.catalog, self.snapshots, self.app = [self.base / n for n in ['state', 'catalog', 'snapshots', 'app']]
        for p in [self.state, self.catalog, self.snapshots, self.app]:
            p.mkdir(mode=0o700)
        for n in ['runs', 'active', 'views']:
            (self.state / n).mkdir(mode=0o700)
        key, public, self.trust = [self.base / n for n in ['signing.key', 'signing.pub', 'trust.json']]
        now = int(time.time())
        builder.generate_key(key, public, self.trust, now - 30, now + 86400)
        stage = self.catalog / 'candidate'
        stage.mkdir(mode=0o700)
        artifacts = {}
        for role, (name, _) in signed.ARTIFACTS.items():
            p = stage / name
            p.write_bytes(('verified ' + role).encode())
            p.chmod(0o600)
            artifacts[role] = {'file': name, 'sha256': hashlib.sha256(p.read_bytes()).hexdigest(), 'bytes': p.stat().st_size}
        doc = {'schema': 1, 'kind': 'horus-signed-release', 'repository': signed.REPOSITORY, 'version': 'v0.1.0-lab.15',
               'source_commit': 'd' * 40, 'source_sha256': 'e' * 64,
               'signing_key': next(iter(json.loads(self.trust.read_text())['keys'])), 'sequence': 15,
               'issued_at': now - 1, 'expires_at': now + 3600,
               'from_versions': {r: ['v0.1.0-lab.14'] for r in ['main', 'node', 'gui']},
               'compatibility': {'management_profile': 'hosted-full', 'database_migrations': []}, 'artifacts': artifacts}
        builder.sign_document(doc, key, stage / signed.MANIFEST, stage / signed.SIGNATURE)
        self.rid = signed.release_id(doc)
        stage.rename(self.catalog / self.rid)
        coordinator.write(self.catalog / 'current.json', {'release_id': self.rid})
        self.main = Host(self.base / 'main-host', 'main', [{'server_id': 2, 'enabled': True, 'node_uuid': 'owned-node'}])
        self.node = Host(self.base / 'node-host', 'node')
        self.gui = Host(self.base / 'gui-host', 'gui')
        self.hosts = [self.main, self.node, self.gui]
        FakeRemote.hosts = {'192.0.2.10': self.main, '192.0.2.11': self.node}
        FakeLocal.host = self.gui
        self.patch_remote = patch.object(coordinator, 'Remote', FakeRemote)
        self.patch_local = patch.object(coordinator, 'Executor', FakeLocal)
        self.patch_remote.start(); self.patch_local.start()
        self.addCleanup(self.patch_remote.stop); self.addCleanup(self.patch_local.stop)
        gui_config = self.base / 'gui-config.json'
        coordinator.write(gui_config, {'role': 'gui', 'panel_id': 'TEST', 'main_instance': 'b' * 64})
        self.ssh_identity, self.known_hosts = self.base / 'ssh-machine-key', self.base / 'known_hosts'
        for p, content in [(self.ssh_identity, 'test machine identity'), (self.known_hosts, 'independently pinned QA host')]:
            p.write_text(content)
            p.chmod(0o600)
        transport = {'identity': str(self.ssh_identity), 'known_hosts': str(self.known_hosts)}
        self.config = self.base / 'coordinator.json'
        config = {'schema': 1, 'state': str(self.state), 'catalog': str(self.catalog), 'snapshots': str(self.snapshots),
                  'app_root': str(self.app), 'trust': str(self.trust), 'php': shutil.which('php'),
                  'panels': {'TEST': {'main_instance': 'b' * 64, 'gui_config': str(gui_config),
                                      'main': dict(transport, host='192.0.2.10'),
                                      'nodes': [dict(transport, id=2, host='192.0.2.11', node_instance='c' * 64)]}}}
        coordinator.write(self.config, config)
        authorize = self.app / 'hosted-ui/maintenance/authorize.php'
        authorize.parent.mkdir(parents=True)
        # A real root-selected authorization subprocess reads the same private
        # request and revocation state; no network authorization is stubbed away.
        authorize.write_text("<?php $a=getopt('', ['config:','request:']);$c=json_decode(file_get_contents($a['config']),true);$r=json_decode(file_get_contents($a['request']),true);if(is_file($c['state'].'/revoked')||($r['actor']??null)!=='admin'||($r['actor_version']??null)!=='v1')exit(1);echo '{}';")
        authorize.chmod(0o600)
        self.worker = coordinator.Coordinator(self.config)
        self.job = '1' * 32

    def request(self, job=None, operation='update', **extra):
        value = {'id': job or self.job, 'panel': 'TEST', 'operation': operation,
                 'actor': 'admin', 'actor_version': 'v1', 'main_url': 'https://192.0.2.10', 'binding_revision': 1}
        value.update({'release_id': self.rid} if operation == 'update' else {'checkpoint_id': self.job})
        value.update(extra)
        p = self.state / ('request-' + value['id'] + '.json')
        coordinator.write(p, value)
        return p

    def versions(self):
        return [h.version for h in self.hosts]

    def test_success_updates_all_hosts_and_publishes_safe_status(self):
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        self.assertEqual(self.worker.latest_applied('TEST'), self.job)
        view = coordinator.load(self.state / 'views/TEST.json')
        self.assertNotIn('sql_file', json.dumps(view))
        self.assertEqual(len(view['checkpoints']), 1)
        self.assertTrue(view['checkpoints'][0]['restorable'])
        self.assertIsNone(self.main.leased_job)

    def test_disconnect_after_main_commit_reconciles_without_rechecking_old_version(self):
        self.main.drop['apply'] = 2
        request = self.request()
        result = self.worker.run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['error'],'MAINTENANCE_CONNECTION')
        self.assertEqual(result['inflight'], 'main')
        self.assertEqual(self.main.applies, 1)
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        self.assertEqual(self.main.applies, 1)
        self.assertIsNone(result.get('error'));self.assertEqual(result.get('retry_at'),0)

    def test_busy_main_after_checkpoint_keeps_lease_and_resumes_same_job_without_rebackup(self):
        request = self.request()
        original = self.main.apply
        busy = [True]
        def apply(*args, **kwargs):
            if busy:
                busy.pop()
                return {'state': 'failed', 'error': 'MAINTENANCE_BUSY'}
            return original(*args, **kwargs)
        with patch.object(self.main, 'apply', side_effect=apply):
            result = self.worker.run(request)
            self.assertEqual(result['state'], 'recovering')
            self.assertEqual(result['error'], 'MAINTENANCE_BUSY')
            self.assertEqual(result['inflight'], 'main')
            self.assertEqual(result['completed'], [])
            self.assertEqual(self.main.jobs[self.job]['operation'], 'checkpoint')
            self.assertFalse(result['rollback'])
            self.assertNotIn('rollback_required', result)
            self.assertEqual(self.main.leased_job, self.job)
            self.assertEqual(self.main.backups, 1)
            self.assertEqual([h.restore_attempts for h in self.hosts], [0, 0, 0])
            result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.main.backups, 1)
        self.assertEqual([h.applies for h in self.hosts], [1, 1, 1])
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        self.assertIsNone(self.main.leased_job)

    def test_busy_direct_checkpoint_is_transient_before_any_backup_or_mutation(self):
        request = self.request()
        with patch.object(self.main, 'checkpoint', return_value={'state': 'failed', 'error': 'MAINTENANCE_BUSY'}):
            result = self.worker.run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['error'], 'MAINTENANCE_BUSY')
        self.assertEqual(self.main.backups, 0)
        self.assertEqual([h.applies for h in self.hosts], [0, 0, 0])
        self.assertEqual(self.main.leased_job, self.job)
        self.assertFalse(result['rollback'])
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.main.backups, 1)

    def test_local_restore_lock_exception_keeps_lease_and_safety_backup_for_resume(self):
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        restore_id = '2' * 32
        request = self.request(restore_id, 'restore')
        with patch.object(self.gui, 'restore', side_effect=MaintenanceError('MAINTENANCE_BUSY')):
            result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['error'], 'MAINTENANCE_BUSY')
        self.assertEqual(result['inflight'], 'gui')
        self.assertEqual(self.main.leased_job, restore_id)
        self.assertEqual(self.main.backups, 2)
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        self.assertFalse(result['rollback'])
        self.assertEqual([h.restore_attempts for h in self.hosts], [0, 0, 0])
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.main.backups, 2)
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertIsNone(self.main.leased_job)

    def test_busy_restore_status_preserves_unknown_reply_until_same_job_reconciles(self):
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        restore_id = '2' * 32
        self.gui.drop['restore'] = 1
        request = self.request(restore_id, 'restore')
        self.assertEqual(coordinator.Coordinator(self.config).run(request)['state'], 'recovering')
        with patch.object(self.gui, 'status', return_value={'state': 'failed', 'error': 'MAINTENANCE_BUSY'}):
            result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['error'], 'MAINTENANCE_BUSY')
        self.assertEqual(result['inflight'], 'gui')
        self.assertEqual(result['completed'], [])
        self.assertEqual(self.main.leased_job, restore_id)
        self.assertEqual(self.main.backups, 2)
        self.assertEqual(self.gui.restores, 1)
        self.assertFalse(result['rollback'])
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.main.backups, 2)
        self.assertEqual([h.restores for h in self.hosts], [1, 1, 1])
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)

    def test_busy_rollback_retries_restore_without_new_update_or_sql_backup(self):
        self.gui.failed_apply = 'rollback'
        request = self.request()
        with patch.object(self.node, 'restore', return_value={'state': 'failed', 'error': 'MAINTENANCE_BUSY'}):
            result = self.worker.run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['phase'], 'rolling_back')
        self.assertEqual(result['error'], 'MAINTENANCE_BUSY')
        self.assertTrue(result['rollback_required'])
        self.assertEqual(self.main.leased_job, self.job)
        self.assertEqual(self.main.backups, 1)
        self.assertFalse(result['rollback'])
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.main.backups, 1)
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual([h.applies for h in self.hosts], [1, 1, 1])

    def test_busy_lease_cleanup_resumes_cleanup_without_rollback_or_reapply(self):
        request = self.request()
        original = FakeRemote.lease
        def lease(remote, job, active):
            if not active:
                return {'state': 'failed', 'error': 'MAINTENANCE_BUSY'}
            return original(remote, job, active)
        with patch.object(FakeRemote, 'lease', lease):
            result = self.worker.run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['phase'], 'releasing')
        self.assertEqual(result['error'], 'MAINTENANCE_BUSY')
        self.assertEqual(self.main.leased_job, self.job)
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertIsNone(self.main.leased_job)
        self.assertEqual([h.applies for h in self.hosts], [1, 1, 1])
        self.assertEqual([h.restore_attempts for h in self.hosts], [0, 0, 0])

    def test_full_failed_job_with_busy_error_is_not_a_transient_lock_reply(self):
        self.gui.failed_apply = 'prepare'
        self.gui.prepare_receipt_overrides = {'error': 'MAINTENANCE_BUSY', 'mutation_started': None, 'unchanged': None}
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'needs_attention')
        self.assertFalse(result['rollback'])
        self.assertEqual(self.gui.restore_attempts, 1)
        self.assertNotIn('gui', result['rolled_back'])

    def test_malformed_busy_reply_retains_conservative_recovery(self):
        with patch.object(self.gui, 'apply', return_value={'state': 'failed', 'error': 'MAINTENANCE_BUSY', 'extra': None}):
            result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'needs_attention')
        self.assertFalse(result['rollback'])
        self.assertEqual(self.gui.restore_attempts, 1)
        self.assertEqual(set(result['rolled_back']), {'main', 'node:2'})

    def test_legacy_success_receipts_without_mutation_flag_still_reconcile_and_restore(self):
        original_apply, original_status, original_restore = Host.apply, Host.status, Host.restore
        def legacy(value):
            return {k: v for k, v in value.items() if k not in ['mutation_started', 'unchanged']}
        def apply(host, *args, **kwargs):
            return legacy(original_apply(host, *args, **kwargs))
        def status(host, *args, **kwargs):
            return legacy(original_status(host, *args, **kwargs))
        def restore(host, *args, **kwargs):
            return legacy(original_restore(host, *args, **kwargs))
        self.main.drop['apply'] = 2
        request = self.request()
        with (patch.object(Host, 'apply', apply), patch.object(Host, 'status', status),
              patch.object(Host, 'restore', restore)):
            self.assertEqual(self.worker.run(request)['state'], 'recovering')
            self.gui.failed_apply = 'rollback'
            result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual(self.main.applies, 1)

    def test_unknown_main_outcome_remains_recovering_and_does_not_start_nodes(self):
        self.main.drop['apply'] = 2
        request = self.request()
        self.worker.run(request)
        self.main.always_unknown = True
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(self.node.applies, 0)
        self.assertEqual(self.gui.applies, 0)
        self.assertFalse(result['rollback'])
        self.assertEqual(self.main.leased_job, self.job)

    def test_revocation_after_main_commit_rolls_back_before_touching_nodes(self):
        self.main.on_apply = lambda: (self.state / 'revoked').write_text('revoked')
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual(self.node.applies, 0)
        self.assertEqual(self.main.sequence, 15)

    def test_invalid_authorization_fails_before_checkpoint_or_apply(self):
        result = self.worker.run(self.request(actor_version='revoked-version'))
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(self.main.backups, 0)
        self.assertEqual(self.main.applies, 0)
        self.assertFalse(result['rollback'])

    def test_gui_auto_rollback_reverts_every_completed_host(self):
        self.gui.failed_apply = 'rollback'
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual([h.sequence for h in self.hosts], [15, 15, 15])
        self.assertEqual(self.worker.latest_applied('TEST'), None)
        self.assertIsNone(self.main.leased_job)

    def test_gui_prepare_failure_skips_unchanged_gui_and_rolls_back_main_and_both_nodes(self):
        second = Host(self.base / 'second-node-host', 'node')
        second.inspect_extra.update(server_id=3, node_uuid='owned-node-3')
        self.main.nodes.append({'server_id': 3, 'enabled': True, 'node_uuid': 'owned-node-3'})
        FakeRemote.hosts['192.0.2.12'] = second
        config = coordinator.load(self.config)
        config['panels']['TEST']['nodes'].append(dict(config['panels']['TEST']['nodes'][0], id=3, host='192.0.2.12'))
        coordinator.write(self.config, config)
        self.gui.failed_apply = 'prepare'
        result = coordinator.Coordinator(self.config).run(self.request())
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual([h.version for h in [self.main, self.node, second, self.gui]], ['v0.1.0-lab.14'] * 4)
        self.assertEqual(set(result['rolled_back']), {'main', 'node:2', 'node:3'})
        self.assertEqual(result['unchanged_targets'], ['gui'])
        self.assertNotIn(self.job, self.gui.checkpoints)
        self.assertEqual(self.gui.restore_attempts, 0)
        self.assertIsNone(self.main.leased_job)

    def test_lost_unchanged_receipt_is_reconciled_before_rolling_back_completed_hosts(self):
        self.gui.failed_apply = 'prepare'
        self.gui.drop['apply'] = 1
        request = self.request()
        self.assertEqual(self.worker.run(request)['state'], 'recovering')
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual(result['unchanged_targets'], ['gui'])
        self.assertEqual(self.gui.restore_attempts, 0)

    def test_legacy_failure_without_mutation_proof_requires_recovery_and_cannot_fake_rollback(self):
        self.gui.failed_apply = 'prepare'
        self.gui.prepare_receipt_overrides = {'mutation_started': None, 'unchanged': None}
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'needs_attention')
        self.assertFalse(result['rollback'])
        self.assertEqual(self.gui.restore_attempts, 1)
        self.assertNotIn('gui', result['rolled_back'])
        self.assertEqual(set(result['rolled_back']), {'main', 'node:2'})
        self.assertEqual(result['rollback_failed_targets'], ['gui'])
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual(self.main.leased_job, self.job)

    def test_unchanged_receipt_for_another_release_does_not_skip_recovery(self):
        self.gui.failed_apply = 'prepare'
        self.gui.prepare_receipt_overrides = {'release_id': 'f' * 64}
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'needs_attention')
        self.assertFalse(result['rollback'])
        self.assertEqual(self.gui.restore_attempts, 1)
        self.assertNotIn('gui', result['rolled_back'])

    def test_successful_restore_receipt_for_another_checkpoint_cannot_complete_rollback(self):
        self.gui.failed_apply = 'rollback'
        original = self.node.restore
        def mismatched(job, checkpoint, receipt=None):
            return dict(original(job, checkpoint, receipt), restore_checkpoint_id='f' * 32)
        with patch.object(self.node, 'restore', side_effect=mismatched):
            result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'needs_attention')
        self.assertFalse(result['rollback'])
        self.assertNotIn('node:2', result['rolled_back'])
        self.assertIn('main', result['rolled_back'])

    def test_actual_coordinator_cli_prints_only_compact_public_receipt(self):
        request = self.request()
        output = io.StringIO()
        argv = ['maintenance_coordinator.py', '--config', str(self.config), 'run', '--request', str(request)]
        with patch.object(sys, 'argv', argv), contextlib.redirect_stdout(output):
            coordinator.main()
        result = json.loads(output.getvalue())
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(set(result), {'id', 'state', 'phase', 'error'})
        for private in ['sql_file', 'main_checkpoint', 'request_digest', 'identity', 'known_hosts', 'mutation_started']:
            self.assertNotIn(private, output.getvalue())

    def test_unrecoverable_host_is_needs_attention_not_false_rollback_success(self):
        self.node.failed_apply = 'attention'
        self.node.failed_restore = 'attention'
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'needs_attention')
        self.assertFalse(result['rollback'])
        self.assertEqual(self.gui.applies, 0)
        self.assertEqual(self.main.leased_job, self.job)

    def test_rollback_transport_failure_resumes_rollback_without_new_update(self):
        self.gui.failed_apply = 'rollback'
        self.node.drop['restore'] = 2
        request = self.request()
        result = self.worker.run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['phase'], 'rolling_back')
        self.assertTrue(result['rollback_required'])
        self.assertFalse(result['rollback'])
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual([h.applies for h in self.hosts], [1, 1, 1])
        self.assertEqual(self.node.restores, 1)

    def test_restore_later_host_failure_reverts_completed_restores_to_previous_current(self):
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        self.node.failed_restore = 'rollback'
        result = coordinator.Coordinator(self.config).run(self.request('2' * 32, 'restore'))
        self.assertEqual(result['state'], 'failed')
        self.assertTrue(result['rollback'])
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        self.assertEqual([h.sequence for h in self.hosts], [15, 15, 15])
        self.assertEqual(self.worker.latest_applied('TEST'), self.job)

    def test_restore_and_restore_reconnect_do_not_apply_an_update(self):
        self.worker.run(self.request())
        self.node.drop['restore'] = 2
        request = self.request('2' * 32, 'restore')
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'recovering')
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.versions(), ['v0.1.0-lab.14'] * 3)
        self.assertEqual([h.applies for h in self.hosts], [1, 1, 1])
        self.assertEqual([h.restores for h in self.hosts], [1, 1, 1])

    def test_signed_payload_tamper_is_refused_before_any_backup(self):
        (self.catalog / self.rid / signed.ARTIFACTS['gui'][0]).write_bytes(b'tampered')
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(self.main.backups, 0)
        self.assertEqual([h.applies for h in self.hosts], [0, 0, 0])

    def test_unconfigured_enrolled_node_blocks_update_instead_of_silently_skipping(self):
        self.main.nodes.append({'server_id': 3, 'enabled': True})
        result = self.worker.run(self.request())
        self.assertEqual(result['state'], 'failed')
        self.assertEqual(result['error'], 'MAINTENANCE_NODE_NOT_CONFIGURED')
        self.assertEqual(self.main.backups, 0)

    def test_request_outside_fixed_private_request_path_is_rejected(self):
        original = self.request()
        different = self.base / 'another-request.json'
        coordinator.write(different, coordinator.load(original))
        with self.assertRaisesRegex(ValueError, 'INVALID_MAINTENANCE_REQUEST'):
            self.worker.run(different)

    def test_customer_records_survive_update_and_restore_failures(self):
        before = [json.dumps(h.customer, sort_keys=True) for h in self.hosts]
        self.gui.failed_apply = 'rollback'
        self.worker.run(self.request())
        self.assertEqual([json.dumps(h.customer, sort_keys=True) for h in self.hosts], before)

    def test_changed_release_under_same_durable_request_id_is_rejected(self):
        self.main.drop['apply'] = 2
        request = self.request()
        self.assertEqual(self.worker.run(request)['state'], 'recovering')
        self.request(release_id='f' * 64)
        with self.assertRaisesRegex(ValueError, 'IDEMPOTENCY_CONFLICT'):
            coordinator.Coordinator(self.config).run(request)
        self.assertEqual(self.main.applies, 1)
        self.assertEqual(self.node.applies, 0)

    def test_different_gui_tenant_is_rejected_before_any_mutation(self):
        self.gui.inspect_extra['panel_id'] = 'OTHER'
        with self.assertRaisesRegex(ValueError, 'MAINTENANCE_TARGET_CHANGED'):
            self.worker.inspect('TEST')
        self.assertEqual([h.applies for h in self.hosts], [0, 0, 0])

    def test_busy_inspection_receipt_on_each_target_is_not_an_identity_alarm(self):
        for host in self.hosts:
            for state in ['failed', 'needs_attention']:
                with self.subTest(role=host.role, state=state), patch.object(host, 'inspect', return_value={'state': state, 'error': 'MAINTENANCE_BUSY'}):
                    with self.assertRaisesRegex(ValueError, '^MAINTENANCE_BUSY$'):
                        self.worker.inspect('TEST')
                    view = self.worker.refresh('TEST')
                    self.assertEqual(view['error'], 'MAINTENANCE_BUSY')
                    self.assertIsNone(view['release'])
        self.assertEqual([h.applies for h in self.hosts], [0, 0, 0])
        self.assertEqual([h.backups for h in self.hosts], [0, 0, 0])

    def test_local_executor_busy_exception_preserves_the_typed_status(self):
        with patch.object(self.gui, 'inspect', side_effect=MaintenanceError('MAINTENANCE_BUSY')):
            self.assertEqual(self.worker.refresh('TEST')['error'], 'MAINTENANCE_BUSY')

    def test_failed_or_malformed_inspection_is_not_compared_as_inventory(self):
        with patch.object(self.main, 'inspect', return_value={'state': 'failed', 'error': 'MAINTENANCE_CHECKPOINT'}):
            with self.assertRaisesRegex(ValueError, '^MAINTENANCE_CHECKPOINT$'):
                self.worker.inspect('TEST')
            self.assertEqual(self.worker.refresh('TEST')['error'], 'MAINTENANCE_CHECKPOINT')
        for value in [None, [], {'state': 'failed'}, {'error': 'MAINTENANCE_BUSY'},
                      {'state': 'failed', 'error': {'code': 'MAINTENANCE_BUSY'}},
                      {'state': 'succeeded', 'error': 'MAINTENANCE_BUSY'}]:
            with self.subTest(value=value), patch.object(self.main, 'inspect', return_value=value):
                self.assertEqual(self.worker.refresh('TEST')['error'], 'MAINTENANCE_INVALID_RESPONSE')

    def test_valid_inventory_with_changed_main_identity_still_fails_closed(self):
        self.main.inspect_extra['main_instance'] = 'e' * 64
        with self.assertRaisesRegex(ValueError, '^MAIN_IDENTITY_CHANGED$'):
            self.worker.inspect('TEST')
        self.assertEqual(self.worker.refresh('TEST')['error'], 'MAIN_IDENTITY_CHANGED')

    def test_gui_bound_to_another_main_is_rejected(self):
        self.gui.inspect_extra['main_instance'] = 'e' * 64
        with self.assertRaisesRegex(ValueError, 'MAINTENANCE_TARGET_CHANGED'):
            self.worker.inspect('TEST')

    def test_node_bound_to_another_main_is_rejected(self):
        self.node.inspect_extra['main_instance'] = 'e' * 64
        with self.assertRaisesRegex(ValueError, 'NODE_IDENTITY_CHANGED'):
            self.worker.inspect('TEST')

    def test_node_uuid_must_match_registered_main_node(self):
        self.node.inspect_extra['node_uuid'] = 'some-other-node'
        with self.assertRaisesRegex(ValueError, 'NODE_IDENTITY_CHANGED'):
            self.worker.inspect('TEST')

    def test_node_panel_key_must_match_current_main(self):
        self.node.inspect_extra['panel_sign_fingerprint'] = 'e' * 64
        with self.assertRaisesRegex(ValueError, 'NODE_IDENTITY_CHANGED'):
            self.worker.inspect('TEST')

    def test_changed_transport_pin_during_recovery_requires_attention(self):
        self.main.drop['apply'] = 2
        request = self.request()
        self.assertEqual(self.worker.run(request)['state'], 'recovering')
        self.known_hosts.write_text('a different independently pinned host')
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'needs_attention')
        self.assertEqual(result['error'], 'MAINTENANCE_TARGET_CHANGED')
        self.assertEqual(self.node.applies, 0)
        self.assertEqual(self.gui.applies, 0)

    def test_changed_trusted_gui_route_during_recovery_requires_attention(self):
        self.main.drop['apply'] = 2
        request = self.request()
        self.assertEqual(self.worker.run(request)['state'], 'recovering')
        config = coordinator.load(self.base / 'gui-config.json')
        config['root'] = '/opt/horus-ui/tenants/TEST/new-app'
        coordinator.write(self.base / 'gui-config.json', config)
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'needs_attention')
        self.assertEqual(result['error'], 'MAINTENANCE_TARGET_CHANGED')
        self.assertEqual(self.node.applies, 0)

    def test_main_lease_stays_active_during_node_and_gui_application(self):
        seen = []
        def assert_lease():
            self.assertEqual(self.main.leased_job, self.job)
            seen.append(True)
        self.node.on_apply = self.gui.on_apply = assert_lease
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        self.assertEqual(len(seen), 2)
        self.assertIsNone(self.main.leased_job)

    def test_release_cleanup_reconnect_does_not_reapply_or_rollback_healthy_update(self):
        self.main.drop['lease_release'] = 1
        request = self.request()
        result = self.worker.run(request)
        self.assertEqual(result['state'], 'recovering')
        self.assertEqual(result['phase'], 'releasing')
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        # Revocation after a completed operation must not turn cleanup into a
        # new deployment or revoke the root worker's duty to release its lease.
        (self.state / 'revoked').write_text('revoked after completion')
        result = coordinator.Coordinator(self.config).run(request)
        self.assertEqual(result['state'], 'succeeded')
        self.assertIsNone(self.main.leased_job)
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        self.assertEqual([h.applies for h in self.hosts], [1, 1, 1])
        self.assertEqual([h.restores for h in self.hosts], [0, 0, 0])
        self.assertIsNone(result.get('error'));self.assertEqual(result.get('retry_at'),0)

    def test_cleanup_resume_releases_once_and_clears_success_error_receipt(self):
        self.main.drop['lease_release']=1;request=self.request();releases=[];original=FakeRemote.lease
        def lease(remote,job,active):
            if not active:releases.append(job)
            return original(remote,job,active)
        with patch.object(FakeRemote,'lease',lease):
            first=self.worker.run(request);self.assertEqual(first['state'],'recovering');self.assertEqual(first['error'],'MAINTENANCE_CONNECTION')
            result=coordinator.Coordinator(self.config).run(request)
        self.assertEqual(releases,[self.job,self.job]);self.assertEqual(result['state'],'succeeded');self.assertIsNone(result['error']);self.assertEqual(result['retry_at'],0)

    def test_completed_success_receipt_drops_a_stale_old_connection_error_on_replay(self):
        request=self.request();result=self.worker.run(request);result['error']='MAINTENANCE_CONNECTION';coordinator.write(self.state/'runs'/(self.job+'.json'),result)
        result=coordinator.Coordinator(self.config).run(request);self.assertEqual(result['state'],'succeeded');self.assertIsNone(result['error']);self.assertEqual([h.applies for h in self.hosts],[1,1,1])

    def test_status_cache_avoids_payload_reads_but_rechecks_signature_every_refresh(self):
        with patch.object(signed,'verify_artifact',wraps=signed.verify_artifact) as artifacts,patch.object(signed,'verify_release',wraps=signed.verify_release) as signature:
            first=self.worker.refresh('TEST');self.assertIsNotNone(first['release']);self.assertEqual(artifacts.call_count,len(signed.ARTIFACTS))
            # A new CLI/coordinator instance still reuses the protected disk cache.
            second=coordinator.Coordinator(self.config).refresh('TEST');self.assertIsNotNone(second['release']);self.assertEqual(artifacts.call_count,len(signed.ARTIFACTS));self.assertEqual(signature.call_count,2)
        self.assertEqual(first['release']['checked_at'],second['release']['checked_at'])

    def test_completed_release_is_installed_without_becoming_reapplicable(self):
        before = self.worker.refresh('TEST')['release']
        self.assertFalse(before['installed'])
        self.assertTrue(before['compatible'])
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        release = self.worker.refresh('TEST')['release']
        self.assertTrue(release['installed'])
        self.assertFalse(release['compatible'])
        self.assertEqual([host.applies for host in self.hosts], [1, 1, 1])

    def test_installed_release_requires_only_actual_targets_when_no_lbs_exist(self):
        config = coordinator.load(self.config)
        config['panels']['TEST']['nodes'] = []
        coordinator.write(self.config, config)
        self.worker = coordinator.Coordinator(self.config)
        self.main.nodes = []
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        view = self.worker.refresh('TEST')
        self.assertEqual(view['current']['nodes'], [])
        self.assertTrue(view['release']['installed'])
        self.assertFalse(view['release']['compatible'])
        self.assertEqual(self.node.applies, 0)

    def test_equal_versions_without_exact_completed_receipts_are_not_installed(self):
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        for host in self.hosts:
            original = dict(host.jobs[self.job])
            cases = [
                {'id': 'not-a-durable-job-id'}, {'role': 'another-component'},
                {'operation': 'restore'}, {'release_id': 'f' * 64},
                {'version': 'v0.1.0-lab.14'}, {'state': 'failed'},
                {'signed': False}, {'rollback': True}, {'needs_attention': True},
                {'error': 'HEALTH_FAILED'},
            ]
            for change in cases:
                with self.subTest(role=host.role, change=change):
                    host.jobs[self.job] = dict(original, **change)
                    release = self.worker.refresh('TEST')['release']
                    self.assertFalse(release['installed'])
                    self.assertFalse(release['compatible'])
            host.jobs[self.job] = original
            with patch.object(host, 'inspect', return_value=dict(host.inspect(), jobs=[])):
                self.assertFalse(self.worker.refresh('TEST')['release']['installed'])
        self.assertTrue(self.worker.refresh('TEST')['release']['installed'])

    def test_installed_release_requires_exact_ledger_on_every_target(self):
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        for host in self.hosts:
            for change in [
                {'version': 'v0.1.0-lab.14'}, {'version': 'v0.1.0-lab.16'},
                {'sequence': 0}, {'sequence': True}, {'highwater_release_id': None},
                {'highwater_release_id': 'f' * 64}, {'jobs': None},
            ]:
                with self.subTest(role=host.role, change=change):
                    host.inspect_extra = change
                    view = self.worker.refresh('TEST')
                    if change.get('sequence') is True:
                        self.assertIsNone(view['release'])
                        self.assertIn('error', view)
                    else:
                        self.assertFalse(view['release']['installed'])
            host.inspect_extra = {}
        self.assertTrue(self.worker.refresh('TEST')['release']['installed'])

    def test_pending_or_uncertain_host_work_prevents_installed_presentation(self):
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        for host in self.hosts:
            for state in ['queued', 'running', 'recovering', 'needs_attention']:
                with self.subTest(role=host.role, state=state):
                    host.jobs['9' * 32] = {'id': '9' * 32, 'operation': 'restore', 'state': state}
                    self.assertFalse(self.worker.refresh('TEST')['release']['installed'])
            del host.jobs['9' * 32]
        self.assertTrue(self.worker.refresh('TEST')['release']['installed'])

    def test_changed_payload_invalidates_status_cache_even_if_mtime_is_restored(self):
        self.assertIsNotNone(self.worker.refresh('TEST')['release']);payload=self.catalog/self.rid/signed.ARTIFACTS['gui'][0];before=payload.stat();raw=payload.read_bytes();payload.write_bytes(b'X'*len(raw));os.utime(payload,ns=(before.st_atime_ns,before.st_mtime_ns))
        with patch.object(signed,'verify_artifact',wraps=signed.verify_artifact) as artifacts:
            result=coordinator.Coordinator(self.config).refresh('TEST')
        self.assertIsNone(result['release']);self.assertIn('error',result);self.assertGreater(artifacts.call_count,0)

    def test_run_never_uses_the_status_cache_as_artifact_authority(self):
        self.assertIsNotNone(self.worker.refresh('TEST')['release'])
        with patch.object(signed,'verify_artifact',wraps=signed.verify_artifact) as artifacts:
            result=self.worker.run(self.request())
        self.assertEqual(result['state'],'succeeded');self.assertGreaterEqual(artifacts.call_count,len(signed.ARTIFACTS))

    def test_cached_display_cannot_hide_expired_or_revoked_release_policy(self):
        self.assertIsNotNone(self.worker.refresh('TEST')['release']);trust=self.trust.read_bytes();value=json.loads(trust);next(iter(value['keys'].values()))['revoked']=True;self.trust.write_bytes(signed.canonical(value))
        with patch.object(signed,'verify_artifact',wraps=signed.verify_artifact) as artifacts:
            result=coordinator.Coordinator(self.config).refresh('TEST')
        self.assertIsNone(result['release']);self.assertIn('error',result);self.assertEqual(artifacts.call_count,0)
        self.trust.write_bytes(trust);document=json.loads((self.catalog/self.rid/signed.MANIFEST).read_text())
        with patch.object(signed.time,'time',return_value=document['expires_at']+1),patch.object(signed,'verify_artifact',wraps=signed.verify_artifact) as artifacts:
            result=coordinator.Coordinator(self.config).refresh('TEST')
        self.assertIsNone(result['release']);self.assertIn('error',result);self.assertEqual(artifacts.call_count,0)

    def test_client_can_reapply_same_valid_catalog_after_successful_restore(self):
        self.assertEqual(self.worker.run(self.request())['state'], 'succeeded')
        self.assertEqual(coordinator.Coordinator(self.config).run(self.request('2' * 32, 'restore'))['state'], 'succeeded')
        view = coordinator.Coordinator(self.config).refresh('TEST')
        self.assertTrue(view['release']['compatible'])
        self.assertFalse(view['release']['installed'])
        result = coordinator.Coordinator(self.config).run(self.request('3' * 32))
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(self.versions(), ['v0.1.0-lab.15'] * 3)
        self.assertEqual([h.sequence for h in self.hosts], [15, 15, 15])
        self.assertEqual([h.applies for h in self.hosts], [2, 2, 2])


if __name__ == '__main__':
    unittest.main()
