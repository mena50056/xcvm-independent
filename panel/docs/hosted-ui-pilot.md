# Hosted Horus UI: first phase acceptance, 2026-11-30

## Result and boundary

The independent live-stream management UI and its small session gateway run on
a separate host from MAIN. MAIN still owns all business data, MySQL/Redis,
content sources, native load balancers, streaming controls and media delivery.
The hosted login/subscription is separate from MAIN admin authentication.

This is an opt-in **Streams pilot**, not a migration of all panel pages and not
a production deployment. The legacy local UI remains available. The bridge is
disabled when its private grant config is absent; it requires no schema changes.
See `hosted-ui/README.md` for pairing, hosting and revocation instructions.

## Verified on isolated QA

- Separate HTTPS UI gateway, freshly installed MAIN and native-only LB, agent
  `0.16.0-independent.4`. Only private owned QA addresses were contacted.
- Real add/edit and add-only M3U import/review, including category/bouquet and
  server assignment. Partial API edits retain source, headers, booleans, server
  trees and bouquet membership. Saves do not start or restart a channel unless
  the explicit restart-after-save option is selected.
- Native source probe identifies the synthetic source's H264 video and AAC
  audio. Start/stop are accepted first and then confirmed by polling actual
  state. Repeating the same write ID/body returns the earlier result.
- An actually restricted MAIN admin can list streams but cannot save or stop
  them. Disabling that admin blocks its link immediately; the temporary
  authorization-test user/group were removed afterward.
- The independently hosted player fetches IP-bound, short-lived media directly
  from the native LB. Video dimensions and advancing playback time were checked.
  Existing required-proxy route tests remain green; no origin bypass was added.
- Headless Chrome at 1440, 390 and 320 pixels: list, sidebar and editor fit the
  viewport; mobile rows expose controls without horizontal page/table scrolling.
  Actual form add/probe/delete/edit, import and logout succeed; zero JS exceptions.
- Separate hosted accounts use different integration credentials. Expiring one
  subscription does not affect another account. Session version changes and
  logout revoke sessions; Origin/CSRF, rate limiting and secure transport enforced.

## Reproducible checks

```sh
php tests/hosted-connect.php
python3 tests/hosted-bridge.py
python3 tests/hosted-gateway.py
python3 tests/hosted-package.py
node --check hosted-ui/public/assets/app.js
php tests/admin-preview.php
python3 tests/static-assets.py
python3 deployment/test_bootstrap.py
python3 deployment/test_packaging.py
```

The security tests cover signature tampering, viewer-IP substitution, stale and
replayed requests, revoked grants, operation scope, uncertain/interrupted writes,
idempotency conflicts, private-file permissions, hosted tenant mapping and session
expiry. The UI archive uses an explicit file allowlist and includes source/license
notices. Runtime state, credentials and the customer backend are excluded.

Production has not been contacted or changed for this phase. Before going live,
choose the actual UI domain/hosting, provision a dedicated integration/admin,
verify trusted HTTPS on MAIN and media origins, and apply the documented access
proxy/MFA and network restrictions. Remaining panel pages and richer account/
subscription administration follow as separate migrations; they are not claimed
complete by this pilot.

## UI outage and MAIN-only operation

An additional real QA check enabled hosted-only management routing on MAIN, then
paused the separate UI gateway process. The UI was confirmed unavailable. An
already open MPEG-TS connection continued receiving valid transport packets, and
MAIN issued a fresh subscriber playlist and accepted a new viewing connection.
The original producer/monitor PIDs were unchanged. The UI process was resumed
after the check. No production host was contacted.

Local MAIN graphical login/admin/alias routes returned 404 in this mode, while
MAIN readiness returned 200 and the signed management bridge remained usable.
`manage_ui_mode.php` changes only private routing config; backend user/permission
records and business data remain in MAIN. It supports restoring local routing.
`python3 tests/management-mode.py` covers safe defaults, paired-UI prerequisites,
GUI closure, origin validation, restoration and independent MAIN health routing.

## Independent IP prefixes and central vendor registry

The next QA phase added `/SER1/`, `/SER2/` and `/SER3/` with a central private
SQLite registry. Real HTTPS requests to separate PHP workers proved that login,
logout, CSRF tokens, cookies and MAIN signing keys are scoped to the selected
panel. Disabling one subscription left the other panel active. Registry checks
verified unique initial admin passwords, encrypted MAIN secrets, logged password
recovery and database/master-key backup/restore with session invalidation.

Headless Chrome kept SER1 and SER2 open in one browser simultaneously. SER1
managed the real isolated MAIN/LB; SER2 showed its independent pending-MAIN page.
The prefixed interface fit 1440, 390 and 320-pixel viewports, and the lazy-loaded
player continued playing real media from the QA LB. There were no JS exceptions.

The deployment helper prepares separate worker users, Unix sockets, snapshots
and a dedicated UI FPM master. It does not reload AI, MAIN or shared nginx.
See `hosted-ui/REGISTRY.md` for the vendor-only CLI, initial credential receipts,
subscription updates, recovery and private daily backup instructions.
