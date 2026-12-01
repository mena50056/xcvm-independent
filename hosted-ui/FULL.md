# Original PHP GUI on a separate host

This opt-in profile executes the original admin and reseller controllers, templates, assets,
login, two-factor checks and page permissions on the GUI host. It does not proxy
HTML to MAIN. Business data, Redis, streaming control, installers, background jobs,
backup creation and restore continue to execute on the customer's MAIN.

The older `ORIGINAL.md` profile is a compatibility relay. Its production
configuration is not changed by building or testing this profile.

## Private application boundary

One verified HTTPS connection per GUI PHP request upgrades to `horus-ui-core-v1`.
The loopback-only MAIN management service authenticates a signed, time-limited,
replay-protected handshake and an allowed GUI peer IP before starting a fixed
PHP data worker. A MAIN grant is a **trusted application credential**: the original
GUI needs full application database access. It must never reach browser JavaScript,
public assets, logs or another tenant's pool. This is not a public SQL/API endpoint.

The worker retains real PDO/Redis connections, transactions, resource locks and
object references for that request. A service allowlist excludes arbitrary PHP
class and shell execution. The GUI receives neither MySQL/Redis connection
credentials nor MAIN's master key. Native user authentication and permissions
remain mandatory. MAIN revalidates the authenticated native account for every
logical GUI request. Disable/revoke a grant to close management access; streaming
does not depend on this service. Writes are never transparently retried.

Native reseller and additional admin access codes open below the panel prefix,
for example `/SER1/RESELLERCODE/login`. Their PHP sessions have distinct secure
cookie names and paths. Code enablement, group membership and IP whitelists are
checked on MAIN; non-GUI code links still point to MAIN's subscriber/player APIs.

## Backups belong to MAIN

SQL files, checksums, safety copies before restore, off-site uploads and restore
test jobs stay on MAIN. SQL bytes and their checksum metadata are synchronized
to MAIN storage before reporting successful creation. A GUI download streams bounded chunks from MAIN to the
administrator's browser; it creates no SQL file on the GUI server. Downloads
disable nginx response buffering; the full profile also disables FastCGI
response temp files, so large SQL exports cannot spill to GUI disk. Encrypted MAIN
recovery bundles include MAIN's management mode and private runtime grants, but
do not include the vendor's central registry or other customers' keys. The central
registry has its own vendor recovery procedure and must not be copied into a
customer's backup.

## Build and prepare

1. Back up MAIN data/configuration and the current GUI deployment before changing
   service configuration. Retain the prior source release for rollback.
2. Build the data service with `cd native/management && go build -trimpath .`.
   Deploy the verified Linux binary as `runtime/bin/horus-management` on MAIN,
   together with `runtime/ui-main`, `runtime/ui-shared` and the matching source.
3. Use `deployment/setup_main_management.py --plan` to review a loopback service
   unit and an exact HTTPS nginx location restricted to the GUI peer IP. Include
   that location in MAIN's TLS vhost and run nginx/FPM checks before reload.
4. As MAIN's service owner, run `deployment/manage_ui_runtime.php --command grant`
   with `--state`, `--origin`, `--peer`, `--ui-root`, `--base-path /SER1`,
   `--main-code-id` and a **new file** under a private `0700` directory via `--out`.
   The code ID must name an enabled native admin access code. Import that private
   export into the vendor registry with `--command pair-runtime`, the MAIN origin
   and its verified public CA/certificate. Delete transfer copies securely after
   import. No secret is printed by these commands. After validating the TLS vhost, run
   `systemctl daemon-reload` and `systemctl enable --now horus-main-management`
   so the private management service also starts after a MAIN reboot.
5. Build with `python3 deployment/build_full_ui.py --output /private/new-ui.tar.gz`.
   The archive contains the original source and a file hash manifest, generated
   service adapters and no customer state, SQL, streaming executables or keys.
6. Use a dedicated PHP 8.3+ profile. Run `hosted-ui/full/check_runtime.php` using
   that profile: XML/DOM, curl, mbstring, PDO MySQL/SQLite, sodium, GD, ZIP,
   igbinary and other reported dependencies must be present. **Do not load the
   native Redis extension in the GUI profile**; the GUI's Redis facade uses MAIN.
   `deployment/build_full_ui_php.py` builds a separate `runtime/php-full` from the
   pinned official PHP source archive and a checksum-verified PHP 8.3 igbinary
   module. It preserves the existing PHP profile and restarts no service. Pass
   the resulting CLI and FPM paths explicitly to `setup_full_ui.py`.
   Keep `openssl.capath=/etc/ssl/certs` in both GUI and provisioning CLI profiles.
   MAIN's exported leaf/intermediate chain augments the system trust roots;
   retaining the hashed CA directory also supports public IP certificate renewal.
7. Export this panel's registry snapshots to its private pool state. Review
   `deployment/setup_full_ui.py --plan`, then install the isolated pool and TLS
   location. OS command execution and process signalling are disabled in GUI PHP.
   Keep the old application and configuration until acceptance is complete.

The per-panel registry subscription gates the graphical application only. Native
MAIN credentials continue to authenticate the original panel; the registry's
recovery account does not silently replace or reset a native MAIN administrator.
Changing the GUI origin requires updating the signed MAIN grant as well as the
registry. A registry reset alone is not a native MAIN password reset.

## Acceptance and rollback

The isolated acceptance run covered 118 admin and 24 reseller page routes using
PHP-FPM under a restricted Unix account, with 1440/390/320-pixel layouts. It also
covered native saves, M3U upload/review/import, two-factor and recovery-code login,
role restrictions, account revocation, MAIN-only backup/download/restore and
channel stop/start with working playback. With MAIN's admin/reseller MVC source
absent and both GUI workers and the management broker stopped, existing and new
viewers continued without changing producer PIDs. These are fixture results;
building this profile does not deploy it to production.

Use isolated MAIN/node fixtures first. Check native login/logout, two factors,
permissions, tables, saves, uploads/imports, node control, playback preview, backups,
restore, scoped cookies and desktop/mobile pages. Keep MAIN's admin/reseller controllers
and templates outside its active tree during the test: local GUI rendering
must still work. `X-Horus-UI-Renderer: local-php` identifies that renderer.

Stop both GUI PHP and the private management service during a streaming test.
Existing media, new playlist authorizations and new viewers must continue, with
producer PIDs unchanged. Test management failure and recovery independently.

`deployment/build_headless_main.py` can derive an optional MAIN archive without
the original admin/reseller MVC files from an already verified MAIN release. Do not remove
subscriber/player or media endpoints. Custom third-party modules that execute OS
commands or ship additional GUI code require the corresponding distributed
module adapter/deployment; their code cannot safely be treated as a generic RPC.

Rollback changes the GUI location/pool to the saved release and revokes the new
management grant. Restore MAIN's saved admin/reseller MVC files only when reverting to the
older HTML relay. Do not restore a database merely to roll back GUI source.
