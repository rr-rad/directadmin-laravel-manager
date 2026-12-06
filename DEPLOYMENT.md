# راهنمای استقرار DirectAdmin Laravel Manager

این راهنما برای نصب، پیکربندی، آزمایش، ارتقا و حذف افزونه روی سرور واقعی نوشته شده است. دستورات با فرض Ubuntu 24.04، DirectAdmin 1.714+، Nginx Standalone و PHP-FPM آماده شده‌اند.

> **قبل از شروع:** از DirectAdmin، دیتابیس‌ها و فایل‌های `/home` بکاپ کامل بگیرید. این افزونه هیچ فایل پروژه‌ای را در زمان نصب یا حذف حذف نمی‌کند، اما تغییر DocumentRoot و کانفیگ وب‌سرور نیازمند Rollback برنامه‌ریزی‌شده است.

---

## ۰. پیش‌نیازها و بررسی اولیه

### ۰.۱. نسخه‌ها

```bash
cat /etc/os-release
/usr/local/directadmin/directadmin v
grep -E '^(webserver|php[1-9]_release|php[1-9]_mode|php_version_selector|unit)=' /usr/local/directadmin/custombuild/options.conf
nginx -V 2>&1
nginx -t
```

انتظار داریم `webserver=nginx`، `php1_mode=php-fpm` و `php_version_selector=1` باشد.

### ۰.۲. PHP CLI مناسب برای Daemon

Daemon به PHP CLI با Extensionهای زیر نیاز دارد:

- `pdo_sqlite`
- `sodium` **یا** `openssl`
- `curl`
- `posix` (`getpwnam`/`geteuid`)
- `proc_open` و `stream_socket_server` فعال
- `systemd-run` (برای اجرای دستورات با کاربر هاست)

```bash
for p in /usr/local/bin/php /usr/local/php85/bin/php /usr/local/php84/bin/php /usr/local/php83/bin/php /usr/local/php82/bin/php; do
  [ -x "$p" ] || continue
  echo "===== $p ====="
  "$p" -r 'echo PHP_VERSION, "\n"; echo "pdo_sqlite=", extension_loaded("pdo_sqlite")?"yes":"no", "\n"; echo "sodium=", extension_loaded("sodium")?"yes":"no", "\n"; echo "openssl=", extension_loaded("openssl")?"yes":"no", "\n"; echo "curl=", extension_loaded("curl")?"yes":"no", "\n"; echo "posix=", function_exists("posix_geteuid")?"yes":"no", "\n"; echo "proc_open=", function_exists("proc_open")?"yes":"no", "\n";'
done
```

اگر هیچ PHP مناسبی پیدا نشد، ابتدا Extensionها را در CustomBuild فعال کنید. نصب‌کننده خودش اولین PHP مناسب را انتخاب می‌کند.

### ۰.۳. Composer و systemd

```bash
/usr/local/bin/composer --version
systemctl --version | head -n 1
systemctl is-system-running
```

---

## ۱. قرار دادن فایل‌های افزونه

### گزینه A — نصب دستی (توصیه‌شده برای اولین استقرار)

فایل ZIP را در سرور باز کنید:

```bash
cd /usr/local/directadmin/plugins
unzip /path/to/directadmin-laravel-manager-1.0.0.zip
cd directadmin_laravel_manager
ls -la
```

ساختار باید شامل `plugin.conf`، `admin/`، `user/`، `hooks/`، `scripts/`، `app/`، `daemon/` و `bin/` باشد. اگر `unzip` نصب نیست:

```bash
apt-get update && apt-get install -y unzip
```

اگر فایل را به‌صورت TAR دریافت کرده‌اید:

```bash
cd /usr/local/directadmin/plugins
tar -xzf /path/to/directadmin-laravel-manager.tar.gz
cd directadmin_laravel_manager
```

### گزینه B — از طریق Plugin Manager

فایل `.tar.gz` را در **Admin Level → Extra Features → Plugin Manager** آپلود کنید. DirectAdmin در صورت پشتیبانی، `scripts/install.sh` را اجرا می‌کند. بعد از آپلود، وضعیت سرویس را در مرحله ۲ بررسی کنید. اگر نصب خودکار انجام نشد، دستور مرحله ۲ را دستی اجرا کنید.

