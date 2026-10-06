# C-54 — Health Check

## 1. هدف (Purpose)
یک endpoint سبک برای لودبالانسر/مانیتورینگ که سلامت وابستگی‌های حیاتی را بررسی می‌کند: DB، Cache، Disk، Session — خروجی JSON استاندارد با کد 200 (healthy) یا 503 (degraded). پیاده‌سازی مرجع: `scaffolds/health-check.php` (کلاس `Pure\Infra\HealthCheck`) و تصمیم استقرار: سند D-18.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/health-check.php` در `src/Pure/Infra/` و ثبت route `/health` در Router (سند C-04) بدون Middleware احراز هویت.
- اتصال DB از Factory (سند C-12) و Cache (سند C-20) به‌عنوان checkهای تزریقی.
- آشنایی با `disk_free_space` و `http_response_code(503)` معنای «آماده به خدمت نیست».
- sandbox: تست با `bin/php` (خروجی CLI) و curl محلی؛ پردازه‌ی وب با scripts/web-start.sh.

## 3. مفهوم (Concept)
- **Check**: هر وابستگی یک callable است که `['ok' => bool, 'detail' => string]` برمی‌گرداند؛ HealthCheck هر check را با try/catch ایزوله می‌کند — استثنا یعنی همان check خراب است نه کل endpoint.
- **Liveness vs Readiness**: liveness فقط «پروسه زنده است» (بدون check سنگین)؛ readiness وابستگی‌ها را صدا می‌زند. ما یک endpoint با دو profile ارائه می‌کنیم: `?deep=1` برای readiness، حالت پیش‌فرض سبک برای liveness.
- **جزئیات امن**: `detail` هرگز اتصال‌های DB/مسیرهای حساس/مقادیر Secret را نشان نمی‌دهد؛ خطا با پیام عمومی «connect failed» کافی است (S-43).
- **کد وضعیت**: همه‌ی checkهای ok → 200؛ حتی یک خرابی → 503 تا لودبالانسر نود را از چرخش خارج کند.
- **سرعت**: checkها باید سریع باشند (timeout کوتاه)؛ برای DB فقط `SELECT 1` — endpoint سلامت خودش نباید منبع فشار شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| JSON ساده + کد وضعیت | پارس آسان برای هر balancer | بدون UI | انتخاب |
| HTML داشبورد سلامت | خوانا برای انسان | پارس سخت؛ ریسک XSS | رد |
| TCP port check بیرونی | بدون کد | فقط up/down؛ وابستگی‌ها کور | مکمل بیرونی |
| Endpoint سنگین با متریک کامل | observability بالا | خودش DDoS-able است | رد؛ Prometheus جدا |

مقایسه با جایگزین: کتابخانه‌های health-check فریم‌ورکی هم‌خانواده‌اند اما برای سه check ساده، کلاس ۷۰ خطی scaffold شفاف‌تر و بدون وابستگی است (ADR-0001).

## 5. طراحی (Design)
```
GET /health            → liveness سبک: static ok (بدون I/O)
GET /health?deep=1     → readiness: اجرای همه‌ی checkها
HealthCheck
 ├─ addCheck('db',    fn)  → SELECT 1 با timeout کوتاه
 ├─ addCheck('cache', fn)  → set/get/delete یک کلید اشرافی health:*  (سند C-20)
 ├─ addCheck('disk',  fn)  → disk_free_space(storage) > حداقل
 ├─ addCheck('session', fn)→ is_dir(save_path) و writable
 ├─ run() → {status: healthy|degraded, checks:{name:{ok,detail}}, ts}
 ├─ toJson() (CLI/لاگ)  └─ httpSend() → 200|503 + application/json
قاعده: نام checkها ثابت‌اند؛ حذف/افزودن check تغییر قرارداد مانیتورینگ است.
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Http\Controller;

use PDO;
use Pure\Infra\HealthCheck;

final class HealthCheckController
{
    /** @param ?PDO $pdo بدون DB می‌تواند null باشد | storageDir و sessionSavePath برای checkهای disk/session */
    public function __construct(private readonly ?PDO $pdo, private readonly \Pure\Infra\FileCache $cache,
        private readonly string $storageDir, private readonly string $sessionSavePath) {}

    /** endpoint اصلی — route: /health */
    public function handle(bool $deep = false): void
    {
        $h = new HealthCheck();
        if ($deep) { // readiness: فقط در حالت deep I/O انجام می‌شود
            $h->addCheck('db', fn (): array => $this->checkDb());
            $h->addCheck('cache', fn (): array => $this->checkCache());
            $h->addCheck('session', fn (): array => $this->checkSession());
        }
        $h->addCheck('disk', fn (): array => $this->checkDisk());
        $h->httpSend();
    }

