#!/bin/bash
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PURGE="no"
[ "${1:-}" = "--purge" ] && PURGE="yes"

if [ "$(id -u)" -ne 0 ]; then
    echo "This uninstaller must run as root." >&2
    exit 1
fi

systemctl disable --now dalmd 2>/dev/null || true
rm -f /etc/systemd/system/dalmd.service

for unit in /etc/systemd/system/dalm-*.service /etc/systemd/system/dalm-*.timer; do
    [ -e "$unit" ] || continue
    systemctl disable --now "$(basename "$unit")" 2>/dev/null || true
    rm -f "$unit"
done

systemctl daemon-reload
rm -f /etc/logrotate.d/directadmin-laravel-manager
rm -f /run/directadmin-laravel-manager/dalmd.sock

echo "dalmd and managed worker/scheduler units were removed."
echo "Project files under /home were NOT touched."

if [ "$PURGE" = "yes" ]; then
    echo "Purging manager database, logs and configuration..."
    rm -rf /var/lib/directadmin-laravel-manager
    rm -rf /var/log/directadmin-laravel-manager
    rm -rf /etc/directadmin-laravel-manager
    rm -rf /run/directadmin-laravel-manager
    echo "Purge complete."
else
    echo "State kept at /var/lib/directadmin-laravel-manager (use --purge to remove)."
fi

echo "Remove the plugin directory through DirectAdmin Plugin Manager when ready."
