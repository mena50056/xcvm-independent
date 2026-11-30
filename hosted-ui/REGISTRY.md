# Central registry and IP/SER1 panel hosting

The UI server can host `/SER1/`, `/SER2/`, `/SER3/`, etc. Each prefix uses a
separate PHP-FPM worker user, Unix socket and private snapshot/session directory.
The shared application source is read-only. Each panel points to its own MAIN;
customer MySQL/Redis/content databases are not copied into the registry.

The vendor registry is a private SQLite database using WAL, full synchronization
and transactions. It stores panel IDs, origin/path, MAIN connection metadata,
initial/registered account password hashes, session versions, subscription
start/expiry and an audit trail. MAIN integration secrets use AES-256-GCM with
the panel ID as associated data. The random 32-byte master key is outside the
database in a mode-0600 file. Tenant workers cannot open the registry or the key;
they only read their own mode-0600 runtime snapshot.

The standard initial username is `admin`, with a **different random password
for every panel**. There is no shared support password or hidden recovery login.
Creation/reset writes credentials to a private receipt file, never stdout/audit
logs. Password recovery issues a fresh password and changes the session version,
invalidating old sessions. Subscription changes are exported immediately and
checked on every UI request. They never change MAIN subscriber accounts, stop
streams, or contact a media server to enforce UI subscription status.

## Deploy isolated prefixes

Use PHP 8.3+ FPM/CLI with curl, mbstring, OpenSSL, PDO SQLite and session support.
Inspect the host first and preserve existing AI/MAIN services. Unpack the verified
UI-only distribution into `/opt/horus-ui/app`, owned by root and readable by the
worker users. The private state belongs outside the document root.

```sh
python3 deployment/setup_hosted_panel.py --panel SER1 --plan
sudo python3 deployment/setup_hosted_panel.py --panel SER1
sudo python3 deployment/setup_hosted_panel.py --panel SER2
```

The installer writes **its own** `horus-ui-fpm.service` and FPM configuration
under `/etc/horus-ui/`; it does not put pools into another application's FPM
master or reload nginx/AI/MAIN. Review/include the generated nginx fragments
inside the UI IP's verified TLS vhost (`nginx-multiple.conf.example`), run FPM and
nginx configuration checks, then enable the UI service and gracefully reload
only the relevant web server. Keep the existing certificate/renewal setup.

## Register a panel and its first login

As the UI host administrator, with the source at the paths above:

```sh
php8.3 hosted-ui/server/manage_registry.php --state /var/lib/horus-ui/registry \
  --command create --panel SER1 --origin https://UI_IP --days 30 \
  --credentials-out /root/horus-ui-receipts/SER1-initial.json
```

Use the actual HTTPS IP origin, without the `/SER1` path. The generated path is
`/SER1/`. `--days` sets that panel's independent initial period; it is editable.
Snapshots default to `/var/lib/horus-ui/panels`. When the per-panel Linux account
exists, the CLI applies its ownership automatically. Initial setup should create
the panel worker/state container before registering the panel. The service-state
parent directories must allow traversal to each worker's own private directory.

An unpaired panel has a working initial login and an explicit pending-MAIN page.
It does not show fake content or silently attach to another customer's MAIN.
After deploying/verifying MAIN's signed bridge, securely transfer its private
integration export and pair this panel:

```sh
php8.3 hosted-ui/server/manage_registry.php --state /var/lib/horus-ui/registry \
  --command pair --panel SER1 --main https://MAIN_IP \
  --grant /root/private-SER1-integration.json --ca /root/MAIN-public-CA.crt
```

Omit `--ca` when MAIN uses a publicly trusted certificate. TLS verification is
mandatory. The existing single-panel `provision.php` remains available for legacy
standalone installs; registry-managed panels should use registry commands.

## Periods, recovery and backups

```sh
# Replace SER1's period with 90 days from now; export immediately.
php8.3 hosted-ui/server/manage_registry.php --state /var/lib/horus-ui/registry \
  --command subscription --panel SER1 --days 90
# Add --disabled to suspend this graphical panel only.

php8.3 hosted-ui/server/manage_registry.php --state /var/lib/horus-ui/registry \
  --command reset --panel SER1 --username admin \
  --credentials-out /root/horus-ui-receipts/SER1-reset.json

python3 deployment/backup_hosted_registry.py
```

Backups use SQLite's consistent snapshot operation and retain 14 days by default.
Install/enable the supplied `registry-backup.service.example` and timer under
their `horus-ui-registry-backup` names for daily backups. Every private database
backup has a separate `.master.key` companion. Both are necessary for recovery;
keep an encrypted copy off the UI host when an external destination is available.
Database snapshots contain password hashes and encrypted integration secrets;
the companion key remains highly sensitive and is never a public download.

Restore to a **new** private directory, validate it and export the panel snapshots
before switching UI workers. Existing registry directories are never overwritten:

```sh
php8.3 hosted-ui/server/manage_registry.php --command restore \
  --state /var/lib/horus-ui/restored-registry \
  --from /private/registry-backup.sqlite \
  --key-file /private/registry-backup.sqlite.master.key
```

Restore verifies database integrity, schema and master-key identity and revokes
previous session versions. `--command export --panel SER1 --snapshots ...`
regenerates runtime files. `--command list` shows registry metadata, while
`--command audit --panel SER1` shows creation, pairing, period and recovery events.
This restores UI/control metadata; customer MAIN business-data backups are a
separate responsibility and are not part of this registry.

When moving the UI server/IP, use `--command rehost --panel SER1 --origin
https://NEW_UI_IP` for each panel. This exports the new origin and revokes old
UI sessions while retaining MAIN links, passwords and subscription dates.
Update any MAIN-side egress-IP restrictions as part of that move.

Path prefixes share one browser origin. Server-side account/key/session isolation
is enforced, but paths are not separate browser origins. All prefixes must run
the trusted shared code; do not host customer-supplied scripts under this origin.
Separate hostnames remain an optional stronger browser boundary later.
