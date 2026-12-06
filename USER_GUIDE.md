# راهنمای استفاده از Laravel Manager

این راهنما برای مشتریان هاست نوشته شده است. با Laravel Manager می‌توانید بدون SSH پروژه‌های Laravel خود را بسازید، نصب کنید و مدیریت کنید.

> دسترسی شما فقط به پروژه‌های خودتان محدود است. هر پروژه با کاربر هاست خودتان اجرا می‌شود و رمزها یا فایل‌های سایر کاربران قابل مشاهده نیست.

---

## ۱. ورود و باز کردن افزونه

1. وارد DirectAdmin شوید.
2. از منوی کاربری، **Laravel Manager** را انتخاب کنید.
3. اگر افزونه را نمی‌بینید، یعنی برای Package شما فعال نشده است؛ با مدیر سرور تماس بگیرید.

در صفحه اصلی، فهرست پروژه‌ها، وضعیت آن‌ها و سقف پروژه‌هایتان نمایش داده می‌شود.

---

## ۲. ساخت پروژه جدید Laravel

روی **New project** بزنید.

### ۲.۱. انتخاب منبع

- **New Laravel**: نصب یک پروژه Laravel تازه.
- **Git repository**: دریافت پروژه از مخزن HTTPS.

### ۲.۲. انتخاب دامنه

دامنه اصلی یا یکی از Subdomainهای موجود خود را انتخاب کنید.

> در نسخه فعلی، دامنه/Subdomain باید از قبل در DirectAdmin ساخته شده باشد. اگر دامنه موردنظر در لیست نیست، ابتدا آن را در DirectAdmin بسازید.

### ۲.۳. نام و Folder

- **Name**: نام نمایشی پروژه.
- **Folder**: نام پوشه پروژه. فقط حروف کوچک انگلیسی، عدد و خط تیره.

مثال: `shop`, `my-app`, `blog-2026`.

### ۲.۴. نسخه PHP

نسخه‌های مجاز توسط مدیر سرور تعیین می‌شوند. برای Laravel جدید، PHP 8.3 یا بالاتر پیشنهاد می‌شود.

- Laravel 13: PHP 8.3 تا 8.5
- Laravel 12: PHP 8.2 تا 8.5

### ۲.۵. نسخه Laravel

نسخه‌های مجاز را مدیر سرور تعیین می‌کند. Laravel 13 برای پروژه جدید پیشنهاد می‌شود.

### ۲.۶. Git (در صورت انتخاب Git)

- **HTTPS Git URL**: مثل `https://github.com/owner/repo.git`
- **Branch**: مثلاً `main` یا `production`
- **Access token**: برای مخزن خصوصی. Token فقط رمزنگاری‌شده ذخیره می‌شود و در Log نمایش داده نمی‌شود.

> در نسخه فعلی فقط HTTPS پشتیبانی می‌شود؛ آدرس SSH (`git@...`) فعال نیست.

پس از Create، عملیات نصب شروع می‌شود. Composer ممکن است چند دقیقه طول بکشد. صفحه را نبندید؛ Progress و Log نمایش داده می‌شود.

---

## ۳. افزودن پروژه موجود (Import)

اگر پروژه Laravel شما از قبل روی هاست قرار دارد:

1. **Import** را انتخاب کنید.
2. دامنه را انتخاب کنید.
3. مسیر پروژه را وارد کنید؛ مثلاً:
   ```text
   /home/USERNAME/domains/example.com/my-app
   ```
4. نام، Folder و PHP را انتخاب کنید.
5. Import را بزنید.

شرایط مسیر:

- داخل پوشه همان دامنه باشد.
- متعلق به کاربر هاست شما باشد.
- شامل `artisan`، `composer.json` و `public/index.php` باشد.
- Symlink نباشد.

اگر `vendor` وجود نداشته باشد، Composer نصب می‌شود.

---

## ۴. صفحه پروژه

با کلیک روی هر پروژه، صفحه مدیریت آن باز می‌شود. تب‌ها:

### ۴.۱. Overview

- وضعیت پروژه
- دامنه، PHP، نسخه Laravel
- مسیر برنامه و `public`
- Git URL
- آخرین خطا
- Jobهای اخیر
- تغییر نسخه PHP

اگر پروژه در وضعیت `failed` باشد، متن خطا را ببینید و در صورت نیاز **Repair** را بزنید.

### ۴.۲. .env

فایل `.env` محل تنظیمات پروژه است.

