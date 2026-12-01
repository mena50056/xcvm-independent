# Independent Horus management interfaces

For the complete original PHP application running on the GUI server, use
[the full GUI profile](FULL.md). Customers install or change their MAIN through
[the setup center](LIFECYCLE.md); vendors create panels and manage subscriptions
through [the platform owner console](MANAGER.md).

The documentation below describes the older optional Streams pilot.

To keep the **existing complete Horus panel** with its original menus, pages,
forms and MAIN login, use [original panel compatibility mode](ORIGINAL.md).
That mode preserves server rendering on MAIN behind the UI access host; it is
distinct from the optional new Streams interface described below.

For multiple independent panels at `https://UI_IP/SER1/`, `/SER2/`, etc., use
[the central registry and hosting guide](REGISTRY.md). It covers per-panel
initial logins, subscription periods, pairing, account recovery and backups.

This optional interface runs on the vendor's hosting. The complete MAIN,
MySQL/Redis, content, load balancers, proxy and playback remain on the customer
infrastructure. The UI host keeps hosted account password hashes, subscription
expiry and an explicitly paired MAIN integration key. It does not need the
customer's database/SSH/cluster root credentials. Authorized management responses
necessarily pass through the gateway; response bodies and credentials must not
be logged by your hosting infrastructure.

This first phase implements the live-stream list/search/pagination, add/edit,
server assignment/parent trees, categories/bouquets, source settings/probe,
IPTV-org search, add-only M3U import with review, control/delete and signed live
preview. Other panel pages have **not** been migrated. Existing installations
keep local management until explicitly switched to hosted management below.
No production switch is performed by adding these files.

## Two servers / two domains

`panel.vendor.example` serves the graphical interface and its small authenticated
gateway. `main.customer.example` remains the customer's complete MAIN: subscriber
authentication, playlists, MySQL/Redis, streaming, LB/proxy and cluster control.
Existing MAIN business permissions stay in the backend; a backend admin identity
is not a locally accessible graphical admin panel.

Playback never traverses the graphical UI server. UI login/subscription status
is not consulted by MAIN subscriber authentication or the media producer. If the
UI host goes offline, management is unavailable while existing and new viewers
continue to use the normal MAIN/LB/proxy routes. MAIN or media-origin failures
remain independent operating failures; UI separation does not make them redundant.

After pairing and checking the hosted interface, enable MAIN's graphical-route
guard as its application user:

```sh
php deployment/manage_ui_mode.php --state /opt/horus_xc/.runtime-state/main \
  --mode hosted --ui-origin https://panel.vendor.example
```

This closes local login, admin pages, aliases and PHP-served admin assets with a
404; it never redirects passwords to the UI domain. The MAIN root becomes a small
JSON service response. `/.well-known/horus-main` provides local readiness and the
fresh-install health checker understands hosted mode. Subscriber/media and cluster
routes are dispatched **before** this management-only guard. No UI-domain request
is needed to accept subscribers or deliver media. Existing nginx asset caches may
still serve old public static files; those files cannot open a management session.
This is route isolation, not a claim that all legacy GUI source files have already
been removed from the MAIN distribution.

Restore local graphical routing with `--mode local`. This operation changes a
private routing config only; it does not delete users, permissions, streams or
customer data, and it does not restart media services. Hosted mode currently
covers the Streams pilot, so complete the other page migrations before switching
a production customer's management access.

## Pair one customer

1. Deploy the matching MAIN source including `runtime/hosted-connect.php`,
   `HostedStreams.php`, `ConnectProtocol.php`, and the opt-in route in `router.php`.
   No database migration is needed. Without `connect/grants.json`, that endpoint
   returns 404 before loading MAIN. Playback routes remain unchanged; local UI
   routing follows the explicit management-mode setting above.
2. As MAIN's application user, create a scoped integration for an enabled admin:

   ```sh
   php deployment/manage_connect.php --state /opt/horus_xc/.runtime-state/main \
     --actor 1 --label 'Customer MAIN' --export /private/pairing.json
   ```

   The state/export must be outside any web root. Use a dedicated admin and its
   existing advanced permissions to narrow access. `--read-only` limits the
   integration to reading (authorized preview included). Every request reloads
   the admin and checks MAIN permissions; disabling it revokes existing links.
