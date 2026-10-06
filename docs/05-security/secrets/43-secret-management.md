# S-43 — Secret Management

## 1. هدف (Purpose)
نگهداری امن رازهای اپ (کلید DB، رمزها، کلیدهای HMAC) خارج از کد و webroot، با مجوز فایل حداقلی، بارگذاری در Boot، و تضمین عدم ورود به Git.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x.
- `scaffolds/config.php` با کلاس `Pure\Core\Config::loadEnv()`.
- دسترسی Shell برای chmod و قرار دادن .env خارج از webroot.
- README پروژه شامل فهرست متغیرهای الزامی (بدون مقادیر واقعی).

## 3. مفهوم (Concept)
راز باید «یک‌جای امن، یک نسخه، خارج از کد» باشد. سه ممنوعیت:
1) راز داخل سورس یا کامیت‌ها؛
2) فایل .env داخل webroot (قابل دانلود در پیکربندی نادرست سرور)؛
3) مجوزهای باز (خواندن/نوشتن گروه یا others).
بارگذاری فقط در Boot انجام می‌شود و به همه‌ی اپ از طریق Config توزیع می‌گردد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| راز در کد/کامیت | ساده | نشت دائمی در تاریخچه‌ی Git | ❌ ممنوع |
| .env خارج از webroot + chmod 600 | ساده، آگاهانه، بدون وابستگی | چرخش دستی | ✅ انتخاب‌شده |
| متغیر محیط سرویس (systemd/FPM pool) | بدون فایل، خوب برای کانتینر | ویرایش نیازمند root | 🔶 مکمل |
| Vault/KMS بیرونی | چرخش و Audit مرکزی | وابستگی خارجی | ❌ خارج از دامنه |

جایگزین: تزریق env از systemd سرویس — برای استقرار خودکار مکمل خوبی است ولی مدل پروژه (PHP خالص + bin/php) بر فایل .env امن تکیه می‌کند.

## 5. طراحی (Design)
- مسیر: `/etc/myapp/.env` یا `../.env` خارج از webroot؛ هرگز `public/.env`.
- مجوز: `chmod 600` + مالک کاربر سرویس PHP؛ دایره‌ی والد `750`.
- `Config::loadEnv()` در نقطه‌ی ورود (front controller / bin/php) پیش از هر چیز.
- `.env.example` (بدون مقادیر واقعی) در Git و `.env` در `.gitignore` از روز اول.
- شکست ساکت ممنوع: متغیر غایب = خطای واضح در Boot.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — راز در کد و .env در webroot:**
```php
final class DbConfig {
    public const HOST = 'db.internal';
    public const USER = 'app';
    public const PASS = 'S3cret!2024'; // در Git ماندگار می‌شود
}
// public/.env با مجوز 644 — یک پیکربندی غلط nginx آن را عمومی می‌کند
```
دلیل ناامنی: تاریخچه‌ی Git هرگز پاک‌شدن را تضمین نمی‌کند؛ و serve شدن .env رازها را به کل اینترنت می‌دهد.

✅ **امن — جای‌گذاری و بارگذاری از خارج webroot:**
```bash
install -m 600 -o www-data -g www-data .env /etc/myapp/.env
echo '.env' >> .gitignore   # و از ابتدا کامیت نشده باشد
```

```php
<?php
// scaffolds/config.php — بخش مرتبط
namespace Pure\Core;

final class Config
{
    private static ?self $i = null;
    private array $data = [];

    public static function instance(): self { return self::$i ??= new self(); }

    public function loadEnv(string $path): void
    {
        if (!is_file($path)) {
            throw new \RuntimeException('فایل پیکربندی یافت نشد: ' . basename($path));
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
            $k = trim($k); $v = trim($v, " \t\"'");
            $this->data[$k] = $v;
            $_ENV[$k] = $v; // برای اجزایی که مستقیم $_ENV می‌خوانند (S-44)
        }
    }

    public function get(string $key, ?string $default = null): ?string {
        return $this->data[$key] ?? (getenv($key) ?: $default);
    }

    public function requireKey(string $key): string {
        $v = $this->get($key);
        if ($v === null || $v === '') {
            throw new \RuntimeException("متغیر الزامی $key تعریف نشده است");
        }
        return $v;
    }
}

// Boot (front controller / bin/php):
// \Pure\Core\Config::instance()->loadEnv('/etc/myapp/.env');
```
دلیل امنیت: راز خارج از webroot و Git، مجوز 600، خطای صریح در غیبت راز، و نبود مقدار پیش‌فرضِ امنیت‌شکن.

### جدول کنترل‌ها

| کنترل | اجرا | ابزار |
|---|---|---|
| خارج از webroot | `/etc/myapp/.env` | install |
| مجوز حداقلی | `600` / دایره `750` | chmod/chown |
| عدم ورود به Git | `.gitignore` از روز اول | git |
| الگوی بدون مقدار | `.env.example` | git |
| غیبت راز = خطا | `requireKey()` | Config |

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/config.php";
\Pure\Core\Config::instance()->loadEnv("/etc/myapp/.env");
echo strlen(\Pure\Core\Config::instance()->requireKey("DB_PASS")) . " کاراکتر";'
```
خروجی انتظاری: طول رمز DB؛ اگر فایل یا کلید نباشد، پیام خطای واضح نمایش داده می‌شود (نه مقدار پیش‌فرض ناامن).

## 8. محدودیت‌ها و هشدارها (Limitations)
- راز لو رفته با پاک‌کردن فایل از Git «پاک» نمی‌شود؛ چرخش کلید (S-44) الزامی است.
- خروجی `getenv` در FPM می‌تواند با phpinfo افشا شود؛ phpinfo ممنوع (S-45).
- پشتیبان‌گیری (Backup) شامل .env هم می‌شود؛ مجوز و مقصد Backup باید امن باشد.
- محیط‌های staging/prod باید فایل‌های جدا با مجوز جدا داشته باشند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (.env خارج webroot، chmod 600، خارج از Git)
- [ ] هیچ رازی در سورس، تست یا لاگ ظاهر نمی‌شود

## 10. منابع و ارجاعات (References)
- php.net: `parse_ini_file`، `getenv`
- OWASP: Secrets Management Cheat Sheet (مرجع)