- برای مشاهده کلیدها، **Refresh** را بزنید.
- مقادیر حساس مثل `APP_KEY`، `DB_PASSWORD` و Tokenها Mask می‌شوند.
- برای افزودن/تغییر یک متغیر، Key و Value را وارد کنید و **Set variable** را بزنید.
- برای حذف یک کلید، روی **Remove** بزنید.

نکات:

- `APP_KEY` را دستی تغییر ندهید. اگر خالی/خراب شد، **Repair** یا درخواست بازسازی به مدیر بدهید.
- برای MySQL، مقادیر `DB_HOST`، `DB_DATABASE`، `DB_USERNAME` و `DB_PASSWORD` را از DirectAdmin (بخش MySQL) بگیرید.
- `.env` هیچ‌وقت داخل `public` قرار نمی‌گیرد و از وب قابل خواندن نیست.

### ۴.۳. Commands

دکمه‌های آماده:

- **Composer install** — نصب وابستگی‌ها از `composer.lock`
- **Composer update** — به‌روزرسانی وابستگی‌ها (احتیاط)
- **Dump autoload** — بازسازی Autoload
- **Run migrations** — اجرای Migrationها (نیاز به تأیید)
- **Migration status**
- **Clear cache / Config / Route / View**
- **Cache config / Cache routes**
- **Optimize / Clear optimization**
- **Storage link**
- **Restart queue**
- **Composer require** — افزودن Package جدید مثل `vendor/package` با نسخه `^1.0`

> Migration روی دیتابیس واقعی اثر می‌گذارد. قبل از اجرا مطمئن شوید بکاپ دارید.

### ۴.۴. Logs

- Logهای Laravel در `storage/logs`
- Logهای مدیریتی/Job در پوشه اختصاصی افزونه

فایل را انتخاب کنید و **Log tail** را بزنید. برای مشاهده کامل، از DirectAdmin File Manager استفاده کنید.

### ۴.۵. Queue workers

اگر پروژه از Queue استفاده می‌کند:

1. Queue name را وارد کنید (مثلاً `default`).
2. Connection را انتخاب کنید (`database` یا `redis`).
3. Tries و Timeout را تنظیم کنید.
4. **Add worker** را بزنید.

هر Worker:

- با کاربر هاست شما اجرا می‌شود.
- با systemd مدیریت می‌شود.
- بعد از Reboot سرور خودکار بالا می‌آید.
- قابل Start/Stop/Restart/Delete است.

تعداد Workerها توسط مدیر سرور محدود می‌شود.

### ۴.۶. Scheduler

برای اجرای `php artisan schedule:run` هر دقیقه، **Enable scheduler** را بزنید.

- Scheduler با systemd timer اجرا می‌شود.
- در صفحه Cron دایرکت‌ادمین نمایش داده نمی‌شود؛ این کار عمدی است تا Cronهای دیگر شما دست‌کاری نشوند.
- برای غیرفعال‌کردن، **Disable scheduler** را بزنید.

### ۴.۷. Backups

- **Create backup** یک فایل `.tar.gz` امن از پروژه (بدون `vendor`، `node_modules` و `.git`) می‌سازد.
- فایل‌ها در Home شما نگهداری می‌شوند و فقط برای خودتان قابل خواندن هستند.
- برای دانلود، از DirectAdmin File Manager به مسیر زیر بروید:
  ```text
  /home/USERNAME/.directadmin-laravel-manager/backups
  ```
- حذف Backup از همین تب انجام می‌شود.
- **Restore خودکار در نسخه فعلی وجود ندارد.** برای بازگردانی، از بکاپ DirectAdmin یا File Manager استفاده کنید و در صورت نیاز از مدیر کمک بگیرید.

### ۴.۸. Danger zone

برای حذف پروژه:

1. نام پروژه را دقیقاً وارد کنید.
2. **Delete project** را بزنید.

رفتار حذف:

- Workerها و Scheduler متوقف و حذف می‌شوند.
- DocumentRoot سفارشی حذف می‌شود.
- پوشه برنامه به `trash` منتقل می‌شود (قرنطینه).
- `public_html`، دامنه و فایل‌های دیگر شما حذف نمی‌شوند.
- رکورد پروژه Soft Delete می‌شود.

---

## ۵. تغییر نسخه PHP

در تب Overview، بخش **PHP version**:

1. نسخه جدید را انتخاب کنید.
2. **Change PHP** را بزنید.
3. تأیید کنید.

