"""Fresh release integrity, offline installation and private node TLS renewal."""
import hashlib
import gzip
import io
import json
import pathlib
import os
import ssl
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch

import build
from install import local_package, validate_archive, validate_runtime, validate_tls
from node_tls import NodeTLS
from node_ip_tls import PublicNodeIPTLS


def archive(path, entries):
    with tarfile.open(path, 'w:gz') as output:
        for name, content in entries.items():
            member = tarfile.TarInfo(name); member.size = len(content)
            output.addfile(member, io.BytesIO(content))


class FreshRelease(unittest.TestCase):
    def test_matching_node_is_embedded_and_runtime_is_checked(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary); source = root / 'source'; (source / 'deployment').mkdir(parents=True)
            (source / 'deployment/repository.json').write_text(json.dumps({'repository': 'mena50056/xcvm-independent'}))
            (source / 'deployment/native-agent.json').write_text(json.dumps({'binary_sha256': hashlib.sha256(b'agent').hexdigest()}))
            for name in ['install.py', 'fetch_release.py', 'platforms.py', 'bootstrap-main-ip.sh']:
                (source / 'deployment' / name).write_text('fixture')
            php = root / 'php.tar.gz'; tools = root / 'tools.tar.gz'
            files = {'bin/php/bin/php': b'php'}
            for name in ['redis.so', 'igbinary.so', 'ssh2.so', 'maxminddb.so', 'opcache.so']:
                files['bin/php/lib/php/extensions/abi/' + name] = name.encode()
            archive(php, files); archive(tools, {'bin/xc_agent/xc_agent': b'agent', 'bin/xc_fanout/xc_fanout': b'fanout'})
            output = root / 'output'
            build.build(source, output, php, tools, 'v9.1')
            with gzip.open(output / 'xc_agent-linux-amd64.gz', 'rb') as agent:
                self.assertEqual(agent.read(), b'agent', 'The downloadable agent must match the embedded native binary')
            main = output / 'xcvm-independent-main-linux-amd64.tar.gz'
            with tarfile.open(main) as package:
                validate_archive(package)
                metadata = json.load(package.extractfile('release.json'))
                self.assertEqual(metadata['platform'], 'ubuntu-22.04-amd64')
                self.assertEqual(metadata['supported_platforms'], ['ubuntu-22.04-amd64', 'ubuntu-24.04-amd64'])
                validate_runtime(package, metadata)
                embedded = package.extractfile(metadata['node_package']['path']).read()
                self.assertEqual(hashlib.sha256(embedded).hexdigest(), metadata['node_package']['sha256'])
                with tarfile.open(fileobj=io.BytesIO(embedded)) as node:
                    node_metadata = json.load(node.extractfile('release.json'))
                    self.assertEqual(node_metadata['version'], metadata['version'])
                    self.assertEqual(node_metadata['role'], 'node')
                    self.assertEqual(node_metadata['supported_platforms'], metadata['supported_platforms'])
                    self.assertFalse(any('/bin/php/' in name for name in node.getnames()))
                    validate_runtime(node, node_metadata)
            self.assertEqual(local_package(main, output / 'SHA256SUMS'), main)
            second = root / 'second'
            build.build(source, second, php, tools, 'v9.1')
            self.assertEqual(main.read_bytes(), (second / main.name).read_bytes(), 'Release archives must be reproducible')
            main.write_bytes(main.read_bytes() + b'tampered')
            with self.assertRaisesRegex(ValueError, 'checksum mismatch'):
                local_package(main, output / 'SHA256SUMS')

    def test_missing_php_extension_refuses_package_build(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary); source = root / 'source'; (source / 'deployment').mkdir(parents=True)
            (source / 'deployment/repository.json').write_text(json.dumps({'repository': 'mena50056/xcvm-independent'}))
            (source / 'deployment/native-agent.json').write_text(json.dumps({'binary_sha256': hashlib.sha256(b'agent').hexdigest()}))
            archive(root / 'php.tar.gz', {'bin/php/bin/php': b'php'})
            archive(root / 'tools.tar.gz', {'bin/xc_agent/xc_agent': b'agent', 'bin/xc_fanout/xc_fanout': b'fanout'})
            with self.assertRaisesRegex(ValueError, 'required Horus extension'):
                build.build(source, root / 'out', root / 'php.tar.gz', root / 'tools.tar.gz', 'v9.1')


