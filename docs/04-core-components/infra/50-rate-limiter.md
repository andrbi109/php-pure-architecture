# C-50 — Rate Limiter

## 1. هدف (Purpose)
محدودسازی نرخ درخواست‌ها بر اساس کلید ترکیبی (IP / User / API Key / مسیر) با سه الگوریتم سبک (Fixed Window، Sliding Window، Token Bucket)، پاسخ 429 با هدرهای `X-RateLimit-*` و `Retry-After`. پیاده‌سازی مرجع: `scaffolds/rate-limiter.php` (کلاس‌های `Pure\Security\RateLimiter` و `FileRateLimiter`).

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/rate-limiter.php` در `src/Pure/Security/` و دایرکتوری `data/ratelimit/` نوشتن‌پذیر؛ نصب در Middleware (سند C-05).
- sandbox: بدون حافظه‌ی مشترک بین Requestها؛ ذخیره‌سازی باید فایلی باشد (بخش Limitations).

## 3. مفهوم (Concept)
- **کلید (Key)**: ترکیب مرتب از هویت درخواست: `RateLimiter::key($ip, $userId ?? 'guest', $route)` — IP از `$_SERVER['REMOTE_ADDR']` (نه X-Forwarded-For مگر با پروکسی معتمد).
- **Fixed Window**: شمارنده‌ی ساده در پنجره‌ی ساعت/دقیقه‌ی تقویمی — ارزان اما مرزی burst دوگانه دارد.
- **Sliding Window**: نگه‌داری timestampهای آخرین نرخ در بازه — دقیق‌تر؛ پیاده‌سازی scaffold همین است (فیلتر `ts > now - window`).
- **Token Bucket**: ظرف ثابت + نرخ پرشدن ثانیه‌ای؛ به burst کوتاه اجازه می‌دهد و میانگین را کنترل می‌کند.
- **هدرها و clear**: `X-RateLimit-Limit/Remaining/Reset` و در پاسخ 429 هدر `Retry-After` با `retryAfter()`؛ پس از Login موفق شمارنده‌ی کلید پاک می‌شود (سند S-42).

## 4. تحلیل گزینه‌ها (Trade-offs)

| الگوریتم | دقت | حافظه/کلید | Burst | پیچیدگی | کاربرد |
|---|---|---|---|---|---|
| Fixed Window | مرزی (دو پنجره‌ی چسبیده = ۲x) | یک عدد | نامطلوب | حداقل | شمارش coarse |
| Sliding Window | خوب | لیست timestamps | کنترل‌شده | متوسط | انتخاب پیش‌فرض |
| Token Bucket | خوب | دو عدد (tokens, last) | مجاز کوتاه | متوسط | API عمومی |
| Redis/sliding خارجی | عالی | سرور مشترک | عالی | وابستگی | رد (ADR-0001) |

مقایسه با جایگزین: middlewareهای آماده (مثل throttle فریم‌ورک‌ها) هم‌خانواده‌اند اما وابسته‌اند؛ در FPM چون حافظه‌ی مشترک پروسه‌ای صفر می‌شود، آرایه‌ی in-memory فقط برای تستِ یک پروسه معتبر است و ماندگاری واقعی با `FileRateLimiter` (فایل + flock) میسر است.

## 5. طراحی (Design)
```
Middleware/C-05
  ├─ key = RateLimiter::key(IP, user, route)
  ├─ tooManyAttempts(key)?
  │     ├─ خیر → ادامه‌ی pipeline + هدرهای X-RateLimit-*
  │     └─ بله → Response 429 + Retry-After + همین هدرها
  ├─ Store: MemoryStore(آرایه، تست/CLI) | FileStore(flock + JSON، production سبک)
  └─ پس از Login موفق → clear(key) | FileStore: data/ratelimit/<sha1(key)>.json با LOCK_EX
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Security;

final class RateLimiter
{
    /** @var array<string, array<int>> key => timestamps (فقط حافظه‌ی همین پروسه) */
    private array $hits = [];

    public function __construct(
        private readonly int $maxAttempts,
        private readonly int $windowSeconds,
    ) {}

    /** کلید ترکیبی: ip|user|api_key|route */
    public static function key(string ...$parts): string
    {
        return implode('|', array_map('strval', $parts));
    }

