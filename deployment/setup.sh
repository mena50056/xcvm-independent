#!/bin/bash
set -euo pipefail
umask 077
ROOT=/opt/horus_xc
ROLE=${1:?main or node required}
[[ "$ROLE" == main || "$ROLE" == node ]] || exit 2
[[ $(id -u) == 0 && $(uname -m) == x86_64 ]] || { echo 'Root and x86_64 required'; exit 1; }
python3 "$ROOT/deployment/platforms.py" --id >/dev/null
[[ ! -e /home/horus_xc && ! -L /home/horus_xc && ! -e /home/xc_vm && ! -L /home/xc_vm ]] || { echo 'Existing panel refused'; exit 1; }
if ss -H -lnt '( sport = :443 or sport = :18080 )' | grep -q .; then
  echo 'Required panel ports are occupied; refusing to alter existing services'; exit 1
fi
# Report pending daemon restarts; restarting this transient installer aborts it.
export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l APT_LISTCHANGES_FRONTEND=none
export PHP_INI_SCAN_DIR=
apt_get() { apt-get -o DPkg::Lock::Timeout=180 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "$@"; }
apt_get -o APT::Update::Error-Mode=any update
dependencies=$(python3 "$ROOT/deployment/runtime_compat.py" packages --role "$ROLE")
read -r -a dependency_packages <<< "$dependencies"
apt_get install -y "${dependency_packages[@]}"
id xcvm_lab >/dev/null 2>&1 || useradd --system --home-dir "$ROOT" --shell /usr/sbin/nologin xcvm_lab
SRC="$ROOT/panel/src"
mkdir -p "$SRC"/{config/cluster,tmp/{cache/{streams,series,lines},crons,logs,opened_cons,player,flood,gateway},signals,content/{streams,archive,vod,playlists},storage/images,backups,bin/xc_fanout/sockets,bin/nginx/conf/codes}
chmod 755 "$ROOT"
python3 "$ROOT/deployment/ensure_horus_home.py"
chmod 755 "$SRC/bin/xc_agent/xc_agent" "$SRC/bin/xc_fanout/xc_fanout"
if [[ "$ROLE" == main ]]; then chmod 755 "$SRC/bin/php/bin/php"; fi
# Fail before provisioning databases/accounts if the bundled binaries cannot run
# against this distribution's native libraries or their extensions cannot load.
python3 "$ROOT/deployment/runtime_compat.py" check --root "$ROOT" --role "$ROLE"
python3 "$ROOT/deployment/update_worker.py" isolate-vendor
python3 "$ROOT/deployment/configure.py" "$ROLE"
if [[ "$ROLE" == main ]]; then
  apt_get install -y nginx mariadb-server redis-server
  systemctl enable --now mariadb redis-server
  chmod 755 "$SRC/bin/php/bin/php"
  "$SRC/bin/php/bin/php" -c "$ROOT/php.ini" "$ROOT/deployment/provision-main.php"
fi
chown -R xcvm_lab:xcvm_lab "$ROOT"
chown root:root "$ROOT"
for path in "$ROOT/deployment" "$ROOT/runtime"; do
  if [[ -d "$path" ]]; then
    chown -R root:root "$path"
    find "$path" -type d -exec chmod 755 {} +
  fi
done
chown root:root "$ROOT/installed.json" "$ROOT/release.json"
chmod 644 "$ROOT/installed.json" "$ROOT/release.json"
chown root:xcvm_lab "$ROOT/tls"
chmod 750 "$ROOT/tls"
chown -R root:xcvm_lab "$ROOT/tls"
chmod 644 "$ROOT/tls/"*.crt
chmod 640 "$ROOT/tls/server.key"
if [[ -f "$ROOT/tls/node-ca.key" ]]; then chmod 600 "$ROOT/tls/node-ca.key"; fi
chmod 700 "$ROOT/.runtime-state" 2>/dev/null || true
if [[ "$ROLE" == main ]]; then
  install -o xcvm_lab -g xcvm_lab -m 640 /dev/null "$ROOT/php-errors.log"
  # nginx workers use the supplemental xcvm_lab group for the fanout socket.
  for path in "$ROOT/panel" "$SRC" "$SRC/bin" "$SRC/bin/xc_fanout" "$SRC/bin/xc_fanout/sockets"; do
    chmod g+x "$path"
  done
fi
if [[ "$ROLE" == node ]]; then
  install -o xcvm_lab -g xcvm_lab -m600 "$ROOT/.node-enrollment.json" "$SRC/config/cluster/enrollment.json"
  runuser -u xcvm_lab -- "$SRC/bin/xc_agent/xc_agent" install -state "$SRC/config/cluster/agent.json" < "$SRC/config/cluster/enrollment.json"
  rm -f -- "$ROOT/.node-enrollment.json" "$SRC/config/cluster/enrollment.json"
fi
python3 "$ROOT/deployment/configure.py" services
if [[ "$ROLE" == main ]]; then
  python3 "$ROOT/deployment/setup_assistant_install.py" "$ROOT"
  python3 "$ROOT/deployment/setup_updates.py" "$ROOT"
fi
systemctl daemon-reload
if [[ "$ROLE" == main ]]; then
  if [[ -L /etc/nginx/sites-enabled/default && $(readlink -f /etc/nginx/sites-enabled/default) == /etc/nginx/sites-available/default ]]; then
    unlink /etc/nginx/sites-enabled/default
  fi
  runuser -u xcvm_lab -- env XCVM_LAB_STATE="$ROOT/.runtime-state/main" PHP_INI_SCAN_DIR= "$SRC/bin/php/bin/php" -c "$ROOT/php.ini" "$SRC/console.php" cron:cache force
  runuser -u xcvm_lab -- env XCVM_LAB_STATE="$ROOT/.runtime-state/main" PHP_INI_SCAN_DIR= "$SRC/bin/php/bin/php" -c "$ROOT/php.ini" "$SRC/console.php" cron:cache_engine
  nginx -t
  systemctl enable --now nginx
  systemctl reload nginx
  systemctl enable --now xcvm-independent-lab xcvm-independent-fanout xcvm-independent-monitor xcvm-independent-fanout-sync xcvm-independent-signals xcvm-independent-maintenance.timer xcvm-independent-cache-engine.timer xcvm-independent-backups.timer xcvm-independent-connections.timer xcvm-independent-proxy-monitor.timer xcvm-independent-geoip.timer xcvm-assistant-install.timer xcvm-independent-updates.timer
  env XCVM_LAB_STATE="$ROOT/.runtime-state/main" PHP_INI_SCAN_DIR= "$SRC/bin/php/bin/php" -c "$ROOT/php.ini" "$SRC/console.php" ytdlp
  python3 "$ROOT/deployment/finish_main.py"
  systemctl enable --now xcvm-catalog-mirror.timer
  echo "MAIN installed. Private login details: $ROOT/.runtime-state/main/admin-login.json"
else
  systemctl enable --now xcvm-independent-fanout xcvm-independent-agent
  if [[ -f "$ROOT/tls/node-ca.crt" ]]; then systemctl enable --now xcvm-node-tls.timer; fi
  python3 "$ROOT/deployment/finish_node.py"
  echo 'Node installed. Its enrollment identity belongs to this node only.'
fi
python3 "$ROOT/deployment/fresh_health.py"
echo 'No original activation key or original xcvm_core extension was installed.'
