# Original Horus panel on a separate access host

This compatibility mode presents the **existing complete Horus panel** under
`https://UI_IP/SER1/`. It keeps the original templates, menus, JavaScript,
tables, forms, per-user preferences, MAIN logins, permissions and two-factor
authentication. It does not replace them with the optional Streams pilot.

The UI host terminates its own verified HTTPS, checks the central panel period,
and relays only `/SER1/` to the paired MAIN's `/horus_xc/`. Native MAIN sessions
are isolated by the panel cookie path. MAIN's HTTPS certificate is verified;
redirects, absolute panel prefixes and cookies map back to `/SER1/`. Playback
URLs keep their native LB/proxy destinations. Requests are never automatically
retried against another upstream.

**Boundary:** original PHP controllers/templates still execute on MAIN in this
mode. This is complete visual/functional compatibility through the UI host,
not completion of a physical frontend/backend separation. Moving PHP rendering
off MAIN requires a separate API migration while retaining these exact views.
Do not describe this mode as removing all admin source from customer machines.

## Accounts and central subscription

Log in with the panel's **existing MAIN credentials**. No SSO, password reset,
new MAIN user or 2FA bypass is introduced. The central registry's initial admin
receipt belongs to its optional standalone gateway; it does not replace an
existing MAIN password. Account/credential recovery must remain explicit.

The root-only registry remains authoritative for the hosting period and pairing.
Its exported account's enabled/start/expiry fields are checked by an internal
nginx subrequest. Changing or expiring the period closes graphical access only.
The subscription check is not an admin login: MAIN's native authentication and
authorization remain mandatory. The check denies an export that points to a
different MAIN, and rejects foreign Origin headers. Registry snapshots retain
their per-panel worker ownership; the master key/database are not web-readable.

## Configure and review

An IP-only MAIN certificate requires nginx with IP SAN upstream verification.
The old Ubuntu nginx 1.18 cannot verify that identity correctly. On an otherwise
dedicated UI nginx, stage the repository's checksum-pinned official binary with
`python3 deployment/setup_ui_nginx.py`, inspect its separate config/service
override, then reload systemd and restart **UI nginx only**. The distro binary
and config remain available for rollback; no MAIN, proxy, LB or AI service is
restarted. The new config excludes incompatible distro dynamic modules. Keep
`proxy_ssl_verify on`; never suppress certificate checks to bypass this issue.

Deploy `runtime/OriginalPanelPeer.php` and its router hook to MAIN. The hook
restores the real viewer IP/host only when the TCP peer is an explicit UI IP
and a private random 32-byte relay key matches. It never signs an admin in.
Keep that key in mode-0600 settings/config files, never in command arguments,
logs or Git. The MAIN config contains `secret`, `peer_ips`, `ui_origin`.

```sh
python3 deployment/original_panel.py --role main \
  --state /opt/horus_xc/.runtime-state/main --settings /root/private-main-relay.json
```

Deploy the UI-only package, isolated FPM pools and registry/pairing as described
in `REGISTRY.md`. The private UI settings contain `panel`, `app`, `main`,
`secret`, and optionally `ca`/`subscription_account`. MAIN must have a valid
HTTPS origin; `ca` defaults to the public system CA bundle.

```sh
python3 deployment/original_panel.py --role ui \
  --state /var/lib/horus-ui/panels/SER1 --settings /root/private-ui-relay.json \
  --out /etc/nginx/horus-ui-panels/SER1.conf
nginx -t
systemctl reload nginx
```

Replaced config files are backed up privately with a suffix that does not match
nginx's `*.conf` include. The installer does not restart MAIN/AI or reload nginx.
Preserve both registry backup files and the MAIN/UI relay settings for recovery.

Keep local MAIN graphical access during validation. Once the complete original
panel has passed login, page, save/probe/preview and mobile checks through the
UI host, MAIN can use its existing `hosted` management mode. The management
guard permits only the validated original relay context; direct graphical
requests remain closed. Subscriber playlists/media and cluster routes execute
before the management guard and do not depend on the UI host or its registry.

## Validation

`tests/original-panel.php` checks peer/key/host validation and that the relay
does not create an authenticated admin session or affect playback routes.
`tests/original-panel.py` checks strict TLS/config inputs and real subscription,
Origin and pairing checks. The existing management/session/preview tests remain
applicable. Browser QA must use native MAIN login and the unchanged original
pages, including desktop/mobile views; pilot-page tests alone are insufficient.
