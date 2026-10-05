# C-23 — Session Manager

## 1. هدف (Purpose)
مدیریت امن Session در PHP خام: شروع با تنظیمات سخت‌گیرانه، Flash Messages یک‌بارمصرف، Regenerate ID پس از تغییر سطح دسترسی (ضد Session Fixation) و SessionHandler مبتنی بر DB برای محیط چند Worker. پیاده‌سازی مرجع: `scaffolds/session.php` (کلاس `Pure\Security\Session`) و قواعد امنیتی سند S-39.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/session.php` در `src/Pure/Security/Session.php`.
- برای multi-worker: جدول `sessions(id, data, updated_at)` با مهاجرت سند C-16 و اتصال C-12.
- شروع Session باید قبل از هر خروجی (header) باشد؛ در Front Controller بلافاصله پس از Boot.
- sandbox: وب‌سرور داخلی با `scripts/serve.sh`؛ CLI هم session می‌سازد ولی کوکی ندارد.

## 3. مفهوم (Concept)
پیش‌فرض‌های `session.*` ما سخت‌گیرانه‌اند و هرکدام یک حمله را می‌بندند:
- `use_strict_mode=true`: session id نامعتبر/متولدشده‌ی کلاینت رد می‌شود (ضد Fixation).
- `use_only_cookies=true`: id در URL پخش نمی‌شود (ضد نشت در log/referrer).
- `cookie_httponly=true`: جاوااسکریپت به کوکی دسترسی ندارد (ضد XSS سرقت کوکی).
- `cookie_secure=true` روی HTTPS و `cookie_samesite=Strict` (ضد CSRF با کوکی).
- `gc_maxlifetime=7200`: عمر سمت سرور؛ نام کوکی سفارشی `PURESESS` (ضد fingerprint پیش‌فرض PHP).

**Flash Messages**: مقداری که یک‌بار نوشته و با اولین خواندن حذف می‌شود (`$_SESSION['_flash']`) — الگوی PRG پس از فرم. **Regenerate ID**: پس از لاگین یا تغییر دسترسی، `session_regenerate_id(true)` تا id قدیمی که قبل از احراز هویت دیده شده، بی‌ارزش شود.

**Multi-worker**: هندلر پیش‌فرض فایل فقط برای تک‌سرور درست است؛ وقتی چند worker/سرور داریم، هندلر DB با prepared statement وضعیت را مشترک می‌کند (کد §6).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی ذخیره‌ساز | مزیت | ریسک | تصمیم |
|---|---|---|---|
| هندلر فایل پیش‌فرض | صفر پیکربندی | فقط تک‌سرور؛ پاک‌سازی GC ناهماهنگ | پیش‌فرض تک‌سرور |
| هندلر DB (PDO) | مشترک بین worker؛ backup با DB | سربار کوئری در هر request | انتخاب multi-worker |
| Redis/Memcached | سریع | وابستگی خارجی | رد (ADR-0001) |
| کوکی رمزشده (stateless) | بدون سمت سرور | محدودیت حجم؛ چرخش کلید سخت | خارج از محدوده |

مقایسه با جایگزین کل: فریم‌ورک‌ها session با امکانات flash/csrf-token_bundle می‌دهند؛ ما فقط سه چیز می‌خواهیم (شروع امن، flash، regenerate) و هندلر DB را به‌صورت ~۶۰ خط می‌نویسیم.

## 5. طراحی (Design)
```
Front Controller Boot
 └─ Session->start()
      ├─ ini_set(session.*) × n  (تنظیمات سخت‌گیرانه §3)
      ├─ session_name('PURESESS')
      └─ session_start()  ── خطا → RuntimeException (fail-fast)
 ├─ multi-worker؟ session_set_save_handler(DbSessionHandler(pdo), true)
 ├─ Flash: session->flash('msg', 'ذخیره شد') → در رندر بعدی flash('msg') → حذف
 ├─ Auth: login موفق → session->regenerate() → set('user_id', …)
 └─ Logout: destroy() → پاک‌سازی $_SESSION + کوکی + session_destroy
```
تصمیم‌ها: (۱) `secure` فقط وقتی HTTPS واقعی است تا در sandbox HTTP تست ممکن بماند. (۲) destroy کوکی را با همان پارامترهای شروع حذف می‌کند تا شبه‌coookie باقی نماند. (۳) هندلر DB با `register_shutdown` هرگز دستی write نمی‌کند؛ PHP خودش write/gc را صدا می‌زند.

## 6. پیاده‌سازی (Implementation)
کلاس `Session` کامل در `scaffolds/session.php` (start/regenerate/flash/destroy). هندلر DB سبک:

```php
<?php
declare(strict_types=1);

