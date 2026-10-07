# P-33 — Scaling Strategy

## 1. هدف (Purpose)
انتخاب راهبرد مقیاس‌پذیری برای اپ PHP خالص: عمودی (سرور بزرگ‌تر) در برابر افقی (سرورهای بیشتر)، طراحی **Stateless** برای امکان افزودن نود، انتقال Session به ذخیره‌ی مشترک، و شناخت محدودیت‌های سخت PHP-FPM (model پردازشی per-request).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و scaffold `pdo-factory.php` برای اتصال DB — اجرا با `bin/php`
- سند C-23 (Session Manager)؛ P-34 (LB Compatibility) برای ادامه‌ی مسیر افقی

## 3. مفهوم (Concept)
- **Vertical**: CPU/RAM/دیسکِ همان سرور را بزرگ می‌کنید — سریع‌ترین راه و بدون تغییر کد، اما سقف فیزیکی و نقطه‌ی تک‌خرابی دارد.
- **Horizontal**: چند نود وب پشت Load Balancer (P-34) — مقیاس تقریباً بی‌سقف، اما فقط وقتی اپ **Stateless** باشد: هیچ state در filesystem محلی نود (session فایل، کش فایل، آپلود محلی) نگه نداشته باشد.
- **Session مشترک**: سه راه اصلی — sticky session (راه‌حل LB، شکننده)، Redis/memcached (سرویس اضافه) و **DB (جدول session با PDO)** — انتخاب Zero-Dependency این مخزن؛ برای MariaDB همان اتصال موجود کافی است.
- **محدودیت‌های PHP-FPM**: هر درخواست یک worker از pool؛ `pm.max_children` سقف هم‌زمانی سخت است. فراتر از آن صف می‌شود (latency بالا) — ظرفیت را با workerهای بیشتر در چند نود بیفزایید نه با queue بلندتر. کارهای سنگین باید به Worker صف بروند (P-35).

## 4. تحلیل گزینه‌ها (Trade-offs)

| محور | Vertical | Horizontal |
|---|---|---|
| هزینه‌ی تغییر | صفر (سخت‌افزار بیشتر) | طراحی Stateless + LB |
| سقف مقیاس | سخت‌افزار یک نود | تعداد نودها |
| Single point of failure | دارد | حذف با چند نود |
| Session | پیش‌فرض فایل محلی OK | باید مشترک شود (DB/Redis) |
| پیچیدگی عملیات | کم | متوسط (استقرار هم‌زمان نسخه‌ها) |
| مناسب برای | شروع، ترافیک متوسط | رشد، HA |

مقایسه با جایگزین‌های Session storage: فایل محلی (نمی‌شود مشترک کرد)، Redis (سرویس اضافه — خارج از Zero-Dependency)، DB (در دسترس، تراکنش‌دار) — جدول کامل در P-34.

## 5. طراحی (Design)
- کلاس `DbSessionHandler` پیاده‌سازی `SessionHandlerInterface` با PDO: خواندن/نوشتن session در جدول `sessions` با `session_id` کلید، `data` و `expires_at`.
- ثبت با `session_set_save_handler($handler, true)` قبل از `session_start()`؛ `gc` رکوردهای منقضی را حذف می‌کند.
- طراحی Stateless: config از env، آپلود به storage مشترک (C-21)، گزارش‌های سنگین به صف (P-35) — نودها قابل جایگزینی‌اند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

/** هندلر Session در DB — پیش‌نیاز طراحی Stateless برای مقیاس افقی */
final class DbSessionHandler implements \SessionHandlerInterface
{
    public function __construct(private readonly \PDO $pdo) {}

    /** جدول لازم: CREATE TABLE sessions (sid VARCHAR(64) PRIMARY KEY, data MEDIUMBLOB, expires_at INT UNSIGNED, KEY(expires_at)) */
    public function open(string $path, string $name): bool { return true; } // اتصال از PDO تزریق‌شده

    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $st = $this->pdo->prepare('SELECT data FROM sessions WHERE sid = ? AND expires_at > ?');
        $st->execute([$id, time()]);
        $row = $st->fetch(\PDO::FETCH_NUM);
        return $row === false ? '' : (string) $row[0]; // یافت نشد = session جدید خالی
    }

    public function write(string $id, string $data): bool
    {
        // TTL پیش‌فرض 24 ساعت — با session.gc_maxlifetime همسو
        $ttl = (int) (ini_get('session.gc_maxlifetime') ?: 86400);
        $st = $this->pdo->prepare(
            'INSERT INTO sessions (sid, data, expires_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE data = VALUES(data), expires_at = VALUES(expires_at)'
        );
        return $st->execute([$id, $data, time() + $ttl]);
    }

    public function destroy(string $id): bool
    {
        return $this->pdo->prepare('DELETE FROM sessions WHERE sid = ?')->execute([$id]);
    }

    /** پاک‌سازی رکوردهای منقضی — احتمال اجرای کم (probability) طبق ini */
    public function gc(int $max_lifetime): int|false
    {
        return $this->pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([time()])
            ? 1 : false;
    }
}
```

## 7. مثال استفاده (Usage)
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/db-session-handler.php';
$cfg = ['host' => '127.0.0.1', 'port' => 3306, 'db' => 'app', 'user' => 'app', 'pass' => '...'];
$pdo = Pure\Db\PDOFactory::fromConfig($cfg); // اتصال مشترک همه‌ی نودها
session_set_save_handler(new Pure\Infra\DbSessionHandler($pdo), true);
session_start();
$_SESSION['user_id'] = 42;              // روی هر نود دیگر هم خواندنی است
echo 'SID: ' . session_id() . "\n";     // خروجی انتظاری: SID: a1b2c3...
```
جدول راهبرد (نسبی — ظرفیت در برابر تعداد نود):
| پیکربندی | هم‌زمانی نسبی (pm.max_children × نودها) | Session | تغییر کد |
|---|---|---|---|
| ۱ نود، pm=20 | 1.00x پایه | فایل محلی | — |
| ۱ نود، pm=40 | ≈ 1.8x (نوسان DB) | فایل محلی | — |
| ۳ نود × pm=20 + LB | ≈ 3x | DB مشترک | handler بالا |
| ۳ نود + Queue Workers | ≈ 3x + توان async | DB مشترک | + P-35 |

## 8. محدودیت‌ها و هشدارها (Limitations)
- Session در DB برای هر درخواست یک read + یک write دارد؛ جدول را index کنید و TTL را کوتاه نگه دارید (P-36 برای خواندن سبک‌تر).
- رقابت دو درخواست هم‌زمان یک session: قفل فایل پیش‌فرض PHP حذف می‌شود؛ در صورت نیاز از `session_write_close()` زودهنگام استفاده کنید.
- `gc` روی جدول بزرگ می‌تواند سنگین شود؛ اجرای دوره‌ای Scheduler (P-35) با probability کم توصیه می‌شود.
- کش فایل‌محور (C-20) هم باید مشترک شود یا به سطح DB/LB منتقل گردد — وگرنه نودها ناسازگار می‌شوند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ state در filesystem نود باقی نمانده (Stateless کامل)

## 10. منابع و ارجاعات (References)
- php.net — session_set_save_handler: https://www.php.net/manual/en/function.session-set-save-handler.php
- php.net — SessionHandlerInterface: https://www.php.net/manual/en/class.sessionhandlerinterface.php
- php.net — FastCGI Process Manager پیکربندی: https://www.php.net/manual/en/install.fpm.configuration.php
