# DirectAdmin Laravel Manager

**A secure DirectAdmin plugin for creating and managing Laravel projects without SSH.**

DirectAdmin Laravel Manager lets hosting customers create, deploy, and manage
Laravel applications directly from the DirectAdmin panel. Server administrators
keep control over packages, limits, PHP versions, and project permissions.

> **Status:** v1.0.0 — early release. Test on a staging user and domain before
> using it in production.

## English

### What is it?

DirectAdmin Laravel Manager adds a Laravel workspace to DirectAdmin. Customers
can create a new Laravel project, pull an existing project from Git, or import
an existing application, then manage it from a simple panel.

The plugin is designed for shared hosting: each customer works only with their
own projects, and server-level operations stay under the administrator's control.

### Who is it for?

- Hosting providers that want to offer Laravel hosting
- Server administrators who manage DirectAdmin servers
- Customers who need Laravel management without SSH

### Main features

**For customers**

- Create a new Laravel project
- Deploy from a Git repository
- Import an existing Laravel project
- Choose an allowed PHP version
- Manage `.env`
- Run Composer and Artisan commands
- Run database migrations
- Manage queue workers
- Enable the Laravel scheduler
- View application and operation logs
- Create and remove backups
- Delete projects safely

**For administrators**

- Enable or disable the plugin per hosting package
- Set project limits per package or per user
- Control allowed PHP and Laravel versions
- Enable or disable Git, new installs, imports, queues, scheduler, and backups
- Limit queue workers per project and per user
- Review project status and errors
- Review security audit logs
- Repair users and projects
- Keep customer files isolated from each other

### Security in plain language

- Each customer can only see and manage their own projects.
- Background commands run as the hosting account, not as root.
- Sensitive values such as passwords and tokens are kept out of logs.
- Git credentials are stored encrypted.
- Project document roots are applied through supported DirectAdmin mechanisms.
- Destructive actions require confirmation.

### Requirements

- Ubuntu 24.04
- DirectAdmin 1.714 or newer
- Nginx Standalone + PHP-FPM
- PHP 8.2+ CLI with the required extensions
- Composer 2.x
- systemd

### Quick start

```bash
cd /usr/local/directadmin/plugins
unzip directadmin-laravel-manager-1.0.0.zip
cd directadmin_laravel_manager
bash scripts/install.sh
bash tests/smoke.sh
```

Then enable the plugin for the desired DirectAdmin package and configure limits
in **Admin → Laravel Manager → Limits**.

### Documentation

- [Deployment guide](DEPLOYMENT.md) — installation, verification, upgrade, rollback
- [User guide](USER_GUIDE.md) — how customers use the panel
- [Development notes](DEVELOPMENT.md) — technical overview and architecture
- [Security test plan](tests/README.md) — isolation, quota, symlink, and command tests

### Current v1 scope

- Nginx Standalone is supported. Apache and Nginx+Apache are intentionally rejected.
- Existing domains and subdomains are required; the panel does not create them yet.
- Git over HTTPS is supported. SSH deploy keys are not enabled in v1.
- The scheduler uses systemd timers and does not appear in the DirectAdmin Cron UI.
- Backup restore is manual. Use DirectAdmin backups or File Manager to restore.
- Reseller-level management is planned for a later release.

### License

This project is **source-available**, not open source. It is released under the
**DirectAdmin Laravel Manager Source-Available License 1.0**:

- Free to use, including commercial use and paid hosting services
- Free to copy and share unmodified versions
- No right to modify or distribute modified versions
- Changes are welcome as proposals or patches and are reviewed by the maintainer

See [LICENSE](LICENSE) for the full terms and [CONTRIBUTING.md](CONTRIBUTING.md)
for the contribution process.

For permissions beyond this license, contact the maintainer through the official
repository.

---

## فارسی

### این پروژه چیست؟

**DirectAdmin Laravel Manager** یک افزونه برای دایرکت‌ادمین است که به مشتریان
هاست اجازه می‌دهد بدون SSH پروژه‌های Laravel خود را بسازند، نصب کنند و مدیریت
کنند. مدیر سرور هم کنترل کامل روی پکیج‌ها، محدودیت‌ها، نسخه PHP و دسترسی‌ها
دارد.

این افزونه برای هاست اشتراکی طراحی شده است: هر مشتری فقط به پروژه‌های خودش
دسترسی دارد و عملیات حساس سرور در اختیار مدیر باقی می‌ماند.

### مناسب چه کسانی است؟

- شرکت‌های هاستینگ که می‌خواهند سرویس Laravel ارائه دهند
- مدیران سرورهای DirectAdmin
- مشتریانی که می‌خواهند بدون SSH پروژه Laravel را مدیریت کنند