namespace Pure\Security;

/** ذخیره‌ساز Session در DB برای چند Worker (سند C-23) */
final class DbSessionHandler implements \SessionHandlerInterface
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $table = 'sessions', // whitelist ثابت، نه ورودی
    ) {}

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $st = $this->pdo->prepare("SELECT data FROM {$this->table} WHERE id = ?"); // prepared
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? '' : (string) $row['data'];
    }

    public function write(string $id, string $data): bool
    {
        // upsert با prepared؛ id و data هرگز به SQL concat نمی‌شوند
        $st = $this->pdo->prepare(
            "INSERT INTO {$this->table} (id, data, updated_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = NOW()");
        return $st->execute([$id, $data]);
    }

    public function destroy(string $id): bool
    {
        $st = $this->pdo->prepare("DELETE FROM {$this->table} WHERE id = ?");
        return $st->execute([$id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $st = $this->pdo->prepare("DELETE FROM {$this->table} WHERE updated_at < NOW() - INTERVAL ? SECOND");
        return $st->execute([$max_lifetime]) ? $st->rowCount() : false;
    }
}

// سیم‌کشی در Boot (قبل از Session->start()):
// session_set_save_handler(new DbSessionHandler($pdo), true);
```

مهاجرت جدول (سند C-16): `CREATE TABLE sessions (id VARCHAR(64) PRIMARY KEY, data MEDIUMBLOB NOT NULL, updated_at DATETIME NOT NULL, INDEX(updated_at)) ENGINE=InnoDB`.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Security\Session;
$s = (new Session())->start();
$s->regenerate();                      // ضد Fixation: id جدید
$s->flash("msg", "ذخیره شد");
echo "flash1=", (string) $s->flash("msg"), "\n";   // خواندن = حذف
echo "flash2=", var_export($s->flash("msg"), true), "\n";
echo "strict=", ini_get("session.use_strict_mode"), " httponly=", ini_get("session.cookie_httponly"), "\n";
'
```
خروجی انتظاری: `flash1=ذخیره شد`، سپس `flash2=NULL` (یک‌بارمصرف) و `strict=1 httponly=1`. در وب: کوکی `PURESESS` با `HttpOnly`، `SameSite=Strict` و بدون id در URL باید در DevTools دیده شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- هندلر DB قفل ردیفی ندارد؛ دو request هم‌زمان با یک session ممکن است آخرین write برنده شود — برای اکشن‌های حساس، قفل Mutex (سند P-18) یا محدودسازی موازی لازم است.
- `NOW()` و `INTERVAL ?` مختص MySQL/MariaDB است؛ روی PostgreSQL فرمت تاریخ متفاوت است — dialect را در handler پارامتری کنید.
- در sandbox پردازش MariaDB در هر نشست دوباره استارت می‌شود (datadir ماندگار؛ جدول sessions می‌ماند)؛ کوکی مرورگر بین restartها معتبر می‌ماند اگر id در جدول باشد.
- `cookie_secure` روی HTTP sandbox خاموش می‌شود؛ در تولید با HTTPS اجباری شود (سند S-39).
- Session fixation فقط با `use_strict_mode` + regenerate جفت می‌شود؛ هر دو باید فعال بمانند.
- امنیت: کوچک‌ترین سطح اطلاعاتی که در session می‌آید id کاربر است؛ داده‌ی حساس/پسورد در session ممنوع. توابع ممنوع استفاده نشده‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (strict_mode، httponly، samesite=Strict، use_only_cookies، regenerate، destroy کامل)
- [ ] Flash یک‌بارمصرف و هندلر DB با prepared statements تست شده

## 10. منابع و ارجاعات (References)
- php.net/manual/session.security.ini.php — تنظیمات امنیتی session
- php.net/manual/function.session-regenerate-id.php — ضد Fixation
- php.net/manual/class.sessionhandlerinterface.php — هندلر سفارشی DB
- php.net/manual/function.session-set-save-handler.php — سیم‌کشی هندلر
- `scaffolds/session.php` — پیاده‌سازی کامل `Pure\Security\Session`
- سند S-39 (قواعد Session)، سند C-13/C-12 (اتصال DB هندلر)
