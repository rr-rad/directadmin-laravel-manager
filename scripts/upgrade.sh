#!/bin/bash
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PHP_BIN="${DALM_PHP:-/usr/local/bin/php}"
DB="/var/lib/directadmin-laravel-manager/manager.sqlite"
BACKUP="/var/backups/directadmin-laravel-manager"

if [ "$(id -u)" -ne 0 ]; then
    echo "This upgrader must run as root." >&2
    exit 1
fi

mkdir -p "$BACKUP"
if [ -f "$DB" ]; then
    if command -v sqlite3 >/dev/null 2>&1; then
        sqlite3 "$DB" ".backup '$BACKUP/manager-$(date +%Y%m%d-%H%M%S).sqlite'"
    else
        cp -p "$DB" "$BACKUP/manager-$(date +%Y%m%d-%H%M%S).sqlite"
    fi
fi

systemctl stop dalmd 2>/dev/null || true
printf '%s\n' "$PHP_BIN" > /etc/directadmin-laravel-manager/php-cli
chmod 600 /etc/directadmin-laravel-manager/php-cli
chmod 644 /etc/directadmin-laravel-manager/config.php 2>/dev/null || true
sed "s|/usr/local/bin/php|$PHP_BIN|" "$PLUGIN_DIR/systemd/dalmd.service" > /etc/systemd/system/dalmd.service
chmod 644 /etc/systemd/system/dalmd.service
systemctl daemon-reload
"$PHP_BIN" "$PLUGIN_DIR/bin/dalmctl.php" init
systemctl start dalmd

for _ in $(seq 1 20); do
    [ -S /run/directadmin-laravel-manager/dalmd.sock ] && break
    sleep 1
done

systemctl --no-pager --full status dalmd || true
echo "Upgrade complete. Database backup: $BACKUP"
