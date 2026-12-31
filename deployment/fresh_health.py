"""Role-specific fresh-install checks without printing credentials or private state."""
import argparse
import hashlib
import json
import os
import pathlib
import socket
import ssl
import subprocess
import time
import urllib.request
from ui_mode import management_mode, readiness_path, verify_response


def digest(path):
    result = hashlib.sha256()
    with pathlib.Path(path).open('rb') as source:
        while chunk := source.read(1024 * 1024):
            result.update(chunk)
    return result.hexdigest()


def check(root):
    root = pathlib.Path(root)
    installed = json.loads((root / 'installed.json').read_text())
    release = json.loads((root / 'release.json').read_text())
    if any(installed[key] != release[key] for key in ['role', 'version', 'repository']):
        raise ValueError('Installed role/version differs from the verified release')
    for name, expected in release.get('runtime_sha256', {}).items():
        if digest(root / name) != expected:
            raise ValueError('Runtime differs from the verified release: ' + name)
    role = installed['role']
    units = ['xcvm-independent-fanout', 'xcvm-independent-agent'] if role == 'node' else ['nginx', 'mariadb', 'redis-server', 'xcvm-independent-lab', 'xcvm-independent-fanout', 'xcvm-independent-monitor', 'xcvm-independent-fanout-sync', 'xcvm-independent-signals', 'xcvm-independent-maintenance.timer', 'xcvm-independent-cache-engine.timer', 'xcvm-independent-updates.timer', 'xcvm-independent-backups.timer', 'xcvm-independent-connections.timer', 'xcvm-independent-proxy-monitor.timer', 'xcvm-independent-geoip.timer', 'xcvm-assistant-install.timer']
    subprocess.run(['systemctl', 'is-active', '--quiet', *units], check=True)
    context = ssl.create_default_context()
    context.load_verify_locations(cafile=str(root / ('tls/node-ca.crt' if role == 'node' and (root / 'tls/node-ca.crt').exists() else 'tls/server.crt')))
    host = installed.get('hostname') or installed['server_ip']
    port = int(installed.get('https_port', 443))
    for attempt in range(30):
        try:
            with socket.create_connection((host, port), timeout=3) as tcp:
                with context.wrap_socket(tcp, server_hostname=host):
                    break
        except OSError:
            if attempt == 29:
                raise
            time.sleep(1)
    report = {'role': role, 'version': installed['version'], 'runtime_checksums': True, 'services_active': True, 'verified_tls': True}
    if role == 'main':
        client = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=context))
        with client.open('https://' + host + ':' + str(port) + readiness_path(root), timeout=10) as response:
            verify_response(root, response)
        report['management_mode'] = management_mode(root)
        php = root / 'panel/src/bin/php/bin/php'
        code = r"""<?php
putenv('XCVM_LAB_STATE='.__DIR__.'/.runtime-state/main');require __DIR__.'/runtime/bootstrap.php';require __DIR__.'/panel/src/bootstrap.php';XC_Bootstrap::boot(XC_Bootstrap::CONTEXT_CLI);
$p=XC_VM::db_connect();$s=$p->query('SELECT redis_handler,enable_cache FROM settings LIMIT 1')->fetch(PDO::FETCH_ASSOC);$r=XcVm\Infrastructure\Redis\RedisManager::instance();
$out=['redis_handler'=>(bool)$s['redis_handler'],'cache_enabled'=>(bool)$s['enable_cache'],'redis_ping'=>$r?(bool)$r->ping():false];
$meta=json_decode(file_get_contents(__DIR__.'/release.json'),true);
if(isset($meta['migration_runtime'])){$sqlite=new PDO('sqlite::memory:');$sqlite->exec('CREATE TABLE readiness(id INTEGER)');$out['migration_sqlite']=true;$out['migration_zip']=class_exists('ZipArchive');}
echo json_encode($out);
"""
        result = subprocess.run([str(php), '-c', str(root / 'php.ini')], input=code, capture_output=True, text=True, cwd=root, env=dict(os.environ, PHP_INI_SCAN_DIR=''), check=True, timeout=20)
        state = json.loads(result.stdout)
        if not all(state.values()):
            raise ValueError('MySQL/Redis/cache readiness failed')
        if not (root / 'panel/src/tmp/cache/cache_complete').exists():
            raise ValueError('Initial streaming cache was not generated')
        report.update(state)
    elif (root / 'tls/node-ca.crt').exists():
        subprocess.run(['systemctl', 'is-active', '--quiet', 'xcvm-node-tls.timer'], check=True)
        report['private_tls_renewal'] = True
        if (root / 'acme/node-ip/production/config/live/horus-node-ip/fullchain.pem').exists():
            subprocess.run(['systemctl', 'is-active', '--quiet', 'horus-node-ip-tls.timer'], check=True)
            report['public_tls_renewal'] = True
    return report


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--root', default='/opt/horus_xc')
    args = parser.parse_args()
    print(json.dumps(check(args.root)))