### امکانات اصلی

**برای مشتریان**

- ساخت پروژه جدید Laravel
- دریافت پروژه از مخزن Git
- افزودن پروژه موجود
- انتخاب نسخه PHP مجاز
- مدیریت فایل `.env`
- اجرای Composer و Artisan
- اجرای Migration
- مدیریت Queue Worker
- فعال‌سازی زمان‌بند Laravel
- مشاهده Logهای برنامه و عملیات
- ساخت و حذف Backup
- حذف امن پروژه

**برای مدیران**

- فعال یا غیرفعال کردن افزونه برای هر پکیج
- تعیین سقف پروژه برای پکیج یا کاربر
- کنترل نسخه‌های مجاز PHP و Laravel
- کنترل Git، نصب جدید، Import، Queue، Scheduler و Backup
- محدودیت تعداد Worker برای هر پروژه و هر کاربر
- مشاهده وضعیت و خطاهای پروژه‌ها
- مشاهده گزارش‌های امنیتی
- ترمیم کاربران و پروژه‌ها
- جداسازی فایل‌های مشتریان از یکدیگر

### امنیت به زبان ساده

- هر مشتری فقط پروژه‌های خودش را می‌بیند.
- دستورات پس‌زمینه با حساب همان مشتری اجرا می‌شوند، نه با root.
- رمزها و Tokenها در Logها ثبت نمی‌شوند.
- اطلاعات ورود Git به‌صورت رمزنگاری‌شده ذخیره می‌شود.
- Document Root از روش‌های رسمی DirectAdmin تنظیم می‌شود.
- عملیات حذف و تغییرات حساس نیاز به تأیید دارند.

### پیش‌نیازها

- Ubuntu 24.04
- DirectAdmin 1.714 یا جدیدتر
- Nginx Standalone + PHP-FPM
- PHP 8.2+ CLI با Extensionهای موردنیاز
- Composer 2.x
- systemd

### شروع سریع

```bash
cd /usr/local/directadmin/plugins
unzip directadmin-laravel-manager-1.0.0.zip
cd directadmin_laravel_manager
bash scripts/install.sh
bash tests/smoke.sh
```

بعد از نصب، افزونه را برای پکیج موردنظر فعال کنید و در
**Admin → Laravel Manager → Limits** محدودیت‌ها را تنظیم کنید.

### مستندات

- [راهنمای استقرار](DEPLOYMENT.md) — نصب، تست، ارتقا و بازگشت
- [راهنمای کاربر](USER_GUIDE.md) — نحوه استفاده مشتریان
- [یادداشت‌های توسعه](DEVELOPMENT.md) — نمای فنی و معماری
- [چک‌لیست تست امنیتی](tests/README.md) — جداسازی، سهمیه، Symlink و دستورات

### محدوده نسخه ۱

- فقط Nginx Standalone پشتیبانی می‌شود؛ Apache و Nginx+Apache عمداً رد می‌شوند.
- دامنه و Subdomain باید از قبل در DirectAdmin ساخته شده باشد.
- Git فقط با HTTPS پشتیبانی می‌شود؛ SSH Deploy Key در نسخه ۱ فعال نیست.
- Scheduler با systemd timer اجرا می‌شود و در صفحه Cron دایرکت‌ادمین دیده نمی‌شود.
- Restore خودکار Backup وجود ندارد؛ از بکاپ DirectAdmin یا File Manager استفاده کنید.
- مدیریت Reseller در نسخه بعدی اضافه می‌شود.

### لایسنس

این پروژه **Source-Available** است، نه Open Source. لایسنس آن
**DirectAdmin Laravel Manager Source-Available License 1.0** است:

- استفاده آزاد، شامل استفاده تجاری و ارائه سرویس هاستینگ
- کپی و توزیع نسخه‌های بدون تغییر آزاد است
- حق تغییر یا انتشار نسخه تغییر‌یافته وجود ندارد
- تغییرات به‌صورت پیشنهاد یا Patch پذیرفته می‌شوند و توسط نگه‌دارنده بررسی می‌شوند

متن کامل: [LICENSE](LICENSE)  
فرایند مشارکت: [CONTRIBUTING.md](CONTRIBUTING.md)

برای دریافت مجوزهای بیشتر، از طریق مخزن رسمی با نگه‌دارنده تماس بگیرید.

---

**Project:** DirectAdmin Laravel Manager  
**Version:** 1.0.0  
**Documentation:** `DEPLOYMENT.md`, `USER_GUIDE.md`, `DEVELOPMENT.md`