    /** ثبت تلاش و تصمیم: true یعنی سقف پر شده (429) */
    public function tooManyAttempts(string $key): bool
    {
        $now = time();
        // پنجره‌ی لغزان: فقط تلاش‌های داخل window باقی می‌مانند
        $hits = array_values(array_filter(
            $this->hits[$key] ?? [],
            static fn (int $ts): bool => $ts > $now - $this->windowSeconds
        ));
        $hits[] = $now;
        $this->hits[$key] = $hits;
        return count($hits) > $this->maxAttempts;
    }

    /** Token Bucket سبک: ظرف + نرخ پرشدن؛ true یعنی توکن موجود و کسر شد */
    public function consumeToken(string $key, int $capacity, float $refillPerSecond): bool
    {
        $state = $this->hits['_bucket_' . $key] ?? [];
        $tokens = is_array($state) && isset($state['t']) ? (float) $state['t'] : (float) $capacity;
        $tokens = min((float) $capacity, $tokens + (time() - ($state['at'] ?? time())) * $refillPerSecond);
        if ($tokens < 1.0) { $this->hits['_bucket_' . $key] = ['t' => $tokens, 'at' => time()]; return false; }
        $this->hits['_bucket_' . $key] = ['t' => $tokens - 1.0, 'at' => time()];
        return true;
    }

    /** تلاش‌های باقیمانده در پنجره */
    public function remaining(string $key): int
    {
        $now = time();
        $used = count(array_filter($this->hits[$key] ?? [],
            static fn (int $ts): bool => $ts > $now - $this->windowSeconds));
        return max(0, $this->maxAttempts - $used);
    }

    /** ثانیه تا آزاد شدن پنجره (برای Retry-After) */
    public function retryAfter(string $key): int
    {
        $ts = $this->hits[$key] ?? [];
        if ($ts === []) { return 0; }
        return max(1, (min($ts) + $this->windowSeconds) - time());
    }

    /** پاک‌سازی پس از موفقیت (مثلاً Login موفق) */
    public function clear(string $key): void { unset($this->hits[$key]); }

    /** هدرهای X-RateLimit-* برای Response */
    public function headers(string $key): array
    {
        return [
            'X-RateLimit-Limit' => (string) $this->maxAttempts,
            'X-RateLimit-Remaining' => (string) $this->remaining($key),
            'X-RateLimit-Reset' => (string) (time() + $this->windowSeconds),
        ];
    }
}
```
برای ماندگاری بین پروسه‌ها همان `FileRateLimiter` scaffold استفاده می‌شود: کلید با `sha1` به فایل JSON نگاشت و نوشتن با `flock(LOCK_EX)` انجام می‌شود تا دو Request هم‌زمان شمارنده را خراب نکنند (سند C-51).

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r '
require "scaffolds/rate-limiter.php";
$lim = new Pure\Security\RateLimiter(maxAttempts: 3, windowSeconds: 60);
$key = Pure\Security\RateLimiter::key("198.51.100.7", "guest", "/api/login");
for ($i = 0; $i < 4; $i++) { var_dump($lim->tooManyAttempts($key)); }
print_r($lim->headers($key));
echo "Retry-After: ", $lim->retryAfter($key), PHP_EOL;'
bool(false)
bool(false)
bool(false)
bool(true)
Array ( [X-RateLimit-Limit] => 3 [X-RateLimit-Remaining] => 0 [X-RateLimit-Reset] => 1714560123 )
Retry-After: 60
```
در HTTP: تلاش چهارم باید `http_response_code(429)` با هدرهای بالا برگردد و بدنه‌ی عمومی «تلاش بیش از حد» داشته باشد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- حافظه‌ی مشترک بین Requestها در PHP خالص وجود ندارد: آرایه‌ی `RateLimiter` فقط در همان پروسه/نشست `bin/php` معتبر است و APCu در CLI هم محدود به پروسه است — Production سبک باید `FileRateLimiter` را نصب کند.
- FileStore روی traffic سنگین کند است (flock per request) و پاک‌سازی خودکار ندارد؛ تسک Cleanup در Scheduler (سند C-49) اضافه کنید. پاسخ 429 خودکار صادر نمی‌شود؛ تصمیم در Middleware (سند C-05) است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] حالت 429 با هدرهای X-RateLimit-* و Retry-After قابل برگرداندن است و کلید از IP واقعی (نه هدر قابل جعل) ساخته می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.array-filter.php
- https://www.php.net/manual/en/function.flock.php
- https://www.php.net/manual/en/function.hash.php
- https://www.php.net/manual/en/reserved.variables.server.php
