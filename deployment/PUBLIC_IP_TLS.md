# MAIN public IP HTTPS

`main_ip_tls.py` installs a publicly trusted IP certificate for an existing MAIN
without changing `tls/server.crt`, `tls/server.key`, enrollment identities, or
proxy routing. Nginx loads the public certificate from a separate versioned
directory. Certificate activation validates trust, IP, remaining lifetime and
the matching private key, then tests Nginx and gracefully reloads it. A failed
test or reload restores the previous Nginx configuration.

Before setup, back up the database, Nginx configuration and TLS directory. Install
Ubuntu's `python3-venv` package and allow inbound TCP port 80 for HTTP-01 renewal.
The helper serves only the challenge directory over HTTP; other HTTP requests
retain their existing HTTPS redirect. Existing custom Nginx certificate paths
or an unrecognized redirect configuration are rejected for manual review.

Existing proxies must run Nginx 1.31.7 or newer before MAIN switches to the public
certificate: older Nginx verifies backend DNS names but does not support IP SAN
identity verification. Fresh Horus proxy packages use the separately managed,
checksum-pinned official Nginx binary through `proxy_nginx.py`; they do not start
the distribution's default site. Keep `proxy_ssl_verify on`. An existing proxy
can stage the binary without restarting its service; use Nginx's documented
live executable upgrade and preserve service PID tracking while viewers drain.

For an existing proxy whose old master runs `/usr/sbin/nginx`, stage and upgrade
as root before activating MAIN's public certificate:

```sh
python3 /opt/horus_proxy/proxy_nginx.py --root /opt/horus_proxy
python3 /opt/horus_proxy/proxy_nginx_upgrade.py --root /opt/horus_proxy
```

The upgrade helper verifies the current service PID and executable, backs up the
distribution executable and any service override, validates the new binary,
then uses USR2 and a systemd PID handoff. QUIT drains the old workers. The
distribution binary is restored; the service and agent use the separate managed
binary. No package maintainer scripts or default sites are executed by staging.

Run as root, replacing the example IP with MAIN's public IPv4 address:

```sh
python3 /opt/horus_xc/deployment/main_ip_tls.py setup --ip 203.0.113.10
```

Setup installs pinned Certbot in an isolated virtual environment, checks staging
issuance first, requests the production `shortlived` profile, and saves its
deployment hook. The `horus-main-ip-tls.timer` checks renewal every four hours,
with a randomized delay and catch-up after downtime. Keep port 80 reachable.

```sh
systemctl status horus-main-ip-tls.timer
/opt/horus_xc/acme/main-ip/venv/bin/certbot renew \
  --config-dir /opt/horus_xc/acme/main-ip/production/config \
  --work-dir /opt/horus_xc/acme/main-ip/production/work \
  --logs-dir /opt/horus_xc/acme/main-ip/production/logs \
  --dry-run --run-deploy-hooks
```

Node installation trusts both the system roots and the authenticated enrollment
certificate, so existing private enrollment and public MAIN HTTPS both work.
No certificate-verification option is disabled.