3. Transfer the mode-0600 export to your UI host securely. Serve `public` only;
   keep `server` and `runtime/ConnectProtocol.php` outside the document root.
   `python3 deployment/build_hosted_ui.py --output /private/horus-ui.tar.gz`
   creates the standalone distribution with source/license notices.
4. Provision a UI account as the dedicated PHP-FPM user. The password comes from
   stdin, **not** a command-line argument. Prefer a protected password file/secret
   manager input. Use a different integration key per hosted account.

   ```sh
   php hosted-ui/server/provision.php --state /var/lib/horus-ui \
     --origin https://ui.example.com --username customer1 \
     --main https://main.customer.example --grant /private/pairing.json \
     --expires 2027-12-01 < /private/new-ui-password
   ```

   Set `env[HORUS_UI_STATE] = /var/lib/horus-ui` in a dedicated PHP-FPM pool with
   `clear_env = yes`, its own socket/user and `display_errors = off`. Set
   `request_terminate_timeout = 125s`. Follow `nginx.conf.example`; use PHP 8.3+
   with curl. The PHP development server is for isolated QA only.
5. A publicly trusted HTTPS certificate on MAIN is recommended. For an IP/private
   certificate, securely obtain and verify its public CA/certificate, then pass
   `--ca /private/main-trusted-ca.crt`. TLS verification is mandatory. Redirects
   and user-entered gateway destinations are never followed. Delete the temporary
   pairing export and password input after successful pairing.

With a reverse proxy, configure `--trusted-proxy EXACT_IP` only when that proxy
overwrites `X-Real-IP` and `X-Forwarded-Proto` and the PHP listener is inaccessible
directly. The nginx/FPM example needs no trusted-proxy option. Viewer IP is signed
by the gateway; preview must reach LB/proxy from that same public IP. The UI host
does not relay video, start stopped streams merely by listing, or bypass the
configured proxy requirement. HTTPS must work on the viewer-facing media origin.

## Revoke / recover

`php hosted-ui/server/provision.php --state /var/lib/horus-ui --disable customer1`
revokes the UI login and active sessions. Re-provisioning rotates the session
version/password. On MAIN, `manage_connect.php --state ... --revoke KEY_ID`
revokes that integration. Rotate by creating a new link and provisioning it;
then revoke the old key. Never publish state files in GitHub/release archives.

Hosted subscription expiry only blocks this UI account. It does not stop live
streams or delete data. Root on the customer MAIN can replace its local software;
hosting the UI cannot make the customer-owned MAIN impossible to modify.

Signed requests expire after five minutes and have a single-use nonce. Mutations
are serialized per integration and retain request IDs/results. A lost response
must be retried with the **same** request ID/body; the browser does not auto-retry
writes. Interrupted mutations return an uncertain-state error. Review MAIN state
before submitting a new command. Import reports each row separately and never
matches/overwrites existing content. Retain `connect/results` for the integration
lifetime (archive after revoking its key); do not clear it to retry a mutation.

Back up MAIN connect grants/results and UI private state encrypted outside web
roots. These are security-sensitive; the project source backup does not include
them. Add log-in and management audit/rate-limit monitoring at your HTTPS gateway.
For an Internet launch, enforce MFA at your access proxy, restrict the MAIN bridge
to your UI egress IP in the firewall, and finish the remaining page migrations
before replacing access to the legacy panel.

## Checks

`php tests/hosted-connect.php` exercises tampering/replay/revocation/scope and
mutation idempotency. `node --check hosted-ui/public/assets/app.js` checks the UI.
Run the real MAIN/LB and desktop/mobile acceptance checks on isolated QA before
publishing or pointing a production domain at this pilot.

Existing repository and third-party licenses/attribution remain applicable.
See the included `LICENSE`, `NOTICE.md`, and `public/assets/NOTICE.txt`. Hosting
the interface does not remove source-distribution/network-use obligations.
