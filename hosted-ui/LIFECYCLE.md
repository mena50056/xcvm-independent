# Customer MAIN setup

Each customer uses `/SER1/control` with their per-panel subscription/recovery
account. This page works before a MAIN exists and while MAIN is unavailable.
English is the default language. English, Arabic, French and Spanish are selectable,
with a saved browser preference and RTL layout for Arabic. The platform owner can
create panels and manage periods through [the owner console](MANAGER.md).
An unpaired original GUI sends its first sign-in here. Once paired, the original
panel stays unchanged; its account menu links to this setup center.

The customer can install a fresh MAIN, connect another existing Horus MAIN, or
perform a clean application reinstall on the currently bound MAIN. A change of
binding preserves the previous server and its data. It does not silently copy
databases, change public viewing URLs or reimage the VPS operating system.

## Automatic workflow

1. The customer enters the server's IPv4, SSH port and root password over HTTPS.
   An isolated PHP pool seals the request to a separate root worker's public
   key. It executes no SSH or OS command itself.
2. For a new SSH identity, only a handshake runs. The customer must approve its
   fingerprint before the password is sent to that server. A changed identity
   displays its previous pin and requires a new explicit customer approval before
   any password authentication. Host authentication then precedes OS and installation
   checks. The supported fresh platform remains Ubuntu 22.04 amd64.
3. The customer reviews the plan and confirms it using their panel password.
   Reinstall requires `RESET <IP>` and is restricted to the panel's current MAIN.
4. The worker transfers a verified private MAIN image, checks its SHA256 remotely,
   and launches a fixed durable systemd job. Status continues after the browser
   closes. Reconnection reads the original job rather than repeating a reset.
5. Installation configures the MAIN data worker, private GUI peer, TLS trust and
   runtime grant automatically. GUI pairing is activated only after verified TLS
   and an authenticated data-worker health check. Initial native administrator
   credentials are sealed to that tenant's pool and removable after acknowledgement.

Raw installation logs and SQL backups stay on customer MAIN. Jobs contain no raw
SSH password or SQL export. Reinstall backs up the dedicated MAIN's databases,
configuration, source, service definitions and Redis snapshot locally before
clearing application data. Failure after this point attempts automatic rollback;
the status must distinguish a completed reset from failure and recovery.

The installer refuses unassigned IPs, unsupported OS versions, another tenant's
server, a GUI/proxy host and unrelated application/database deployments. A fresh
reinstall does not format the VPS disk. Reimaging an OS requires the VPS provider's
own API and is outside this workflow.

## One-time platform preparation

This is operator setup once per platform/source version, not work for each new
customer. Prepare a matching MAIN release and Linux management binary, then run
`deployment/build_lifecycle_catalog.py` to make the private hosted image/catalog.
No GitHub release is published by that command.

Use a dedicated CLI PHP profile with SSH2, sodium, curl, OpenSSL and PDO SQLite.
It is separate from the graphical FPM profile, where OS execution remains disabled.
Run `deployment/setup_lifecycle.php --plan` with the registry, worker state,
snapshot root, GUI app root, CLI PHP, catalog and public GUI peer paths. Review and
install the dedicated `horus-ui-lifecycle.service`, then enable it. Existing AI,
streaming and database services are not restarted on the GUI host.

The registry exports `control.json` for every current and future panel once the
worker is configured. Tenant pools receive only their own signing key and public
worker key. A root-only supervisor validates the active account/subscription
against the central registry, serializes jobs per tenant and target, and runs
bounded concurrent job workers. A subscription expiry blocks management, not
customer streaming.

Back up the vendor registry/master key and the root provisioning state/master
keys using the vendor recovery process. Customer MAIN backups must never contain
another customer's registry, credentials or job state.

Validate fresh install, reconnect, server replacement, reinstall and rollback on
disposable VMs before activating this service on a production GUI host.

Existing-server connection requires the hosted-full MAIN runtime; it changes the
authenticated GUI grant and its management endpoint only. It does not upload a
release, overwrite business code, downgrade a newer MAIN or restart media units.
An older standalone installation must be upgraded to the separated runtime first.
Terminal jobs remove verified installer archives/staging files, while retaining
customer SQL backups, old installation snapshots and diagnostic logs on MAIN.
