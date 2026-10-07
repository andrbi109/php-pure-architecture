# D-06 — Secret Injection

## 1. هدف (Purpose)
تزریق امن اسرار (رمز DB، کلیدهای HMAC، توکن‌ها) به اپلیکیشن از طریق `.env` خارج از webroot، با permissions محدود، بارگذاری در Front Controller، و اطمینان از اینکه هیچ secretی در خطاها/لاگ‌ها/پاسخ‌ها ظاهر نمی‌شود.

## 2. پیش‌نیازها (Prerequisites)
- ساختار D-04: `.env` بیرون از webroot و در `config/` (خودِ config/ هم deny شده).
- `Pure\Core\EnvDetector` از سند D-07 برای پارس دستی .env.
- اجرا با FPM و کاربر مشخص (سند D-03) برای permissions مؤثر.

## 3. مفهوم (Concept)
اسرار نباید در کد، در `config/default.php` یا در آرشیو release (سند D-10) باشند. مسیر رسمی: فایل `.env` روی سرور (خارج از release archive) → پارس در boot → ثبت در Config → خواندن فقط در runtime. سه قانون دفاعی:
1. **مکانی**: فایل بیرون webroot + deny pattern در وب‌سرور.
2. **سیستم‌عاملی**: `0640`، مالک deploy، گروه www-data؛ فقط FPM بخواند.
3. **اپلیکیشنی**: error handler هرگز مقادیر config را نمی‌نویسد؛ در خطا فقط کلیدهای maskشده.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| .env فایل + پارسر PHP | ساده، صفر وابستگی، قابل chown | باید permissions را بشناسیم | ✅ انتخاب |
| متغیر محیطی FPM (env[KEY]) | در سطح process، بدون فایل | محرمانگی با read توسط user | تکمیلی |
| Secret Manager ابری (Vault/SSM) | rotation مرکزی | وابستگی خارجی + شبکه | رد (قاعده زرو-دپندنسی) |
| رمز در config/prod.php | بدون فایل اضافه | در git/release لو می‌رود | رد مطلق |

مقایسه با جایگزین: `env[KEY]=...` در pool.d امن است ولی تغییر secret نیاز به reload FPM دارد؛ فایل .env چرخش سریع‌تر و diffable بودن دارد؛ در ترکیب هر دو (env[KEY] برای کلید بحرانی، .env برای بقیه) انعطاف حاصل می‌شود.

## 5. طراحی (Design)
فرمت `.env`: `KEY=value`، `#` کامنت، بدون quote پیچیده؛ مقادیر چندسطحی با `__` برای dot-notation (`DB__DSN`). پارس با `file()` خط‌به‌خط و بدون eval. جدول کلیدهای استاندارد:

| کلید | مثال | استفاده | حساسیت |
|---|---|---|---|
| APP_KEY | 32byte hex | HMAC/CSRF | بالا |
| DB__DSN | /var/.../app.sqlite | PDO/SQLite3 | متوسط |
| SMTP_PASS | **** | Mailer | بالا |
| TUNNEL_TOKEN | **** | tunnel.sh | بالا |

## 6. پیاده‌سازی (Implementation)

```bash
#!/usr/bin/env bash
# scripts/provision-secrets.sh — ساخت .env با permissions درست (بار اول)
set -euo pipefail
log() { echo "[$(date '+%F %T')] [secrets] $*"; }
TARGET="${1:?usage: provision-secrets.sh <release-dir>}"
if [[ -f "$TARGET/config/.env" ]]; then log "exists — skip (نابود کردن secret ممنوع)"; exit 0; fi
KEY="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
install -m 640 -o deploy -g www-data /dev/null "$TARGET/config/.env"
cat > "$TARGET/config/.env" <<EOF
# تولیدشده با provision-secrets.sh — در git قرار نگیرد
APP_KEY=$KEY
DB__DSN=/var/www/app/shared/var/app.sqlite
SMTP_PASS=change-me
EOF
log "wrote $TARGET/config/.env (0640 deploy:www-data)"
```

```php
<?php // src/App/Support/SecretLoader.php — بارگذاری در Front Controller
declare(strict_types=1);

namespace App\Support;

use Pure\Core\Config;

final class SecretLoader
{
    private const REQUIRED = ['APP_KEY'];

    /** @return array<string,string> */
    public static function load(string $envPath, Config $cfg): array
    {
        if (!is_file($envPath)) { throw new \RuntimeException('env file missing'); }
        $perm = fileperms($envPath) & 0777;
        if ($perm & 0007) { error_log("secrets: .env permissions too open: " . decoct($perm)); }
        $secrets = [];
        foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) { continue; }
            $pos = strpos($line, '=');
            if ($pos === false) { continue; }
            [$k, $v] = [substr($line, 0, $pos), substr($line, $pos + 1)];
            $secrets[$k] = $v;
            if (str_contains($k, '__')) {
                $cfg->set(str_replace('__', '.', strtolower($k)), $v);
            } else {
                $cfg->set(strtolower($k), $v);
            }
        }
        foreach (self::REQUIRED as $k) {
            if (!isset($secrets[$k])) { throw new \RuntimeException("secret missing: {$k}"); }
        }
        return $secrets;
    }

    /** mask برای لاگ: فقط طول و ۴ کاراکتر آخر */
    public static function mask(string $s): string
    {
        $n = strlen($s);
        return $n <= 4 ? str_repeat('*', $n) : str_repeat('*', $n - 4) . substr($s, -4);
    }
}
```

فراخوانی در Front Controller (قبل از routing):
```php
SecretLoader::load($root . '/config/.env', $cfg);
```

## 7. مثال استفاده (Usage)
```bash
bash scripts/provision-secrets.sh /var/www/app/releases/release-1
# انتظاری: [..] [secrets] wrote /var/www/app/releases/release-1/config/.env (0640 deploy:www-data)
bin/php -r 'require "src/autoload.php"; use App\Support\SecretLoader; use Pure\Core\Config;
$c=new Config(); $s=SecretLoader::load("config/.env",$c);
echo "APP_KEY=", SecretLoader::mask($s["APP_KEY"]), PHP_EOL, "dsn=", $c->get("db.dsn"), PHP_EOL;'
# انتظاری: APP_KEY=********************************d4f2
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پارسر دستی: پشتیبانی از quote چندخطی و escape ندارد — کلیدها را یک‌خطی نگه دارید.
- چرخش APP_KEY سبب invalid شدن همه‌ی token/sessionهای امضاشده می‌شود؛ برنامه‌ریزی rotation (سند S-44).
- لاگ خطا هرگز array config را چاپ نکند؛ فقط `SecretLoader::mask()`.
- در sandbox پردازش‌ها ephemeral است؛ `.env` باید بعد از هر restart دوباره provision شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (پارسر دستی، بدون dotenv package)
- [ ] سازگار با PHP 8.x (str_starts_with، strict_types)
- [ ] اجراشدنی با bin/php (Usage مثال مستقیم دارد)
- [ ] امن (0640، خارج webroot، fail-fast روی APP_KEY، mask در لاگ)
- [ ] .env در .gitignore و خارج از آرشیو release
- [ ] هشدار خودکار روی permissions باز

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.fileperms.php
- php.net: https://www.php.net/manual/en/function.random-bytes.php
- سند S-43 (Secret Management)، سند S-44 (Key Rotation)، سند D-04 (ساختار).
