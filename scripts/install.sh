#!/bin/bash
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
SERVICE_SRC="$PLUGIN_DIR/systemd/dalmd.service"
SERVICE_DST="/etc/systemd/system/dalmd.service"
STATE_DIR="/var/lib/directadmin-laravel-manager"
LOG_DIR="/var/log/directadmin-laravel-manager"
CONF_DIR="/etc/directadmin-laravel-manager"
RUN_DIR="/run/directadmin-laravel-manager"
CONTROL="$PLUGIN_DIR/bin/dalmctl.php"

if [ "$(id -u)" -ne 0 ]; then
    echo "This installer must run as root." >&2
    exit 1
fi

if [ ! -f "/usr/local/directadmin/directadmin" ]; then
    echo "DirectAdmin was not found at /usr/local/directadmin." >&2
    exit 1
fi

PHP_BIN=""
for candidate in /usr/local/bin/php /usr/local/php85/bin/php /usr/local/php84/bin/php /usr/local/php83/bin/php /usr/local/php82/bin/php; do
    [ -x "$candidate" ] || continue
    if "$candidate" -r 'exit((PHP_VERSION_ID >= 80200 && extension_loaded("pdo_sqlite") && (extension_loaded("sodium") || extension_loaded("openssl")) && extension_loaded("curl") && function_exists("posix_getpwnam") && function_exists("posix_geteuid") && function_exists("proc_open") && function_exists("stream_socket_server")) ? 0 : 1);' >/dev/null 2>&1; then
        PHP_BIN="$candidate"
        break
    fi
done

if [ -z "$PHP_BIN" ]; then
    cat >&2 <<'MSG'
No suitable PHP CLI was found. dalmd needs:
  - PHP 8.2+
  - pdo_sqlite
  - sodium OR openssl
  - curl
  - posix (getpwnam/geteuid)
  - proc_open and stream_socket_server enabled
  - systemd-run (used to run commands as the hosting user)
Install/enable these extensions in a PHP 8.2+ CLI, then re-run the installer.
MSG
    echo "--- candidate report ---" >&2
    for candidate in /usr/local/bin/php /usr/local/php*/bin/php; do
        [ -x "$candidate" ] || continue
        echo "=== $candidate ===" >&2
        "$candidate" -r '
            echo "version=", PHP_VERSION, "\n";
            echo "pdo_sqlite=", extension_loaded("pdo_sqlite") ? "yes" : "no", "\n";
            echo "sodium=", extension_loaded("sodium") ? "yes" : "no", "\n";
            echo "openssl=", extension_loaded("openssl") ? "yes" : "no", "\n";
            echo "curl=", extension_loaded("curl") ? "yes" : "no", "\n";
            echo "posix_getpwnam=", function_exists("posix_getpwnam") ? "yes" : "no", "\n";
            echo "posix_geteuid=", function_exists("posix_geteuid") ? "yes" : "no", "\n";
            echo "proc_open=", function_exists("proc_open") ? "yes" : "no", "\n";
        ' >&2 2>&1 || true
    done
    exit 1
fi

if ! command -v systemd-run >/dev/null 2>&1; then
    echo "systemd-run is required but was not found in PATH." >&2
    exit 1
fi

echo "Using PHP CLI: $PHP_BIN"

mkdir -p "$STATE_DIR" "$LOG_DIR" "$CONF_DIR" "$RUN_DIR" "$RUN_DIR/locks"
chmod 700 "$STATE_DIR" "$LOG_DIR" "$RUN_DIR" "$RUN_DIR/locks"
chmod 700 "$CONF_DIR"

if [ ! -f "$CONF_DIR/config.php" ]; then
    cp "$PLUGIN_DIR/config/config.php" "$CONF_DIR/config.php"
fi
chmod 644 "$CONF_DIR/config.php"

# Hooks and maintenance scripts must use the same PHP CLI as the daemon.
printf '%s\n' "$PHP_BIN" > "$CONF_DIR/php-cli"
chmod 600 "$CONF_DIR/php-cli"

# Root-owned plugin files. DirectAdmin executes the UI scripts as the hosting
# user, so they must be readable and executable, but never writable by users.
chown -R root:root "$PLUGIN_DIR"
find "$PLUGIN_DIR" -type d -exec chmod 755 {} \;
find "$PLUGIN_DIR" -type f -exec chmod 644 {} \;
find "$PLUGIN_DIR" -type f -name '*.sh' -exec chmod 755 {} \;
chmod 755 "$PLUGIN_DIR/user/index.html" "$PLUGIN_DIR/admin/index.html" \
          "$PLUGIN_DIR/reseller/index.html" "$PLUGIN_DIR/user/api.raw" \
          "$PLUGIN_DIR/admin/api.raw" "$PLUGIN_DIR/bin/dalmctl.php" \
          "$PLUGIN_DIR/daemon/dalmd.php" "$PLUGIN_DIR/daemon/job-runner.php"

# Keep plugin UI and CLI on the same PHP CLI that has the required extensions.
for f in "$PLUGIN_DIR/user/index.html" "$PLUGIN_DIR/admin/index.html" \
         "$PLUGIN_DIR/reseller/index.html" "$PLUGIN_DIR/user/api.raw" \
         "$PLUGIN_DIR/admin/api.raw" "$PLUGIN_DIR/bin/dalmctl.php" \
         "$PLUGIN_DIR/daemon/dalmd.php" "$PLUGIN_DIR/daemon/job-runner.php"; do
    if [ -f "$f" ]; then
        sed -i "1s|^#!.*$|#!$PHP_BIN|" "$f"
        chmod 755 "$f"
    fi
done

sed "s|/usr/local/bin/php|$PHP_BIN|" "$SERVICE_SRC" > "$SERVICE_DST"
chmod 644 "$SERVICE_DST"

cat > /etc/logrotate.d/directadmin-laravel-manager <<'LOGROTATE'
/var/log/directadmin-laravel-manager/*.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    create 0600 root root
}
LOGROTATE

systemctl daemon-reload
systemctl enable --now dalmd

for _ in $(seq 1 20); do
    [ -S "$RUN_DIR/dalmd.sock" ] && break
    sleep 1
done

if [ ! -S "$RUN_DIR/dalmd.sock" ]; then
    echo "dalmd did not create its socket. Check: journalctl -u dalmd -n 100" >&2
    exit 1
fi

"$PHP_BIN" "$CONTROL" init
"$PHP_BIN" "$CONTROL" ensure-all

echo
echo "Laravel Manager installed."
echo "Service: systemctl status dalmd"
echo "Socket:  $RUN_DIR/dalmd.sock"
echo "DB:      $STATE_DIR/manager.sqlite"
echo
echo "Next steps:"
echo "  1. Enable the plugin for a DirectAdmin package (plugins_allow)."
echo "  2. Open Admin > Laravel Manager > Limits and configure quotas."
echo "  3. Create a test user/domain and verify the document root and SSL flow."
