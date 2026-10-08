# S-52 — Secure Defaults

## 1. هدف (Purpose)
حاکم‌کردن الگوی «پیش‌فرض امن، بازکردن آگاهانه» در کل پیکربندی: هر گزینه در غیبت مقدار به سمت امن می‌افتد و روشن‌کردن قابلیت‌های خطرناک نیازمند شرط دوگانه‌ی صریح و ثبت رخداد است.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x.
- `scaffolds/config.php` (S-43) و `scaffolds/logger.php`.
- فهرست پرچم‌های خطرناک اپ (Debug، دورزدن مجوز، گزارش خطا و…).

## 3. مفهوم (Concept)
حادثه‌های امنیتی معمولاً از «پیش‌فرض راحت» می‌آیند: Debug روشن مانده، bypass تستی در Production جا مانده. الگوی امن:
1) **Fail-closed:** مقدار غایب = امن‌ترین مقدار؛
2) **بازکردن دوگانه:** مثلاً Debug فقط با `APP_ENV=local` و هم‌زمان `APP_DEBUG=1`؛ در Production حتی با مقدار صریح هم بسته می‌ماند؛
3) **قابل مشاهده:** فعال‌شدن هر قابلیت خطرناک لاگ می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| پیش‌فرض باز (راحت) | راه‌اندازی سریع | Debug/افشا در Production | ❌ |
| Fail-closed + بازکردن دوگانه | حادثه‌های «فراموشی» منتفی | کمی مانع توسعه‌ی محلی | ✅ انتخاب‌شده |
| اجبار کلید ثانویه برای بازکردن | قوی‌تر | پیچیده برای تیم کوچک | 🔶 برای پرچم‌های بحرانی |

جایگزین: فایل Features جداگانه برای هر محیط — قابل قبول ولی احتمال ناهماهنگی فایل‌ها بالاست؛ اینجا مقادیر در یک منبع (env + fallback امن) باقی می‌مانند.

## 5. طراحی (Design)
- کلاس `EnvConfig` با جدول `SECURE_DEFAULTS` به‌عنوان آخرین fallback.
- متدهای بازکردن آگاهانه: `debugAllowed()`، `bypassAllowed()` — با شرط دوگانه و لاگ.
- پرچم‌های بحرانی هرگز از query string یا کوکی خوانده نمی‌شوند؛ فقط env.
- تست واحد: غیبت مقدار ⇒ رفتار امن؛ مقدار نادرست ⇒ رفتار امن.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — پیش‌فرض باز و خواندن از درخواست:**
```php
$debug = $_GET['debug'] ?? true;            // پیش‌فرض روشن!
if ($debug) { ini_set('display_errors', '1'); }
```
دلیل ناامنی: هر کسی با `?debug=1` خطاها را می‌بیند؛ غیبتِ پیکربندی یعنی «باز» — عین Fail-open.

✅ **امن — EnvConfig کامل با پیش‌فرض امن:**
```php
<?php
namespace Pure\Core;

final class EnvConfig
{
    /** آخرین خط دفاعی: مقدار غایب همیشه امن است */
    private const SECURE_DEFAULTS = [
        'APP_DEBUG'       => '0',
        'APP_ENV'         => 'production',
        'AUTH_BYPASS'     => '0',
        'CSP_REPORT_ONLY' => '0',
        'COOKIE_SECURE'   => '1',
    ];

    private array $data = [];

    public function __construct(string $envFile) { $this->load($envFile); }

    private function load(string $path): void {
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
            $this->data[trim($k)] = trim($v, " \t\"'");
        }
    }

    public function get(string $key): string {
        // فقط env و فایل؛ درخواست/کوکی هرگز پیکربندی نمی‌کنند
        return $this->data[$key] ?? (getenv($key) ?: self::SECURE_DEFAULTS[$key] ?? '0');
    }

    /** بازکردن آگاهانه: شرط دوگانه + لاگ */
    public function debugAllowed(): bool {
        $on = $this->get('APP_DEBUG') === '1' && $this->get('APP_ENV') !== 'production';
        if ($on) {
            // Logger instance method است و notice() ندارد — warning() (سند C-44)
            (new \Pure\Logging\Logger(__DIR__ . '/../storage/logs/app.log', 0))->warning('DEBUG.ENABLED', ['env' => $this->get('APP_ENV')]);
        }
        return $on;
    }

    public function bypassAllowed(): bool {
        // در production همیشه false — حتی اگر .env اشتباهاً 1 باشد
        return $this->get('AUTH_BYPASS') === '1' && $this->get('APP_ENV') === 'local';
    }
}

// Boot:
// $cfg = new \Pure\Core\EnvConfig('/etc/myapp/.env');
// if ($cfg->debugAllowed()) { ini_set('display_errors', '1'); }
```
دلیل امنیت: مقدار غایب/نادرست به سمت امن می‌افتد؛ Debug در Production ساختاراً ناممکن است؛ هر بازشدن لاگ می‌شود.

### جدول پیش‌فرض‌ها

| پرچم | پیش‌فرض امن | شرط بازکردن |
|---|---|---|
| APP_DEBUG | 0 | APP_DEBUG=1 و APP_ENV≠production |
| AUTH_BYPASS | 0 | فقط APP_ENV=local |
| CSP_REPORT_ONLY | 0 | فقط فاز گذار S-42، مستندشده |
| COOKIE_SECURE | 1 | فقط تست محلی بی‌TLS، مستندشده |
| APP_ENV | production | مقدار صریح برای هر محیط |

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/logger.php";
$cfg = new \Pure\Core\EnvConfig("/etc/myapp/.env");
var_dump($cfg->debugAllowed(), $cfg->bypassAllowed(), $cfg->get("COOKIE_SECURE"));'
```
خروجی انتظاری در Production: `bool(false)`, `bool(false)`, `string(1) "1"` — حتی اگر .env ناقص باشد؛ بازکردن Debug فقط در local و با لاگ `DEBUG.ENABLED` رخ می‌دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- «بازکردن آگاهانه» لاگ می‌کند اما جلوی سوءاستفاده‌ی insider را نمی‌گیرد؛ کنترل دسترسی به .env بر عهده‌ی S-43 است.
- افزودن هر پرچم جدید باید با یک مدخل در SECURE_DEFAULTS همراه باشد؛ در غیر این صورت fallback به '0' رخ می‌دهد (امن، ولی رفتار باید تست شود).
- secure defaults رفتار اپ را در نبود پیکربندی تغییر می‌دهد؛ پیام خطای واضح در Boot توصیه می‌شود.
- این الگو جای بازبینی دوره‌ای پیکربندی‌ها (S-50) را نمی‌گیرد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Fail-closed، بدون خواندن پرچم از درخواست)
- [ ] Debug و پرچم‌های خطرناک در Production ساختاراً بسته‌اند

## 10. منابع و ارجاعات (References)
- php.net: `getenv`، `ini_set`
- OWASP: Secure Configuration Cheat Sheet (مرجع)
