#!/bin/bash
# Read-only smoke checks. Run as root on the server.
set -u

PLUGIN_DIR="${PLUGIN_DIR:-/usr/local/directadmin/plugins/directadmin_laravel_manager}"
PHP="$(cat /etc/directadmin-laravel-manager/php-cli 2>/dev/null || echo /usr/local/bin/php)"
DB="/var/lib/directadmin-laravel-manager/manager.sqlite"
FAIL=0

echo "== PHP syntax =="
while IFS= read -r -d '' f; do
    if ! "$PHP" -l "$f" >/dev/null 2>&1; then
        echo "FAIL php -l: $f"
        FAIL=1
    fi
done < <(find "$PLUGIN_DIR" -type f \( -name '*.php' -o -name '*.html' -o -name '*.raw' \) -print0)
echo "done"

echo "== Shell syntax =="
while IFS= read -r -d '' f; do
    if ! bash -n "$f" >/dev/null 2>&1; then
        echo "FAIL bash -n: $f"
        FAIL=1
    fi
done < <(find "$PLUGIN_DIR" -type f -name '*.sh' -print0)
echo "done"

echo "== Service =="
systemctl is-active dalmd || FAIL=1
ls -l /run/directadmin-laravel-manager/dalmd.sock || FAIL=1

echo "== Database =="
if [ -f "$DB" ]; then
    stat -c '%U:%G %a %n' "$DB"
    if command -v sqlite3 >/dev/null 2>&1; then
        sqlite3 "$DB" 'PRAGMA integrity_check;' || FAIL=1
    fi
else
    echo "FAIL: database missing"
    FAIL=1
fi

echo "== Web server =="
nginx -t || FAIL=1

echo "== Token permissions =="
while IFS= read -r -d '' f; do
    mode=$(stat -c '%a' "$f")
    owner=$(stat -c '%U' "$f")
    if [ "$mode" != "600" ]; then
        echo "FAIL token mode $mode: $f"
        FAIL=1
    fi
    echo "token owner=$owner mode=$mode $f"
done < <(find /home -maxdepth 3 -path '*/.directadmin-laravel-manager/client.token' -print0 2>/dev/null)

echo "== Worker units =="
systemctl list-units 'dalm-worker-*' --all --no-pager || true
systemctl list-timers 'dalm-schedule-*' --all --no-pager || true

echo
if [ "$FAIL" -eq 0 ]; then
    echo "SMOKE: OK"
else
    echo "SMOKE: FAILURES PRESENT"
    exit 1
fi
