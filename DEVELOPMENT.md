# DirectAdmin Laravel Manager

A DirectAdmin plugin that lets hosting users create and manage isolated Laravel
projects without SSH, while keeping privileged operations behind a small,
audited root daemon.

## What is included

- DirectAdmin plugin UI (user, admin, minimal reseller page)
- Per-user client token authentication (never trusts `USERNAME` environment)
- SQLite control-plane database with WAL and transactional quotas
- Project provisioning: new Laravel, HTTPS Git clone, existing project import
- PHP discovery from CustomBuild `options.conf` and `/usr/local/phpXX/bin/php`
- Composer / Artisan jobs executed as the project owner (never root)
- Official DirectAdmin document-root integration:
  - apex: guarded `|?DOCROOT=|` in `DOMAIN.cust_nginx`
  - subdomain: `DOMAIN.subdomains.docroot.override`
- systemd queue workers and systemd scheduler timers
- Audit log with hash chain and secret redaction
- Backup create/list/delete (restore is intentionally not automated in v1)
- Deployment and user guides in Persian

## Directory map

```text
plugin.conf
admin/                  DirectAdmin admin GUI + raw JSON API
user/                   DirectAdmin user GUI + raw JSON API
reseller/               minimal reseller placeholder
hooks/                  DirectAdmin root hooks (lifecycle)
scripts/                install / upgrade / uninstall
bin/dalmctl.php         root control CLI
daemon/dalmd.php        privileged daemon entry point
app/                    PHP classes (no framework dependency)
config/config.php       defaults (no secrets)
database/schema.sql     SQLite schema
systemd/dalmd.service   daemon unit template
images/                 CSS, JS, icons
lang/                   English and Persian UI strings
tests/                  read-only smoke script and security test plan
DEPLOYMENT.md           step-by-step deployment (Persian)
USER_GUIDE.md           end-user guide (Persian)
```

## Security model (short version)

1. Plugin scripts run as the hosting user. They only read their own token and
   call the daemon over a Unix socket.
2. The daemon authenticates the token, resolves the DirectAdmin user, and
   enforces project ownership and quotas server-side.
3. User commands are executed through transient `systemd-run` services with
   `User=`/`Group=` and `proc_open` argument arrays (no shell, no pcntl needed).
4. Root is used only for DirectAdmin data files, task queue, `nginx -t`,
   systemd units and ownership fixes.
5. Generated `nginx.conf`/`httpd.conf` files are never edited directly.
6. Git credentials are stored encrypted (libsodium) and passed via Git
   environment configuration, never in the URL or command line.
7. `.env` values and secrets are redacted from logs.

## Requirements

- Ubuntu 24.04, DirectAdmin 1.714+
- Nginx Standalone + PHP-FPM (v1 only; Apache/Nginx+Apache are rejected safely)
- A PHP 8.2+ CLI with `pdo_sqlite`, `sodium` **or** `openssl`, `curl`,
  `posix` (`getpwnam`/`geteuid`), `proc_open` and `stream_socket_server` enabled
- `systemd-run` (part of systemd; used to execute commands as the hosting user)
- Composer 2.x at `/usr/local/bin/composer`
- systemd

## Quick start

```bash
cd /usr/local/directadmin/plugins/directadmin_laravel_manager
bash scripts/install.sh
systemctl status dalmd
/usr/local/bin/php bin/dalmctl.php status
```

Then enable `directadmin_laravel_manager` for the desired DirectAdmin package
and configure quotas in **Admin > Laravel Manager > Limits**.

See `DEPLOYMENT.md` for the full procedure and `USER_GUIDE.md` for end users.

## Known limitations in v1

- Existing domains/subdomains are required; the UI does not create domains.
- Git over HTTPS only; SSH deploy keys are not enabled.
- Scheduler uses systemd timers, so it does not appear in the DirectAdmin Cron UI.
- Backup restore is manual; use DirectAdmin backups/File Manager.
- Reseller-level management is a placeholder.
- Apache and Nginx+Apache are intentionally rejected in v1; the document-root
  writer is Nginx-specific and must not be mixed into Apache custom configs.
- `disable_symlinks` and ACME compatibility snippets are enabled by default and
  are rolled back automatically if `nginx -t` fails. Test on staging first.
