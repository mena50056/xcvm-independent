"""Build a small PUBLIC code-only activation installer, without enrollment secrets."""
import argparse
import hashlib
import gzip
import io
import json
import pathlib
import tarfile

FILES = ('activation_agent.py', 'activation_config.py', 'install_activation.py', 'build_activation_package.py')
README = '''HORUS ACTIVATION-ONLY RELAY
Ubuntu 22.04 / 24.04, Python 3, OpenSSL and system CA certificates are required.
This code package contains no enrollment, account database or private key.
Transfer a separate MAIN-created {enrollment,config} private plan as mode 0600.
Optional wrapper tls:{mode:provided,cert_file:...,key_file:...} selects local files
without changing the signed config wire. Private key bytes never return to MAIN.
Client routes explicitly select HTTP or HTTPS; omitted protocol means HTTPS.
HTTP-only listener plans require no public certificate or private-key files.
HTTP carries activation requests and responses without transport encryption.
For HTTPS listeners, provide a valid TLS certificate and key in config.tls.
The key must have no group write/execute or other-user permissions (0600 preferred).
Certificates must have a system-trusted chain and cover every HTTPS route host.
Existing nodes/proxies may reuse their installed public certificate locally.
Missing, self-signed, expired or mismatching certificates fail the plan.
Fresh certificate issuance and renewal are operator prerequisites.
After source certificate renewal, inspect and apply a new pinned plan to refresh
the independent service copy; no playback certificate or service is changed.
Existing MAIN uses direct PHP routing; it does not need this sidecar.
Existing LB/proxy uses dedicated FREE ports (HTTP 8081, HTTPS 8444 normally).
Shared 80/443 on an existing playback node is unsupported by this package.
Fresh activation-only hosts can use 80/443 only when free.

Inspect as root without changing any services or files:
  python3 install_activation.py --plan-json /root/activation-private.json
Review the exact machine_id, plan_sha256, routes and ports in MAIN.
After approval, pin the observed values (replace the placeholders):
  python3 install_activation.py --plan-json /root/activation-private.json --apply --expected-plan-sha256 PLAN_HASH --expected-machine-id MACHINE_ID
Only horus-activation.service is installed/restarted. Playback services are preserved.
The daemon runs as the horus-activation system user; code and unit stay root-owned.
The relay-to-MAIN connection always uses signed HTTPS, even for HTTP clients.
MAIN is verified by the system CA store plus any MAIN-supplied public CA.
There is no TLS verification bypass, redirect following, offline activation or auth retry.
Public firewall/DNS/certificate issuance are separate operator prerequisites.
Keep the separate enrollment, TLS private key and runtime state out of Git.
'''


def build():
    directory = pathlib.Path(__file__).resolve().parent
    contents = {name: (directory / name).read_bytes() for name in FILES}
    contents['README.txt'] = README.encode('utf-8')
    manifest = dict(schema=1, package='horus-activation-code-v1', files={name: hashlib.sha256(data).hexdigest() for name, data in contents.items()})
    contents['manifest.json'] = json.dumps(manifest, sort_keys=True, separators=(',', ':')).encode()
    output = io.BytesIO()
    with gzip.GzipFile(fileobj=output, mode='wb', mtime=0) as compressed:
        with tarfile.open(fileobj=compressed, mode='w') as archive:
            for name, data in contents.items():
                info = tarfile.TarInfo(name)
                info.size, info.mode, info.mtime = len(data), 0o644, 0
                archive.addfile(info, io.BytesIO(data))
    return output.getvalue()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--output', required=True)
    args = parser.parse_args()
    data = build()
    path = pathlib.Path(args.output)
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(data)
    print(json.dumps(dict(ok=True, path=str(path), sha256=hashlib.sha256(data).hexdigest(), size=len(data))))


if __name__ == '__main__': main()