---

## ۲. اجرای نصب‌کننده

```bash
cd /usr/local/directadmin/plugins/directadmin_laravel_manager
bash scripts/install.sh
```

نصب‌کننده این کارها را انجام می‌دهد:

- انتخاب PHP CLI مناسب
- ساخت `/var/lib/directadmin-laravel-manager`
- ساخت `/var/log/directadmin-laravel-manager`
- ساخت `/etc/directadmin-laravel-manager/config.php`
- نصب و فعال‌سازی `dalmd.service`
- ساخت دیتابیس SQLite و Schema
- ساخت Token امن برای کاربران موجود
- تنظیم مالکیت فایل‌های Plugin

### ۲.۱. بررسی سرویس

```bash
systemctl status dalmd --no-pager
journalctl -u dalmd -n 100 --no-pager
ls -l /run/directadmin-laravel-manager/dalmd.sock
/usr/local/bin/php /usr/local/directadmin/plugins/directadmin_laravel_manager/bin/dalmctl.php status
```

انتظار:

- سرویس `active (running)`
- سوکت `dalmd.sock` موجود
- دیتابیس `manager.sqlite` موجود

### ۲.۲. اجرای بررسی‌های Smoke

```bash
cd /usr/local/directadmin/plugins/directadmin_laravel_manager
bash tests/smoke.sh
```

این اسکریپت فقط Read-only است: Syntax فایل‌ها، سرویس، دیتابیس، `nginx -t` و مجوز Tokenها را بررسی می‌کند.

### ۲.۳. بررسی دیتابیس و Token

```bash
ls -l /var/lib/directadmin-laravel-manager/manager.sqlite
stat -c '%U:%G %a %n' /var/lib/directadmin-laravel-manager/manager.sqlite
find /home -maxdepth 3 -path '*/.directadmin-laravel-manager/client.token' -printf '%u:%g %m %p\n'
```

Token باید `0600` و متعلق به همان کاربر باشد. دیتابیس باید فقط برای root قابل خواندن باشد.

---

## ۳. فعال‌کردن افزونه برای Package

DirectAdmin به‌صورت Native از `plugins_allow` و `plugins_deny` پشتیبانی می‌کند.

### روش GUI

**Admin Level → Manage User Packages → انتخاب Package → بخش Plugins**  
Plugin با نام `directadmin_laravel_manager` را Allow کنید.

### روش فایل (فقط در صورت نیاز)

فایل Package معمولاً در یکی از این مسیرهاست:

```text
/usr/local/directadmin/data/admin/packages/PACKAGE.pkg
/usr/local/directadmin/data/users/RESELLER/packages/PACKAGE.pkg
```

قوانین DirectAdmin:

- اگر هیچ‌کدام از `plugins_allow` و `plugins_deny` وجود نداشته باشد، همه‌ی Pluginها مجازند.
- اگر `plugins_allow` وجود داشته باشد، فقط Pluginهای داخل آن مجازند.
- اگر `plugins_allow=` خالی باشد، هیچ Pluginی مجاز نیست.
- اگر `plugins_deny` وجود داشته باشد، Pluginهای داخل آن مسدود می‌شوند.
- `[clear]` متغیر را حذف می‌کند.

نمونه:

```text
plugins_allow=plugin_a:plugin_b:directadmin_laravel_manager
```

اگر Package از قبل `plugins_allow` دارد، Plugin را با `:` اضافه کنید. آن را خالی نگذارید.

بعد از تغییر Package، کاربر ممکن است نیاز به Logout/Login داشته باشد.

---

## ۴. پیکربندی محدودیت‌ها

وارد **Admin Level → Laravel Manager → Limits** شوید.

مقادیر پیشنهادی اولیه:

| کلید | مقدار پیشنهادی | توضیح |
|---|---|---|
| `max_projects` | 1 | ‎-1 نامحدود، 0 غیرفعال |
| `allowed_php` | `8.3,8.4,8.5` | برای نصب جدید |
| `allowed_laravel` | `13,12` | Laravel 13 پیشنهادی |
| `allow_new` | 1 | اجازه نصب جدید |
| `allow_git` | 1 | اجازه Git HTTPS |
| `allow_import` | 1 | اجازه Import |
| `allow_queue` | 1 | اجازه Worker |
| `allow_schedule` | 1 | اجازه Scheduler |
| `allow_backup` | 1 | اجازه Backup |
| `max_workers_per_project` | 1 | سقف هر پروژه |
| `max_workers_per_user` | 2 | سقف هر کاربر |
| `worker_memory_mb` | 512 | MemoryMax هر Worker |

برای هر Package می‌توانید مقدار جداگانه ثبت کنید. برای یک کاربر خاص نیز Scope را `user` و Scope Key را نام کاربر قرار دهید.

> محدودیت‌ها در Backend و داخل تراکنش SQLite اعمال می‌شوند؛ پنهان‌کردن دکمه در UI کافی نیست.

---

## ۵. ساخت کاربر و دامنه آزمایشی

اگر هنوز کاربر مشتری ندارید، یک کاربر و دامنه آزمایشی بسازید:

- یک Package با `plugins_allow` شامل Plugin
- یک دامنه واقعی یا Subdomain که DNS آن به سرور اشاره کند
- SSL/Let’s Encrypt برای دامنه فعال باشد

سپس با کاربر وارد DirectAdmin شوید و **Laravel Manager** را باز کنید.

---

## ۶. آزمایش ایجاد پروژه

1. **New project**
2. دامنه اصلی یا Subdomain را انتخاب کنید.
3. PHP را `8.3` یا `8.4` انتخاب کنید.
4. Laravel را `13` انتخاب کنید.
5. نام و Folder را وارد کنید.
6. Create را بزنید و Progress را دنبال کنید.

### ۶.۱. بررسی فایل‌ها

```bash
USER=testuser
DOMAIN=test.example.com
SLUG=my-app

ls -la /home/$USER/domains/$DOMAIN/apps/$SLUG
ls -la /home/$USER/domains/$DOMAIN/apps/$SLUG/public
cat /home/$USER/domains/$DOMAIN/apps/$SLUG/.env | sed 's/^APP_KEY=.*/APP_KEY=[redacted]/'
```

### ۶.۲. بررسی DocumentRoot

```bash
cat /usr/local/directadmin/data/users/$USER/domains/$DOMAIN.cust_nginx
grep -n 'root .*apps/.*/public' /usr/local/directadmin/data/users/$USER/nginx.conf
nginx -t
```

انتظار: `root` روی `.../apps/$SLUG/public` باشد و `nginx -t` موفق شود.

### ۶.۳. بررسی عدم دسترسی به فایل‌های حساس

```bash
curl -skI https://$DOMAIN/.env
curl -skI https://$DOMAIN/vendor/autoload.php
curl -skI https://$DOMAIN/composer.json
curl -skI https://$DOMAIN/storage/logs/laravel.log
```

انتظار: برای `.env`، `vendor` و `composer.json` پاسخ ۴۰۳/۴۰۴. فایل‌های داخل `public` باید طبیعی پاسخ دهند.

### ۶.۴. بررسی SSL/ACME

از DirectAdmin برای دامنه SSL بگیرید یا Renew کنید. سپس:

```bash
curl -skI https://$DOMAIN/.well-known/acme-challenge/test-file
```

اگر SSL شکست خورد:

- `acme_compat` را در `/etc/directadmin-laravel-manager/config.php` بررسی کنید و بعد از تغییر، `systemctl restart dalmd` را اجرا کنید.
- مطمئن شوید Template موجود از قبل یک Location برای `acme-challenge` ندارد.
- `nginx -t` و Logهای `/var/log/nginx/domains/$DOMAIN.error.log` را ببینید.

### ۶.۵. آزمایش پس از Rewrite

```bash
echo "action=rewrite&value=httpd&user=$USER" >> /usr/local/directadmin/data/task.queue
da taskq --run "action=rewrite&value=httpd&user=$USER"
nginx -t
```

سپس دوباره `root` را در `nginx.conf` بررسی کنید. تنظیمات افزونه در `.cust_nginx` و فایل Override ذخیره می‌شوند و نباید با Rewrite از بین بروند.

---

## ۷. آزمایش Queue Worker