    /** DB: کمترین کوئری ممکن — SELECT 1؛ خطا با پیام عمومی و بدون جزئیات حساس */
    private function checkDb(): array
    {
        if ($this->pdo === null) { return ['ok' => true, 'detail' => 'db disabled']; }
        try {
            $this->pdo->query('SELECT 1');
            return ['ok' => true, 'detail' => 'connected'];
        } catch (\Throwable) { return ['ok' => false, 'detail' => 'connect failed']; }
    }

    /** Cache: نوشتن/خواندن/حذف کلید اشرافی با TTL کوتاه */
    private function checkCache(): array
    {
        $key = 'health:' . bin2hex(random_bytes(4)); // کلید یکتا تا دو check هم‌زمان تداخل نکنند
        $this->cache->set($key, '1', 10);
        $ok = $this->cache->get($key, '') === '1';
        $this->cache->delete($key); return ['ok' => $ok, 'detail' => $ok ? 'read-write ok' : 'read-back failed'];
    }

    /** Disk: حداقل ۱۰۰ مگابایت فضای آزاد در storage */
    private function checkDisk(): array
    {
        $free = @disk_free_space($this->storageDir);
        if ($free === false) { return ['ok' => false, 'detail' => 'stat failed']; }
        $ok = $free > 100 * 1024 * 1024;
        return ['ok' => $ok, 'detail' => $ok ? 'enough space' : 'low disk'];
    }

    /** Session: مسیر ذخیره موجود و نوشتن‌پذیر */
    private function checkSession(): array
    {
        $ok = is_dir($this->sessionSavePath) && is_writable($this->sessionSavePath);
        return ['ok' => $ok, 'detail' => $ok ? 'writable' : 'not writable'];
    }
}

// --- ثبت route در Front Controller (سند C-04) ---
// $router->get('/health', fn ($req) => (new HealthCheckController($pdo, $cache, __DIR__ . '/../../storage', ini_get('session.save_path') ?: sys_get_temp_dir()))
//     ->handle(deep: $req->queryStr('deep') === '1'));
```
کلاس `Pure\Infra\HealthCheck` خودش (scaffold) نتایج را جمع می‌کند: هر check ایزوله با try/catch، `status` بر اساس AND همه، و در `httpSend()` کد 200/503 با `Content-Type: application/json`.

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r 'require "scaffolds/health-check.php";
$h = new Pure\Infra\HealthCheck();
$h->addCheck("db", fn (): array => ["ok" => true, "detail" => "connected"]);
$h->addCheck("disk", fn (): array => ["ok" => disk_free_space(".") > 1e9]);
echo $h->toJson(), PHP_EOL;'
{
    "status": "healthy",
    "checks": {
        "db": { "ok": true, "detail": "connected" }
    },
    "ts": "2024-05-01T11:30:00+00:00"
}
# HTTP واقعی (پس از web-start.sh):
$ curl -s -o /dev/null -w "%{http_code}\n" "http://127.0.0.1:8080/health"
200
$ curl -s -w "\n%{http_code}\n" "http://127.0.0.1:8080/health?deep=1"
{"status":"degraded","checks":{"db":{"ok":false,"detail":"connect failed"},...},"ts":"..."}
503
```
کد 503 = حداقل یک check خراب؛ لودبالانسر باید نود را از rotation خارج کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox پردازه‌های وب/workerها ephemeral هستند؛ health-check فقط وضعیت همان لحظه‌ی درخواست را می‌دهد و تاریخچه ندارد — تاریخچه را مانیتورینگ بیرونی نگه می‌دارد.
- بدون حافظه‌ی مشترک بین Requestها: هر فراخوانی deep همه‌ی checkها را دوباره اجرا می‌کند؛ rate-limit سبک روی این endpoint (سند C-50) پیشنهاد می‌شود.
- checkهای deep روی DB سنگین نشوید؛ اگر بررسی صف/worker لازم شد فقط طول پوشه‌ی pending را بشمارید (سند C-48).
- خروجی را در لاگ عمومی سرریز نکنید؛ `detail` عمداً کم‌گوی است و Secret هرگز در آن نیست (S-43).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] استثنای هر check فقط همان check را degraded می‌کند و جزئیات حساس (DSN/Secret) در خروجی نیست

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.disk-free-space.php
- https://www.php.net/manual/en/function.http-response-code.php
- https://www.php.net/manual/en/function.is-writable.php
- https://www.php.net/manual/en/function.random-bytes.php
