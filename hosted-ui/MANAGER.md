# Platform owner console

`/manager/` is a separate owner application for the vendor hosting the panels.
It supports client details, new isolated panels, subscription extension or period
replacement, suspend/reactivate, setup-password recovery, credential acknowledgement,
task recovery, audit history and owner-password changes. English is the default;
Arabic, French and Spanish are complete selectable translations in both the owner
console and the customer setup center. The selected
language persists in the browser and Arabic switches the layout to RTL.

The owner account is independent of customer setup accounts and native MAIN
administrators. Suspending a panel blocks its interface and setup-center access;
it never contacts MAIN to stop streams, delete data or reset the native administrator.
Renewal adds days to `max(now, expiry)` and keeps suspension state. Reactivation
changes suspension state only. Period replacement counts from today. Pending MAIN
setup tasks must finish or be cancelled before conflicting owner edits.

## Privilege boundary

The `horus_manager` PHP-FPM user cannot read the global registry, its encryption
key or root worker state. OS execution is disabled in graphical PHP. Requests are
CSRF protected, require the current owner password, and are signed and encrypted
to a root worker. The worker performs a fixed set of registry/pool operations;
neither SQL nor arbitrary commands are accepted from a browser. Only a new-panel
creation gracefully reloads the graphical tenant FPM service and nginx. MAIN,
media producers, MySQL, Redis and Ollama are never restarted by this worker.

Root-only registry receipts make creation, renewal and password reset idempotent
across crashes. Passwords are encrypted to the owner's private reply key before
publication and do not appear in overview/audit responses. Acknowledgement removes
the recoverable receipt. A failed export/reload after a commit is shown as needing
attention and can resume safely. Existing panels and unknown service configurations
cannot be overwritten. Changes made concurrently require a fresh panel revision.

## Prepare and validate

Use the full GUI PHP 8.3+ profile with sodium, PDO SQLite, OpenSSL and CLI process
support. Deploy the matching full GUI source. Review:

```sh
python3 deployment/setup_manager.py --plan \
  --origin https://UI_IP \
  --php /opt/horus-ui/full-runtime/runtime/php-full/bin/php \
  --fpm /opt/horus-ui/full-runtime/runtime/php-full/sbin/php-fpm
```

Omit `--plan` and supply `--receipt /root/horus-owner/initial.json` to configure.
This writes a unique initial owner password into a new private file and does not
reload any service. Include `/etc/nginx/horus-ui-manager.conf` inside the verified
GUI HTTPS vhost, run `nginx -t`, enable `horus-ui-manager-fpm`,
`horus-ui-manager-worker` and `horus-ui-manager-monitor`, and gracefully reload nginx. The tenant vhost must
already include `/etc/nginx/horus-ui-panels/*.conf`. Existing tenant configuration
must match the full GUI profile. No port or MAIN configuration change is needed.

Validate on an isolated host first: all four languages, 1440/390/320 px layouts,
native customer-center login, creation/export, renewal, suspension/reactivation,
recovery, task retry, stale session/revision rejection, CSRF and tenant isolation.
`php tests/manager.php` and `python3 tests/manager-deployment.py` cover the core
boundaries. Back up the registry and its key, root manager state/reply keys and
the owner web account before publishing or recovering the application. These are
vendor metadata backups; customer SQL remains on customer MAIN.

Owner recovery is a root CLI operation using `deployment/manage_manager.php`
with `--reset`, the same state/web-state, and a new private receipt path.
It revokes prior owner sessions. It does not reset any customer account.

## Owner account security

Open **Your account** for authenticator enrollment, recovery codes, active sessions
and the security log. English remains the first-visit default; every security
screen and error is available in English, Arabic (RTL), French and Spanish.

Enrollment requires the current password and a valid six-digit TOTP before it
becomes active. The QR code is generated locally with the existing MIT-licensed
QR library; no enrollment data is sent to an external service. TOTP uses RFC 6238
HMAC-SHA1, 30-second steps and a one-step clock window. Accepted time steps cannot
be reused, including across browsers or processes. Keep the GUI host clock synced.
Password-only authentication then creates a five-minute verification challenge,
with no access to panel data, receipts, security settings or the worker queue.
Second-factor failures are limited across the owner account to ten per fifteen
minutes; changing IP or repeating a successful password step does not reset it.

Ten random 80-bit recovery codes are displayed once, with copy/download support.
Each code is accepted once, **after the password**. Only hashes are persisted.
Regenerating codes replaces the entire set. Password changes, disabling MFA,
replacing codes and session revocation require password confirmation plus a new
authenticator code or an unused recovery code when MFA is active. MFA changes,
code replacement and password changes invalidate all other owner sessions and
pending challenges. Password changes preserve MFA. These operations do not
change any customer or native MAIN account.

The authoritative private `security.sqlite` records opaque session identifiers,
hashed cookie identifiers, IP/user-agent metadata and bounded security events.
The console never exposes session cookies or token hashes. Each request checks
revocation and server-side time limits: 30 minutes without requests, an absolute
8 hours, and at most 20 active sessions. Automatic overview refresh counts as
a request. You can end one session (including the current one) or all other
sessions. Existing pre-upgrade logins must sign in again once because they have
no authoritative session entry. Customer sessions are unaffected.