class PrivateNodeTLS(unittest.TestCase):
    def test_two_nodes_have_distinct_issuers_and_verify_in_one_proxy_bundle(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary)
            for name, ip in [('one', '192.0.2.10'), ('two', '192.0.2.20')]:
                NodeTLS(root / name, ip).init()
            bundle = root / 'roots.pem'
            bundle.write_bytes((root / 'one/tls/node-ca.crt').read_bytes() + (root / 'two/tls/node-ca.crt').read_bytes())
            for name, ip in [('one', '192.0.2.10'), ('two', '192.0.2.20')]:
                subprocess.run(['openssl', 'verify', '-CAfile', str(bundle), '-verify_ip', ip, str(root / name / 'tls/server.crt')], check=True, capture_output=True)

    def test_renewal_preserves_ca_key_and_identity_and_rejects_wrong_host(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary); operation = NodeTLS(root, '192.0.2.10')
            operation.init()
            ca = (root / 'tls/node-ca.crt').read_bytes(); key = (root / 'tls/server.key').read_bytes()
            self.assertFalse(operation.renew())
            previous = (root / 'tls/server.crt').read_bytes()
            operation.renew(force=True)
            self.assertEqual((root / 'tls/node-ca.crt').read_bytes(), ca)
            self.assertEqual((root / 'tls/server.key').read_bytes(), key)
            self.assertNotEqual((root / 'tls/server.crt').read_bytes(), previous)
            self.assertEqual((root / 'tls/node-ca.key').stat().st_mode & 0o777, 0o600)
            result = subprocess.run(['openssl', 'verify', '-CAfile', str(root / 'tls/node-ca.crt'), '-verify_ip', '192.0.2.20', str(root / 'tls/server.crt')], capture_output=True)
            self.assertNotEqual(result.returncode, 0)
            with self.assertRaisesRegex(ValueError, 'EXISTING_NODE_TLS'):
                operation.init()
            service, timer = operation.units()
            self.assertNotIn('restart', service)
            self.assertIn('OnCalendar=daily', timer)

    def test_supplied_certificate_is_validated_before_installation(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary)
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=fixture', '-addext', 'subjectAltName=IP:192.0.2.10,DNS:panel.example.test', '-keyout', str(root / 'key'), '-out', str(root / 'cert')], check=True, capture_output=True)
            validate_tls(root / 'cert', root / 'key', '192.0.2.10')
            validate_tls(root / 'cert', root / 'key', 'panel.example.test')
            with self.assertRaises(subprocess.CalledProcessError):
                validate_tls(root / 'cert', root / 'key', '192.0.2.20')

    def test_public_front_switch_keeps_private_ca_and_loads_a_matching_pair(self):
        from types import SimpleNamespace
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary); NodeTLS(root, '8.8.8.8').init()
            original_ca = (root / 'tls/node-ca.crt').read_bytes()
            operation = PublicNodeIPTLS(root, '8.8.8.8')
            operation.live.mkdir(parents=True)
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=fixture', '-addext', 'subjectAltName=IP:8.8.8.8', '-keyout', str(operation.live / 'privkey.pem'), '-out', str(operation.live / 'cert.pem')], check=True, capture_output=True)
            for filename in ['chain.pem', 'fullchain.pem']:
                (operation.live / filename).write_bytes((operation.live / 'cert.pem').read_bytes())
            operation.ca_path = root / 'trusted'; operation.ca_path.mkdir()
            (operation.ca_path / 'fixture.crt').write_bytes((operation.live / 'cert.pem').read_bytes())
            subprocess.run(['openssl', 'rehash', str(operation.ca_path)], check=True, capture_output=True)
            with patch('node_ip_tls.pwd.getpwnam', return_value=SimpleNamespace(pw_gid=os.getgid())):
                operation.deploy()
            ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER).load_cert_chain(str(root / 'tls/front/current/fullchain.pem'), str(root / 'tls/front/current/privkey.pem'))
            self.assertEqual((root / 'tls/node-ca.crt').read_bytes(), original_ca)
            self.assertEqual((root / 'tls/front/current/privkey.pem').stat().st_mode & 0o777, 0o640)
            self.assertEqual((root / 'tls/public-server.crt').read_bytes(), (operation.live / 'fullchain.pem').read_bytes())
            before = (root / 'tls/front/current').readlink()
            operation.ip = '1.1.1.1'
            with self.assertRaises(subprocess.CalledProcessError):
                operation.deploy()
            self.assertEqual((root / 'tls/front/current').readlink(), before)
            service, timer = operation.renewal_units()
            self.assertIn('xcvm-independent-fanout.service', service)
            self.assertNotIn('nginx.service', service)


if __name__ == '__main__':
    unittest.main()
