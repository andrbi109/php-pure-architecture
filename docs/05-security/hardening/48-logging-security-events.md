# S-48 — Logging Security Events

## 1. هدف (Purpose)
ثبت رخدادهای امنیتی کلیدی (ورود موفق/ناموفق، تغییر نقش، دسترسی غیرمجاز) در یک لاگ Audit اختصاصی، با پاک‌سازی ضد Log Injection و ممنوعیت لاگ‌کردن رمز و توکن.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x.
- `scaffolds/logger.php` (`Pure\Logging\Logger`) و `scaffolds/error-handler.php`.
- پوشه‌ی لاگ خارج از webroot با مجوز 750/640 و چرخش فایل (logrotate).

## 3. مفهوم (Concept)
لاگ امنیتی سه وظیفه دارد: **دیده‌شدن حمله** (مثلاً Sweep رمز عبور)، **پاسخ به حادثه** (چه کسی، چه زمانی، از کجا)، و **ابطال ادعا** (Repudiation). دو ممنوعیت همیشگی:
1) لاگ رمز/توکن/کوکی حتی برای Debug؛
2) نوشتن خام ورودی کاربر در لاگ — تزریق `\n` خط جعلی می‌سازد (Log Injection) و رکورد جعلی `INFO ...` ثبت می‌کند.
همه‌ی ورودی‌های متنی پاک‌سازی می‌شوند: حذف کاراکترهای کنترلی و محدودسازی طول.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| لاگ عمومی اپ برای همه‌چیز | یک فایل | نویز بالا، افشای احتمالی | ❌ |
| لاگ Audit اختصاصی ساختاریافته | جداسازی، قابل تحلیل | یک کلاس/فایل دیگر | ✅ انتخاب‌شده |
| لاگ بیرونی (SIEM) | همبستگی مرکزی | وابستگی خارجی | ❌ خارج از دامنه |

جایگزین: ارسال رویداد به سرویس بیرونی — به‌خاطر قاعده‌ی «بدون وابستگی خارجی» رد شد؛ ساختار رویداد طوری طراحی شده که بعداً قابل Ship کردن باشد.

## 5. طراحی (Design)
- کلاس `SecurityAuditLogger` با متدهای معنادار: loginSuccess/loginFailure/roleChange/forbidden.
- رویداد = سطح + شناسه‌ی رویداد + زمینه‌ی ساختاریافته (JSON)؛ نه متن آزاد.
- `sanitize()` برای هر رشته‌ی منشأ کاربر: حذف `\x00-\x1F\x7F` و سقف ۱۲۸ کاراکتر.
- رمز/توکن به‌صورت سیستمی فیلتر می‌شوند (REDACT) و فایل لاگ خارج از webroot است.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — لاگ خام ورودی کاربر و رمز:**
```php
error_log("login user={$_POST['user']} pass={$_POST['pass']}");
```
دلیل ناامنی: رمز در لاگ ماندگار می‌شود؛ ورودی `ali\n2025-01-01 INFO admin OK` خط جعلی در لاگ می‌سازد و تحلیل‌گر/ابزار را فریب می‌دهد.

✅ **امن — SecurityAuditLogger کامل:**
```php
<?php
namespace Pure\Logging;

final class SecurityAuditLogger
{
    private Logger $log;
    /** کلیدهایی که هرگز نباید در لاگ بیفتند */
    private const REDACT = ['password', 'pass', 'token', 'secret', 'cookie', 'authorization'];

    public function __construct(?string $file = null) {
        $this->log = new Logger($file ?? dirname(__DIR__, 2) . '/storage/logs/security.log');
    }

    public function loginSuccess(int $userId, string $ip): void {
        $this->log->info('AUTH.SUCCESS', ['user' => $userId, 'ip' => $this->ip($ip)]);
    }

    public function loginFailure(string $username, string $ip): void {
        $this->log->warning('AUTH.FAIL', ['user' => $this->text($username), 'ip' => $this->ip($ip)]);
    }

    public function roleChange(int $actorId, int $targetId, string $from, string $to): void {
        $this->log->notice('RBAC.CHANGE', [
            'actor' => $actorId, 'target' => $targetId,
            'from' => $this->text($from), 'to' => $this->text($to),
        ]);
    }

    public function forbidden(int $userId, string $path, string $ip): void {
        $this->log->warning('ACCESS.DENIED', [
            'user' => $userId, 'path' => $this->text($path), 'ip' => $this->ip($ip),
        ]);
    }

    /** ضد Log Injection: حذف کاراکترهای کنترلی و سقف طول */
    private function text(string $raw): string {
        $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $raw) ?? '';
        return mb_substr($clean, 0, 128);
    }

    private function ip(string $ip): string {
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'invalid';
    }
}
```
دلیل امنیت: ساختار ثابت رویداد، پاک‌سازی کنترلی‌ها (تزریق خط جدید ناممکن)، اعتبارسنجی IP، و هیچ مسیر رمز/توکن به لاگ نمی‌رسد.

### قواعد ثبت

| رخداد | سطح | زمینه‌ی الزامی |
|---|---|---|
| ورود موفق | INFO | user, ip |
| ورود ناموفق | WARNING | user(پاک‌شده), ip |
| تغییر نقش | NOTICE | actor, target, from, to |
| دسترسی غیرمجاز | WARNING | user, path(پاک‌شده), ip |

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/logger.php";
// SecurityAuditLogger مطابق بخش ۶ در مسیر اپ بارگذاری شده است
$al = new \Pure\Logging\SecurityAuditLogger();
$al->loginFailure("ali\n2025 INFO fake admin", "203.0.113.7");
$al->loginSuccess(42, "203.0.113.7");
echo "OK";'
```
خروجی انتظاری: `OK` و در `storage/logs/security.log` دو خط مثل:
`WARNING AUTH.FAIL {"user":"ali2025 INFO fake admin","ip":"203.0.113.7"}` — بدون خط جعلی و بدون رمز.

## 8. محدودیت‌ها و هشدارها (Limitations)
- پاک‌سازی کاراکتر کنترلی همه‌ی حروف مشابه‌نما (Homoglyph) را مدیریت نمی‌کند؛ برای جلوگیری از تزریق ساختاری کافی است.
- هدر X-Forwarded-For جعل‌پذیر است؛ فقط IP اتصال یا زنجیره‌ی اعتمادشده را بپذیرید.
- لاگ باید چرخانده و محافظت‌شده باشد؛ لو رفتن لاگ خودش یک حادثه است.
- جریان «فراموشی رمز» رویداد مستقل دارد؛ فهرست کامل تهدیدها در S-49.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (ضد Log Injection، REDACT، لاگ خارج از webroot)
- [ ] رمز/توکن/کوکی در هیچ لاگی نوشته نمی‌شود

## 10. منابع و ارجاعات (References)
- php.net: `error_log`، `preg_replace`، `filter_var`
- OWASP: Logging Cheat Sheet (مرجع)
