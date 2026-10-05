# C-09 — CORS Handler

## 1. هدف (Purpose)
مدیریت سیاست CORS برای APIهای مرورگر-محور: پاسخ درست به Preflight (OPTIONS)، کنترل مجازهای Origin/Method/Header، پشتیبانی اختیاری Credentials و اعمال Origin whitelist با هشدار صریح درباره‌ی ترکیب خطرناک `*` با credentials.

## 2. پیش‌نیازها (Prerequisites)
- سند C-05 (Middleware Pipeline) — CorsMiddleware در زنجیره، ترجیحاً خارج‌ترین لایه.
- سند C-03 (Response Object) — افزودن هدرها با `withHeader`.
- scaffold: `scaffolds/pipeline.php`، `scaffolds/response.php`، `scaffolds/config.php` (لیست دامنه‌های مجاز).
- مفاهیم Fetch Standard §CORS — پیاده‌سازی کاملاً خالص است.

## 3. مفهوم (Concept)
مرورگر پیش از هر درخواست «پیچیده» (متد غیرساده یا هدر سفارشی مثل `Authorization`)، یک Preflight `OPTIONS` می‌فرستد. سرور باید با هدرهای `Access-Control-Allow-Origin`، `-Allow-Methods`، `-Allow-Headers` و در صورت نیاز `-Allow-Credentials` پاسخ دهد؛ سپس درخواست واقعی ارسال می‌شود و پاسخ آن نیز باید هدرهای allow را داشته باشد. اصل امنیتی: **Origin whitelist صریح** — هر Origin ورودی فقط وقتی بازتاب می‌شود که دقیقاً با یک عضو whitelist برابر باشد؛ بازتاب کورکورانه‌ی `Origin` به `Allow-Origin` عملاً سیاست same-origin را باطل می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی Origin | امنیت | انعطاف | جمع‌بندی |
|---|---|---|---|
| whitelist صریح + بازتاب شرطی | بالا | فقط دامنه‌های ثبت‌شده | انتخاب پروژه |
| `Access-Control-Allow-Origin: *` | بدون credentials امن؛ data-only | حداکثر | فقط API عمومی read-only |
| بازتاب کامل Origin هر ورودی | بحرانی — CSRF/spoof | بالا | ممنوع |
| wildcard زیردامنه با regex `*.example.com` | متوسط | متوسط | فقط با اعتبارسنجی دقیق الگو |

مقایسه با جایگزین: الگوی «بازتاب شرطی» (echo فقط عضو whitelist) تجربه‌ی developer چنددامنه‌ای را بدون ریسک wildcard فراهم می‌کند؛ `*` با `Allow-Credentials: true` توسط مرورگرها نافذ نیست اما چون در تنظیمات آینده خطرناک می‌شود، در scaffold با استثنا ممنوع شده است.

## 5. طراحی (Design)

```text
OPTIONS + Origin + Access-Control-Request-Method
  → CorsMiddleware:
      1) origin ∈ whitelist?  (hash_equals — دقیق، case-insensitive)
         خیر → پاسخ بدون هدرهای CORS (مرورگر رد می‌کند)؛ 403 برای شفافیت
      2) بله → هدرهای preflight:
         Allow-Origin: <همان origin مجاز>
         Allow-Methods: GET, POST, PUT, PATCH, DELETE
         Allow-Headers: Content-Type, Authorization, X-Requested-With
         Allow-Credentials: true (فقط اگر پیکربندی شد)
         Max-Age: 600
      → 204 No Content (بدون بدنه)
درون‌خاستگاهی‌ها (بدون Origin) مستقیم به $next می‌روند.
```

