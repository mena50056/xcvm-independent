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
