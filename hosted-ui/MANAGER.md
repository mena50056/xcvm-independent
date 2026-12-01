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
GUI HTTPS vhost, run `nginx -t`, enable `horus-ui-manager-fpm` and
`horus-ui-manager-worker`, and gracefully reload nginx. The tenant vhost must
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