تصمیمات:
- Preflight پاسخ `204` دارد؛ سبک و بدون بدنه.
- Credentials فقط برای originهای صریح فعال می‌شود؛ ترکیب `*` + credentials با `LogicException` رد می‌شود.
- `Vary: Origin` همیشه فرستاده می‌شود تا کش میانی per-origin پاسخ جدا کند.
- cookieهای امنیتی (Secure/HttpOnly/SameSite از سند C-03) همراه CORS با credentials لازم است.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Http;
/** Middleware CORS با Origin whitelist (سند C-09) */
final class CorsMiddleware
{
    public function __construct(
        /** @var string[] originهای مجاز کامل مثل https://app.example.ir */
        private readonly array $allowOrigins = [],
        /** @var string[] */ private readonly array $allowMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
        /** @var string[] */ private readonly array $allowHeaders = ['Content-Type', 'Authorization', 'X-Requested-With'],
        private readonly bool $allowCredentials = false,
        private readonly int $preflightMaxAge = 600,
    ) {
        // هشدار امنیتی: ترکیب wildcard با credentials هرگز مجاز نیست
        if ($this->allowCredentials && in_array('*', $this->allowOrigins, true)) {
            throw new \LogicException('CORS: wildcard origin cannot be used with credentials');
        }
    }
    public function handle(Request $req, callable $next): Response
    {
        $origin = $req->header('Origin');
        $isPreflight = $req->method === 'OPTIONS' && $req->header('Access-Control-Request-Method') !== '';
        // درون‌خاستگاهی/ابزار بدون Origin: بدون دخالت ادامه بده
        if ($origin === '' && !$isPreflight) { return $next($req); }
        // بررسی دقیق whitelist: hash_equals برای مقایسه‌ی زمان‌ثابت
        $allowed = false;
        foreach ($this->allowOrigins as $candidate) {
            if (hash_equals(strtolower($candidate), strtolower($origin))) { $allowed = true; break; }
        }
        if (!$allowed) {
            // بدون هدرهای allow، مرورگر درخواست را رد می‌کند؛ 403 برای شفافیت دیباگ
            return Response::json(['error' => 'cors_origin_not_allowed'], 403)
                ->withHeader('Vary', 'Origin');
        }
        // هدرهای مشترک درخواست واقعی و preflight
        $headers = [
            'Access-Control-Allow-Origin' => $origin, // بازتاب فقط عضو مجاز whitelist
            'Vary' => 'Origin',                        // کش per-origin
            'Access-Control-Allow-Methods' => implode(', ', $this->allowMethods),
            'Access-Control-Allow-Headers' => implode(', ', $this->allowHeaders),
        ];
        if ($this->allowCredentials) { $headers['Access-Control-Allow-Credentials'] = 'true'; }
        if ($isPreflight) {
            $headers['Access-Control-Max-Age'] = (string) $this->preflightMaxAge;
            $res = (new Response(204))->withHeader('Vary', 'Origin')
                ->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Access-Control-Allow-Methods', $headers['Access-Control-Allow-Methods'])
                ->withHeader('Access-Control-Allow-Headers', $headers['Access-Control-Allow-Headers'])
                ->withHeader('Access-Control-Max-Age', $headers['Access-Control-Max-Age']);
            if ($this->allowCredentials) { $res = $res->withHeader('Access-Control-Allow-Credentials', 'true'); }
            return $res;
        }
        return $next($req)->withHeader('Access-Control-Allow-Origin', $origin)
                          ->withHeader('Vary', 'Origin');
    }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php -S 127.0.0.1:8000 -t public
# ۱) preflight مجاز
curl -si -X OPTIONS http://127.0.0.1:8000/api/items \
  -H "Origin: https://app.example.ir" -H "Access-Control-Request-Method: POST" | head -n 6
# ۲) origin غیرمجاز
curl -si -X OPTIONS http://127.0.0.1:8000/api/items \
  -H "Origin: https://evil.example" -H "Access-Control-Request-Method: POST" | head -n 3
# ۳) درخواست واقعی از origin مجاز
curl -si http://127.0.0.1:8000/api/items -H "Origin: https://app.example.ir" | head -n 5
```

خروجی انتظاری:
```text
HTTP/1.1 204 No Content
Access-Control-Allow-Origin: https://app.example.ir
Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE
...
HTTP/1.1 403 Forbidden
HTTP/1.1 200 OK
Access-Control-Allow-Origin: https://app.example.ir
Vary: Origin
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- **هشدار امنیتی**: هرگز `Access-Control-Allow-Origin: *` را با `Allow-Credentials: true` ترکیب نکنید؛ scaffold این حالت را با استثنا می‌بندد.
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ whitelist را از config بخوانید و به‌صورت dynamic تغییر ندهید.
- CORS جایگزین CSRF protection نیست؛ برای فرم‌ها همچنان `scaffolds/csrf.php` با token تصادفی از `random_bytes` لازم است.
- `php -S` تک‌نخی است؛ preflightها در دمو سریع‌اند، اما در استقرار واقعی با nginx، `Max-Age` را بزرگ‌تر تنظیم کنید تا تعداد preflight کاهش یابد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] بازتاب Origin فقط برای اعضای دقیق whitelist و بدون `*` با credentials

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.header.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.in-array.php
