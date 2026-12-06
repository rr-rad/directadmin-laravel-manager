# Security and operations test plan

Run these on a staging user/domain before production. Commands are examples;
replace `USER`, `DOMAIN`, and project IDs.

## 1. Token and identity isolation

```bash
# As root, execute the user plugin with a forged USERNAME.
sudo -u testuser USERNAME=admin HOME=/home/admin \
  /usr/local/bin/php /usr/local/directadmin/plugins/directadmin_laravel_manager/user/index.html \
  | head
```

Expected: setup/token error. The plugin must not return admin projects.

```bash
# User A must not read User B's project.
# Call project.get with User B's project UUID using User A's token.
```

Expected: `403 project_forbidden`.

## 2. CSRF

```bash
# POST to api.raw without the csrf field.
curl -sk -X POST 'https://SERVER:2222/CMD_PLUGINS/directadmin_laravel_manager/api.raw?action=project.list' \
  -d 'payload={}'
```

Expected: `403 csrf_failed` (or an authentication failure if no session).

## 3. Path traversal and symlinks

```bash
# Import path traversal
# /home/testuser/domains/example.com/../../other
```

Expected: `403 import_outside`.

```bash
# Symlink escape inside public
ln -s /home/otheruser/domains/secret.com/public_html/.env \
  /home/testuser/domains/example.com/apps/app/public/evil
curl -skI https://example.com/evil
```

Expected: 403/404 due to `disable_symlinks if_not_owner` and/or open_basedir.

```bash
curl -skI https://example.com/.env
curl -skI https://example.com/vendor/autoload.php
curl -skI https://example.com/composer.json
```

Expected: 403/404.

## 4. Quota concurrency

Create `max_projects + 2` requests in parallel (using the UI or API). Only
`max_projects` projects may be created; the rest must fail with `quota_projects`.

Check the database:

```bash
sqlite3 /var/lib/directadmin-laravel-manager/manager.sqlite \
  "select user_id,count(*) from projects where deleted_at is null and quota_counted=1 group by user_id;"
```

## 5. Command execution identity

Create a worker and inspect it:

```bash
systemctl cat 'dalm-worker-*'
systemctl show 'dalm-worker-*' -p User -p Group -p MainPID
ps -o user,pid,ppid,cmd -p "$(systemctl show 'dalm-worker-*' -p MainPID --value)"
```

Expected: `User=`/`Group=` are the hosting user, never root.

During a Composer job:

```bash
ps -eo user,pid,cmd | grep -E 'composer|artisan' | grep -v grep
```

Expected: the hosting user.

## 6. Git credentials

After a private clone:

```bash
grep -R 'x-access-token\|oauth2\|Authorization' /home/USER/domains/DOMAIN/apps/SLUG/.git/config || true
```

Expected: no token. Check the job log and daemon log for the token string; none
should appear.

## 7. DocumentRoot and SSL

```bash
cat /usr/local/directadmin/data/users/USER/domains/DOMAIN.cust_nginx
grep -n 'root .*apps/.*/public' /usr/local/directadmin/data/users/USER/nginx.conf
nginx -t
```

After a certificate renewal, check:

```bash
curl -skI https://DOMAIN/.well-known/acme-challenge/test
```

## 8. Rewrite resilience

```bash
echo "action=rewrite&value=httpd&user=USER" >> /usr/local/directadmin/data/task.queue
da taskq --run "action=rewrite&value=httpd&user=USER"
nginx -t
grep -n 'root .*apps/.*/public' /usr/local/directadmin/data/users/USER/nginx.conf
```

Expected: DOCROOT remains.

## 9. Delete safety

Create a dummy file outside the project:

```bash
echo keep > /home/USER/domains/DOMAIN/public_html/keep.txt
```

Delete the project via the UI. Then:

```bash
test -f /home/USER/domains/DOMAIN/public_html/keep.txt && echo SAFE
ls /home/USER/.directadmin-laravel-manager/trash
```

Expected: `SAFE`; project is quarantined, not hard-deleted.

## 10. Audit and uninstall

- Every project/env/worker/schedule/limit action must appear in the admin Audit log.
- `bash scripts/uninstall.sh` must not delete `/home` or the manager database.
- `bash scripts/uninstall.sh --purge` must delete only manager state, not project files.

Run `tests/smoke.sh` after installation and after each upgrade.
