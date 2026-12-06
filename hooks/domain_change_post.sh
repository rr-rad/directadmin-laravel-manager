#!/bin/bash
set -u
PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
CTL="$PLUGIN_DIR/bin/dalmctl.php"
PHP="$(cat /etc/directadmin-laravel-manager/php-cli 2>/dev/null || echo /usr/local/bin/php)"
LOG="/var/log/directadmin-laravel-manager/hooks.log"
U="${username:-}"
OLD="${domain:-}"
NEW="${newdomain:-}"
[ -n "$U" ] && [ -n "$OLD" ] && [ -n "$NEW" ] || exit 0
mkdir -p "$(dirname "$LOG")" 2>/dev/null || true
if [ -f "$CTL" ]; then
    "$PHP" "$CTL" domain-rename "$U" "$OLD" "$NEW" >>"$LOG" 2>&1 || true
fi
exit 0