از صفحه پروژه، در تب **Queue workers** یک Worker با Connection=`database` و Queue=`default` بسازید.

```bash
systemctl list-units 'dalm-worker-*' --all
systemctl status 'dalm-worker-*' --no-pager
journalctl -u 'dalm-worker-*' -n 50 --no-pager
```

انتظار: Unit با `User=` همان کاربر، `WorkingDirectory` پروژه و `ExecStart` با PHP CLI همان پروژه.

---

## ۸. آزمایش Scheduler

از تب **Scheduler** فعال کنید.

```bash
systemctl list-timers 'dalm-schedule-*' --all
systemctl status 'dalm-schedule-*' --no-pager
journalctl -u 'dalm-schedule-*' -n 50 --no-pager
```

Scheduler با systemd timer هر دقیقه `php artisan schedule:run` را اجرا می‌کند. این Timer در UI Cron دایرکت‌ادمین نمایش داده نمی‌شود؛ عمداً از Crontab کاربر استفاده نشده تا با Cronهای دیگر تداخل نکند.

---

## ۹. امنیت و Hardening

### ۹.۱. فایل‌ها

```bash
stat -c '%U:%G %a %n' /usr/local/directadmin/plugins/directadmin_laravel_manager
stat -c '%U:%G %a %n' /var/lib/directadmin-laravel-manager/manager.sqlite
stat -c '%U:%G %a %n' /etc/directadmin-laravel-manager/config.php
stat -c '%U:%G %a %n' /etc/directadmin-laravel-manager/master.key
```

انتظار:

- Plugin: root-owned، دایرکتوری‌ها 755، فایل‌های PHP 644
- DB: 600 root
- Config: 644 root (contains no secrets; must be readable by plugin UI)
- Master key: 600 root

### ۹.۲. سرویس

```bash
systemctl cat dalmd
systemctl show dalmd -p User -p Group -p ProtectSystem -p ProtectHome
```

Daemon با root اجرا می‌شود چون به systemd، Task Queue و فایل‌های DirectAdmin نیاز دارد. سطح API آن محدود و Allowlist-based است. دسترسی SSH به سرور را فقط برای مدیران نگه دارید.

### ۹.۳. فایروال

پورت‌های 2222، 80 و 443 را فقط در صورت نیاز باز نگه دارید. دسترسی به `/run/directadmin-laravel-manager/dalmd.sock` از طریق Token محافظت می‌شود؛ اما بهتر است کاربران عادی SSH نداشته باشند.

### ۹.۴. بکاپ

- از دیتابیس افزونه روزانه بکاپ بگیرید:

```bash
mkdir -p /var/backups/directadmin-laravel-manager
sqlite3 /var/lib/directadmin-laravel-manager/manager.sqlite ".backup '/var/backups/directadmin-laravel-manager/manager-$(date +%F).sqlite'"
```

- بکاپ `/etc/directadmin-laravel-manager/master.key` را جداگانه و امن نگه دارید. بدون آن، Credentialهای Git قابل بازیابی نیستند.
- از `/home` و دیتابیس‌های مشتریان بکاپ DirectAdmin بگیرید.

### ۹.۵. پایش

```bash
tail -f /var/log/directadmin-laravel-manager/dalmd.log
journalctl -u dalmd -f
```

Audit Log در **Admin → Laravel Manager → Audit log** قابل مشاهده است.

---

## ۱۰. ارتقا

```bash
cd /usr/local/directadmin/plugins/directadmin_laravel_manager
bash scripts/upgrade.sh
```

این اسکریپت:

- از دیتابیس بکاپ می‌گیرد
- سرویس را متوقف می‌کند
- Schema را به‌روزرسانی می‌کند
- Unit را بازنویسی می‌کند
- سرویس را بالا می‌آورد

بعد از ارتقا:

```bash
systemctl status dalmd --no-pager
/usr/local/bin/php bin/dalmctl.php status
nginx -t
```

---

## ۱۱. حذف / Rollback

### حذف سرویس بدون حذف پروژه‌ها

```bash
cd /usr/local/directadmin/plugins/directadmin_laravel_manager
bash scripts/uninstall.sh
```

این کار سرویس، Unitها و Logrotate را حذف می‌کند اما:

- `/home` را حذف نمی‌کند
- دیتابیس و Logها را نگه می‌دارد
- فایل‌های پروژه را حذف نمی‌کند

برای حذف کامل State (فقط با تأیید صریح):

```bash
bash scripts/uninstall.sh --purge
```

### برگرداندن DocumentRoot

اگر می‌خواهید DocumentRoot سفارشی را برگردانید، بلوک زیر را از فایل Custom حذف کنید:

```text
# BEGIN DALM MANAGED BLOCK
...
# END DALM MANAGED BLOCK
```

سپس:

```bash
echo "action=rewrite&value=httpd&user=USER" >> /usr/local/directadmin/data/task.queue
da taskq --run "action=rewrite&value=httpd&user=USER"
nginx -t
```

بلوک را در `DOMAIN.cust_nginx` یا `DOMAIN.cust_apache` پیدا کنید. برای Subdomain، خط مربوطه را از `DOMAIN.subdomains.docroot.override` حذف کنید.

---

## ۱۲. عیب‌یابی

| مشکل | بررسی | راه‌حل |
|---|---|---|
| `daemon_unavailable` | `systemctl status dalmd` | `systemctl start dalmd` و Log را ببینید |
| Token missing | `ls /home/USER/.directadmin-laravel-manager/client.token` | `php bin/dalmctl.php ensure-user USER` |
| `nginx_test_failed` | `nginx -t`؛ `/etc/directadmin-laravel-manager/config.php` | `disable_symlinks` یا `acme_compat` را موقتاً `false` کنید و دوباره تست کنید |
| `rewrite_not_applied` | `grep root .../nginx.conf`؛ Task Queue | `da taskq --run ...` و دسترسی Task Queue را بررسی کنید |
| Composer failed | Job log در UI؛ `php -m` | Extension/PHP/Composer را بررسی کنید |
| Worker failed | `systemctl status dalm-worker-*`؛ `journalctl` | Permissionهای `storage`/`bootstrap/cache` و PHP binary را بررسی کنید |
| SSL renewal failed | `.well-known/acme-challenge` | Location/Override و Logهای Nginx را بررسی کنید |
| Quota reached | Limits | Package/User override را تنظیم کنید |
| Project stuck | Jobs/Status | Repair را بزنید؛ Log را ببینید |
| DB locked | `dalmd.log` | فقط یک Daemon باید DB را بنویسد؛ WAL و busy_timeout بررسی شود |

### دستورات تشخیصی سریع

```bash
systemctl status dalmd --no-pager
journalctl -u dalmd -n 100 --no-pager
tail -n 100 /var/log/directadmin-laravel-manager/dalmd.log
nginx -t
systemctl list-units 'dalm-*' --all
ls -l /usr/local/directadmin/data/users/USER/domains/DOMAIN.cust_nginx
grep -n 'root ' /usr/local/directadmin/data/users/USER/nginx.conf | head
```

---

## ۱۳. چک‌لیست پذیرش

- [ ] Daemon فعال است و بعد از Reboot بالا می‌آید.
- [ ] Plugin برای Package فعال است.
- [ ] سهمیه Package و User در Backend اعمال می‌شود.
- [ ] کاربر می‌تواند پروژه جدید بسازد.
- [ ] DocumentRoot روی `public` است.
- [ ] `.env`، `vendor` و `composer.json` از وب قابل دسترسی نیستند.
- [ ] Composer و Artisan با کاربر پروژه اجرا می‌شوند.
- [ ] Queue Worker با systemd اجرا و بعد از Restart بازیابی می‌شود.
- [ ] Scheduler فعال و هر دقیقه اجرا می‌شود.
- [ ] SSL/ACME بعد از تغییر DocumentRoot کار می‌کند.
- [ ] `da build rewrite_confs` تنظیمات را از بین نمی‌برد.
- [ ] حذف پروژه فقط فایل‌های همان پروژه را قرنطینه می‌کند.
- [ ] حذف افزونه پروژه‌ها را حذف نمی‌کند.
- [ ] Audit Log عملیات حساس را ثبت می‌کند.
- [ ] هم‌زمانی درخواست‌ها از سقف عبور نمی‌کند.
