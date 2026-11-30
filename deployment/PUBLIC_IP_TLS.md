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
