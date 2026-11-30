#!/usr/bin/env python3
"""Seed restart receipts for a legacy native agent, without controlling producers.

Run as root immediately before an authorized agent-only upgrade. The default is
read-only; --apply writes receipts after verifying the live supervisor twice.
This is an operator-attested legacy handoff, never an automatic adoption path.
"""
import argparse
import hashlib
import http.client
import json
import os
import pathlib
import shlex
import socket
import subprocess
import tempfile


def raw_member(text, key):
    decoder = json.JSONDecoder()
    pos = 0
    while pos < len(text) and text[pos].isspace():
        pos += 1
    if text[pos:pos + 1] != '{':
        raise ValueError('Expected a JSON object')
    pos += 1
    while True:
        while text[pos:pos + 1].isspace():
            pos += 1
        name, pos = decoder.raw_decode(text, pos)
        while text[pos:pos + 1].isspace():
            pos += 1
        if text[pos:pos + 1] != ':':
            raise ValueError('Missing colon')
        pos += 1
        while text[pos:pos + 1].isspace():
            pos += 1
        start = pos
        _, pos = decoder.raw_decode(text, pos)
        if name == key:
            return text[start:pos]
        while text[pos:pos + 1].isspace():
            pos += 1
        if text[pos:pos + 1] != ',':
            raise KeyError(key)
        pos += 1


def instance(pid):
    stat = pathlib.Path('/proc', str(pid), 'stat').read_text()
    ticks = stat[stat.rindex(')') + 1:].split()[19]
    return pathlib.Path('/proc/sys/kernel/random/boot_id').read_text().strip() + ':' + str(pid) + ':' + ticks


class UnixHTTP(http.client.HTTPConnection):
    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX)
        self.sock.settimeout(3)
        self.sock.connect(self.host)


def prepare(apply=False):
    if os.geteuid() != 0:
        raise PermissionError('Run as root')
    pid = int(subprocess.check_output(['systemctl', 'show', 'xcvm-independent-agent', '-p', 'MainPID', '--value']))
    args = pathlib.Path('/proc', str(pid), 'cmdline').read_bytes().decode().rstrip('\0').split('\0')
    if '-serve-only' not in args or '-seed-fanout' not in args:
        raise ValueError('This handoff requires a running native serve-only agent')

    def flag(name, default=''):
        return args[args.index(name) + 1] if name in args else default

    state = pathlib.Path(flag('-state'))
    if not state.is_absolute() or not state.is_file():
        raise ValueError('Missing agent identity')
    replica = state.parent / 'replica'
    fields = [flag('-streams'), flag('-logs'), flag('-server-id'), flag('-ffmpeg'), flag('-ffmpeg-gpu'), flag('-ffprobe'), flag('-fanout-binary')]
    if any(not fields[i] for i in [0, 1, 2, 3, 5, 6]):
        raise ValueError('Incomplete explicit node layout')
    layout = hashlib.sha256('\0'.join(fields).encode()).hexdigest()
    owner = state.stat()

    def monitor(sid):
        connection = UnixHTTP(flag('-fanout-ctl'), timeout=3)
        try:
            connection.request('GET', '/monitor/' + str(sid), headers={'Host': 'fanout'})
            response = connection.getresponse()
            if response.status == 404:
                return None
            if response.status != 200:
                raise ValueError('Supervisor unavailable: '+str(sid)+' HTTP '+str(response.status))
            return json.loads(response.read(1024 * 1024))
        finally:
            connection.close()

    reports = []
    for path in sorted((replica / 'streams').glob('*.json')):
        sid = int(path.stem)
        raw = path.read_text()
        data = raw_member(raw, 'data')
        runtime = raw_member(data, 'runtime')
        if json.loads(runtime).get('kind') != 'transcode':
            continue
        spec = raw_member(runtime, 'spec')
        state_now = monitor(sid)
        if state_now is None:
            continue
        if not all(state_now.get(k) for k in ['supervised', 'running', 'confirmed']):
            raise ValueError('Stream is not in a stable running state: ' + str(sid))
        producer = int(state_now['pid'])
        process = pathlib.Path('/proc', str(producer))
        if process.stat().st_uid != owner.st_uid:
            raise ValueError('Producer ownership mismatch')
        label = json.loads(spec)['sources'][int(state_now['source_idx'])]['label']
        if state_now['source'] != label:
            raise ValueError('Cached source and supervisor source differ')
        # Resolve the portable command and prove its literal argv is the live
        # producer's argv. This deliberately refuses shell wrappers/ambiguity.
        source = json.loads(spec)['sources'][int(state_now['source_idx'])]
        command = source.get('fallback_cmd') if state_now.get('fallback') else source['cmd']
        substitutions = dict(zip(['streams', 'logs', 'server_id', 'ffmpeg_cpu', 'ffmpeg_gpu', 'ffprobe', 'binary'], fields))
        daemon_args = pathlib.Path('/proc', str(state_now['daemon_pid']), 'cmdline').read_bytes().decode().rstrip('\0').split('\0')
        ingest_dir = pathlib.Path(daemon_args[daemon_args.index('-ingestdir') + 1]) if '-ingestdir' in daemon_args else pathlib.Path(flag('-fanout-ctl')).parent / 'ingest'
        substitutions['ingest_sock'] = str(ingest_dir / (str(sid) + '.sock'))
        for key, value in substitutions.items():
            command = command.replace('{' + key + '}', value)
        live_argv = process.joinpath('cmdline').read_bytes().decode().rstrip('\0').split('\0')
        expected = shlex.split(command)
        if expected != live_argv:
            changed = [i for i, pair in enumerate(zip(expected, live_argv)) if pair[0] != pair[1]]
            raise ValueError('Live producer argv mismatch for stream ' + str(sid) + ': counts=' + str((len(expected), len(live_argv))) + ' indexes=' + str(changed))
        daemon = instance(state_now['daemon_pid'])
        record = dict(version=1, spec_sha256=hashlib.sha256(spec.encode()).hexdigest(), layout_sha256=layout, daemon_instance=daemon)
        again = monitor(sid)
        if any(again.get(k) != state_now.get(k) for k in ['pid', 'daemon_pid', 'source_idx', 'source', 'running', 'confirmed']) or path.read_text() != raw or instance(state_now['daemon_pid']) != daemon:
            raise ValueError('Live state changed during handoff')
        if apply:
            directory = replica / 'supervision-receipts'
            directory.mkdir(mode=0o700, exist_ok=True)
            os.chown(directory, owner.st_uid, owner.st_gid)
            fd, temporary = tempfile.mkstemp(dir=directory)
            try:
                with os.fdopen(fd, 'w') as output:
                    json.dump(record, output)
                    output.flush()
                    os.fsync(output.fileno())
                os.chown(temporary, owner.st_uid, owner.st_gid)
                os.chmod(temporary, 0o600)
                os.replace(temporary, directory / (str(sid) + '.json'))
            finally:
                if os.path.exists(temporary):
                    os.unlink(temporary)
        reports.append(dict(stream_id=sid, producer_pid=producer, daemon_pid=state_now['daemon_pid'], spec_sha256=record['spec_sha256']))
    return dict(applied=apply, streams=reports)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true')
    options = parser.parse_args()
    print(json.dumps(prepare(options.apply)))