Keep the entire private owner web-state directory in the vendor recovery backup,
including **`owner.json` and `security-key.json` together**. The latter encrypts
the TOTP secret using sodium authenticated encryption. Never commit either file,
PHP sessions, recovery-code downloads, cookie jars or `security.sqlite`. A missing
or corrupt encryption key fails closed; it is never silently replaced for an
active factor. Restore the matching key/account backup or use root recovery.
Stop only the manager FPM/worker while taking a consistent owner-state snapshot;
customer GUI, MAIN and streaming services can continue running.

Root `manage_manager.php --reset` resets the password and invalidates sessions
while **preserving MFA**. If the owner has lost both the authenticator and every
recovery code, explicitly add `--reset-mfa` together with `--reset` and a new
root-private receipt path. This is a local root break-glass operation, never a web
API. The owner must enroll again afterwards. Recover matching state and source
together when rolling back a deployment; old source cannot enforce the new MFA
policy. Do not install this version in production before isolated acceptance and
the source push have been reviewed.

Validation includes `php tests/manager-security.php` (RFC vectors, encryption,
recovery and session bounds) and `python3 tests/manager-http.py` (two-step access
boundaries, replay, concurrent recovery consumption, rate limits, expiry,
password rotation and revocation), plus real TLS/FPM browser checks at desktop
and mobile sizes. These tests use disposable/isolated owner accounts, never the
production owner or customer databases.

## Operations center and client pages

**Operations** shows subscription access, graphical-interface availability,
authenticated MAIN connectivity, setup progress, local-backup observations and
internal incidents. A client name opens its own shareable `#client/PANEL_ID` page
with contact/notes, existing management actions, setup-center link and incident
history. English is the default; every new screen is translated into Arabic,
French and Spanish. An expired interface subscription can coexist with a healthy
MAIN: expiry never stops IPTV. A suspended account, failed GUI check, MAIN link
failure and unverified/stale data are distinct states.

The root-only **separate monitor service** probes clients concurrently, bounded by
the configured concurrency and per-client deadline. Its children issue one HEAD
to the registered GUI origin and exactly three read-only MAIN operations: `health`,
`BackupService::newestBackup()` and `BackupIntegrity::status()`. Existing full MAIN
runtimes support these calls. There is no browser-supplied URL, command, SQL,
backup download, stream control or automatic repair. TLS peer/hostname checks and
the existing signed runtime grants remain mandatory; redirects are not followed.
The diagnostic transport caps response frames at 64 KiB. Normal GUI requests retain
their existing frame/time limits. Backup timestamps/states are observations of
local metadata, not a restore test; SQL files stay on the customer MAIN.

The manager's existing worker publishes cached projections from durable metadata.
Owner HTTP requests never wait for MAIN, and fetch at most 50 requested client
projections. A compact panel-status index permits accurate filters beyond the
first page; customer details and histories are not duplicated into the overview.
The atomic operational cache is rebuildable and skips per-file fsync; account,
credential and queue writes retain their durable default, and SQLite operational
state uses synchronous FULL. A stale projection or stopped monitor is explicitly
unverified. Rebinding MAIN invalidates old observations. Re-enabling checks requires
fresh observations before presenting current health again.

Default policy: checks every 60 seconds, an 8-second MAIN deadline (plus a bounded
GUI/setup allowance), concurrency 4, three consecutive failures before an outage
incident, backup age 48 hours, low disk threshold 10%, and subscription reminders
at 7/3/1 days. Owner password confirmation is required to change policy or acknowledge
an incident. Revisions reject stale edits and durable action receipts prevent
replaying a setting change. Acknowledgement records awareness; it neither repairs
an issue nor suppresses a later outage or reminder escalation. Repeated failures
update one incident; a successful observation closes it and preserves history.
Changing operational policy never changes client credentials, expiry dates or MAIN
services. Notifications in this version are internal to the owner console.

For an **existing** deployment, deploy the matching full GUI source first, then:

```sh
python3 deployment/setup_manager_monitor.py --plan \
  --config /var/lib/horus-ui/manager/config.json
```

After isolated acceptance, omit `--plan`, reload systemd and enable/start only
`horus-ui-manager-monitor`. Restart only the owner FPM and its existing worker
to load the updated publisher; no customer FPM, nginx, MAIN, media or Ollama restart
is required for this update. Fresh `setup_manager.py` configurations include all
three owner units. The monitor installer preserves unknown existing unit files.
For GUI domains whose peer cannot be inferred, supply `--peer GUI_IP`; the existing
root lifecycle configuration is another trusted peer source. A private GUI CA can
be set in the root manager configuration as `monitor_ui_ca` pointing to a root-owned,
non-writable CA file. Certificate verification must remain enabled.

Include root `monitor.sqlite` and its WAL-consistent SQLite backup in vendor
recovery alongside the existing manager and registry keys/state. No new integration
key is exposed to owner FPM. Operational projections are private and reconstructible.
New tests: `php tests/manager-monitor.php` covers incident/state/policy semantics
and 1,000-client projection size; `sudo python3 tests/manager-monitor-probe.py`
uses a disposable signed TLS backend to exercise certificate refusal, denied links,
oversized replies, backend data failure, timeouts and concurrent healthy-client
progress. The latter changes no system account/service or production host.