افزونه:

- سازگاری Extensionها را بررسی می‌کند.
- Selector دایرکت‌ادمین را تغییر می‌دهد.
- Worker/Scheduler را ری‌استارت می‌کند.
- در صورت خطا، تغییر را برمی‌گرداند.

اگر پروژه بعد از تغییر PHP کار نکرد، **Repair** را بزنید و Logها را ببینید.

---

## ۶. محدودیت‌ها و سهمیه

مدیر سرور برای Package و کاربر شما محدودیت تعیین می‌کند:

- تعداد پروژه
- نسخه‌های PHP مجاز
- نسخه‌های Laravel مجاز
- اجازه New/Git/Import
- تعداد Worker
- اجازه Scheduler و Backup

اگر به سقف رسیده‌اید:

- یک پروژه را حذف کنید تا ظرفیت آزاد شود، یا
- از مدیر سرور درخواست افزایش سهمیه کنید.

پروژه‌های `failed` که پاک‌سازی شده‌اند، معمولاً سهمیه را آزاد می‌کنند.

---

## ۷. خطاهای رایج

| پیام | معنا | کار شما |
|---|---|---|
| `The Laravel Manager service is not running` | Daemon روی سرور فعال نیست | به مدیر سرور اطلاع دهید |
| `The plugin client token is missing` | Token کاربر ساخته نشده | مدیر: `dalmctl ensure-user USER` |
| `The selected domain or subdomain does not belong to this account` | دامنه مال شما نیست/وجود ندارد | دامنه را در DirectAdmin بسازید |
| `A project already uses this domain or subdomain` | برای این دامنه پروژه ثبت شده | دامنه/Subdomain دیگر انتخاب کنید |
| `This PHP version is not allowed` | مدیر این PHP را مجاز نکرده | PHP مجاز انتخاب کنید |
| `This Laravel version is not compatible...` | PHP و Laravel سازگار نیستند | PHP بالاتر یا Laravel پایین‌تر |
| `Composer failed` | نصب وابستگی‌ها شکست خورد | Job log را ببینید؛ Extension/PHP را بررسی کنید |
| `Project health check failed` | فایل‌های اصلی یا اجرای Artisan مشکل دارد | `.env` و Log را بررسی کنید؛ Repair بزنید |
| `The maximum number of workers...` | سقف Worker | Worker کمتر یا درخواست افزایش |
| `Backup quota` | سقف Backup | Backup قدیمی را حذف کنید |
| `nginx -t failed` | کانفیگ وب‌سرور مشکل دارد | فوراً به مدیر سرور اطلاع دهید |

---

## ۸. نکات امنیتی برای مشتری

- رمز دیتابیس و Tokenها را در `.env` نگه دارید؛ آن را در Git عمومی Commit نکنید.
- `APP_DEBUG=false` در محیط واقعی.
- از `public` برای فایل‌های عمومی استفاده کنید؛ فایل‌های خصوصی را در `storage` بگذارید.
- فایل `.env` را در File Manager به دیگران ندهید.
- Backupها را در جای امن نگه دارید؛ ممکن است شامل `.env` باشند.
- اگر Token Git شما لو رفت، آن را در ارائه‌دهنده مخزن باطل کنید و پروژه را دوباره تنظیم کنید.
- برای SSL، دامنه باید به سرور اشاره کند و پورت 80 باز باشد.

---

## ۹. کارهای خارج از این پنل

برخی کارها همچنان در DirectAdmin انجام می‌شوند:

- ساخت دامنه/Subdomain
- ساخت دیتابیس MySQL و کاربر آن
- SSL/Let’s Encrypt
- DNS
- ایمیل
- تنظیمات PHP سراسری
- بکاپ/ریستور کامل هاست

Laravel Manager این موارد را حذف نمی‌کند؛ فقط مدیریت پروژه Laravel را ساده می‌کند.

---

## ۱۰. دریافت کمک

اگر پروژه در وضعیت `failed` ماند:

1. **Repair** را بزنید.
2. تب **Logs** و آخرین Job را ببینید.
3. کد خطا و زمان را به مدیر سرور بدهید.

مدیر سرور می‌تواند این دستورات را اجرا کند:

```bash
systemctl status dalmd --no-pager
journalctl -u dalmd -n 100 --no-pager
tail -n 100 /var/log/directadmin-laravel-manager/dalmd.log
php /usr/local/directadmin/plugins/directadmin_laravel_manager/bin/dalmctl.php status
```
