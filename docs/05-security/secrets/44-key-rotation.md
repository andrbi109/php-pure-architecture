# S-44 — Key Rotation

## 1. هدف (Purpose)
تعریف سازوکار چرخش کلیدهای HMAC/رمزنگاری بدون قطع نشست‌ها و بدون باطل‌سازی همگانی توکن‌ها؛ با نسخه‌گذاری کلید (kid) و کلاس کامل `KeyRing`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x.
- `scaffolds/config.php` (بارگذاری کلیدها از .env — S-43) و `scaffolds/crypto.php`.
- درک S-40 (امضای کوکی) و S-48 (ثبت رخداد چرخش).

## 3. مفهوم (Concept)
هر امضا باید بداند با «کدام» کلید ساخته شده است؛ وگرنه چرخش یعنی باطل‌کردن همه‌چیز. راه‌حل استاندارد: شناسه‌ی کلید (kid) به‌عنوان پیشوند امضا — قالب `kid.mac` — و نگهداری هم‌زمان کلید فعال و کلیدهای قدیمی در پنجره‌ی هم‌پوشانی. تأیید، امضا را با kid مربوطه چک می‌کند؛ تولید، همیشه با کلید فعال انجام می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| تک‌کلید همیشه | ساده | چرخش = باطل‌سازی همگانی | ❌ |
| kid + پنجره‌ی هم‌پوشانی | چرخش بی‌دردسر، ابطال هدفمند | کد کمی پیچیده‌تر | ✅ انتخاب‌شده |
| چرخش خودکار هر درخواست | حداکثر امنیت | غیرعملی و ناسازگاری‌زا | ❌ |

جایگزین: چرخش خودکار زمان‌بندی‌شده با Cron — برای محیط‌های بزرگ درست است، اما در اپ خالص، چرخش دستیِ مستندشده با بازه‌ی مشخص کافی و قابل Audit است.

## 5. طراحی (Design)
- کلیدها در .env با الگوی `KEY_AUTH_<kid>` و `KEY_AUTH_ACTIVE=<kid>`؛ kid مانند `k1`، `k2`.
- امضا: `kid . '.' . hexmac`؛ تأیید: جداسازی kid، انتخاب کلید، مقایسه با `hash_equals`.
- حذف کلید قدیمی فقط پس از پایان TTL داده‌های امضاشده با آن (مثلاً ۳۰ روز).
- ثبت رخداد چرخش در SecurityAuditLogger و اجرای تست رگرسیون پس از هر چرخش.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — امضای بدون kid و تعویض خاموش:**
```php
define('HMAC_KEY', 'old-key-material'); // فردا دستی عوض می‌شود
$mac = hash_hmac('sha256', $data, HMAC_KEY);
```
دلیل ناامنی: پس از تعویض کلید، همه‌ی کوکی‌ها و توکن‌های موجود بی‌اعتبار می‌شوند؛ کاربران از سیستم بیرون می‌افتند و عیب‌یابی کور است.

✅ **امن — KeyRing کامل با kid:**
```php
<?php
namespace Pure\Security;

final class KeyRing
{
    /** @var array<string, string> kid => raw key */
    private array $keys = [];
    private string $activeKid;

    public function __construct(private string $purpose = 'AUTH')
    {
        $prefix = "KEY_{$this->purpose}_";
        $active = (string) ($_ENV["{$prefix}ACTIVE"] ?? 'k1'); // منبع: $_ENV پس از loadEnv — Config singleton ندارد (سند C-28)
        foreach ($_ENV as $name => $value) { // با loadEnv پر شده است (S-43)
            if (!str_starts_with((string) $name, $prefix)) continue;
            $kid = substr((string) $name, strlen($prefix));
            if ($kid === 'ACTIVE') continue;
            $raw = base64_decode((string) $value, true);
            if ($raw === false || strlen($raw) < 32) {
                throw new \RuntimeException("کلید نامعتبر: {$this->purpose}/{$kid}");
            }
            $this->keys[$kid] = $raw;
        }
        if (!isset($this->keys[$active])) {
            throw new \RuntimeException('کلید فعال تعریف نشده است');
        }
        $this->activeKid = $active;
    }

    public function sign(string $data): string
    {
        $mac = hash_hmac('sha256', $data, $this->keys[$this->activeKid], true);
        return $this->activeKid . '.' . bin2hex($mac);
    }

    public function verify(string $signed, string $data): bool
    {
        $kid = strtok($signed, '.');
        $mac = (string) strtok('.');
        if ($kid === false || $mac === '' || !isset($this->keys[$kid])) return false;
        $expected = hash_hmac('sha256', $data, $this->keys[$kid], true);
        return hash_equals($expected, (string) hex2bin($mac));
    }

    public function activeKid(): string { return $this->activeKid; }
}

// .env:
// KEY_AUTH_ACTIVE=k2
// KEY_AUTH_k1=<base64 کلید ۳۲+ بایت — قدیمی، تا پایان TTL>
// KEY_AUTH_k2=<base64 کلید ۳۲+ بایت — فعال>
```
دلیل امنیت: تأیید بر اساس kid با `hash_equals`، خطای صریح برای کلید بد یا کم‌طول، و امکان هم‌زیستی کلید قدیم و جدید.

### جدول استراتژی چرخش

| پارامتر | سیاست پیشنهادی |
|---|---|
| بازه‌ی زمانی | هر ۹۰ روز یا هنگام خروج کاربر حساس |
| تریگر فوری | لو رفتن کلید، اعلام حادثه |
| انتشار | افزودن کلید جدید → تعویض ACTIVE → تست |
| هم‌پوشانی | کلید قدیمی تا پایان TTL داده‌ها نگه داشته شود |
| حذف | پس از TTL؛ ثبت در SecurityAuditLogger |
| قالب kid | `k<n>` یا تاریخ `2025.07`؛ فقط [a-zA-Z0-9._-] |

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/config.php";
(new \Pure\Core\Config())->loadEnv("/etc/myapp/.env"); // Config instance است (سند C-28)
$ring = new \Pure\Security\KeyRing();
$s = $ring->sign("payload");
var_dump($s, $ring->verify($s, "payload"));'
```
خروجی انتظاری: رشته‌ای مانند `string(72) "k2.9f1c…"` و `bool(true)`؛ پس از چرخش، امضاهای k1 همچنان تا TTL تأیید می‌شوند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- kid بخشی از داده‌ی عمومی است؛ نام‌گذاری نباید حساس باشد (نه «prod-admin-key»).
- KeyRing رمزنگاری نمی‌کند؛ برای رمزنگاری داده از `scaffolds/crypto.php` با همین الگوی kid استفاده کنید.
- تعداد کلیدهای فعال را کوتاه نگه دارید؛ انباشت کلید قدیمی سطح حمله را بالا می‌برد.
- در چند سرور، ترتیب انتشار مهم است: کلید جدید همه‌جا، سپس تعویض ACTIVE.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (hash_equals، اعتبارسنجی طول کلید، kid سالم)
- [ ] برنامه‌ی چرخش + تریگر حادثه مستند شده است

## 10. منابع و ارجاعات (References)
- php.net: `hash_hmac`، `hash_equals`، `base64_decode`
- OWASP: Cryptographic Storage Cheat Sheet (مرجع)
