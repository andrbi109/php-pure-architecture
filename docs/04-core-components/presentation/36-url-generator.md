# C-36 — URL Generator

## 1. هدف (Purpose)
تولید URL از نام مسیر (reverse routing) بر پایه‌ی `Router::url()` به‌جای هاردکدکردن آدرس‌ها، مدیریت پارامترهای مسیر و Query String، و انتخاب آگاهانه بین URL مطلق و نسبی. Scaffold مرجع: «scaffolds/router.php» (کلاس `Pure\Http\Router`).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);`
- scaffold «scaffolds/router.php» — متد `url(string $name, array $params = [], array $query = [])`
- سند C-04 (Router) و ثبت نام برای مسیرها هنگام تعریف (`->get('/user/{id}', …, name: 'user.show')`)

## 3. مفهوم (Concept)
- **Reverse routing**: مسیرها با نام تعریف می‌شوند و URL از نام تولید می‌شود؛ تغییر الگوی مسیر، همه‌ی لینک‌های برنامه را به‌روز می‌کند بدون جست‌وجوی دستی.
- **پارامتر مسیر**: مقدار `{id}` در الگو از آرایه‌ی پارامترها جایگزین می‌شود.
- **Query String**: پارامترهای اضافی به‌صورت query، با `http_build_query` و escape امن، اضافه می‌شوند.
- **نسبی** (`/user/5`): برای redirect و لینک داخلی؛ **مطلق** (`https://host/user/5`): برای ایمیل، RSS و API خارجی.
- هشدار امنیتی: host هرگز از هدر `HTTP_HOST` کاربر به‌تنهایی ساخته نمی‌شود (ریسک Cache Poisoning)؛ از پیکربندی یا `SERVER_NAME` استفاده کنید.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | UrlGenerator روی Router::url | هاردکد URL در قالب‌ها | نام‌گذاری مسیر بدون generator |
|---|---|---|---|
| تغییر الگوی مسیر | یک‌جا و بی‌دردسر | جست‌وجو در همه‌ی فایل‌ها | بی‌اثر |
| Query String امن | متمرکز با http_build_query | رشته‌سازی دستی مستعد XSS | دستی |
| خطر لینک شکسته | بسیار کم | زیاد | متوسط |
| پیچیدگی پیاده‌سازی | لایه‌ی نازک (~۵۰ خط) | صفر | متوسط |

جایگزین، نوشتن `href="/user/5"` در قالب‌هاست؛ سریع اما با هر تغییر مسیر شکننده می‌شود و حفظ فیلترها در لینک‌های صفحه‌بندی به کابلی تبدیل می‌شود.

## 5. طراحی (Design)
- کلاس `final` با دو وابستگی تزریقی: `Router` و `basePath` (استقرار زیرپوشه‌ای مثل `/app`).
- `to()` نام مسیر + پارامتر + query را به URL نسبی تبدیل می‌کند.
- `absolute()` فقط برای خروجی خارج از صفحه (ایمیل/RSS) است و host را از پیکربندی می‌گیرد.
- `withQuery()` پارامترهای فعلی را حفظ و فقط کلیدهای داده‌شده را جایگزین می‌کند — پایه‌ی لینک‌های فیلتر/صفحه‌بندی.
- هیچ تابع ممنوعی در کار نیست؛ خروجی پیش از چاپ در قالب با `htmlspecialchars(ENT_QUOTES,'UTF-8')` escape می‌شود.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Http/UrlGenerator.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Http;

use RuntimeException;

/** تولید URL از نام مسیر — لایه‌ی نازک روی Router::url (reverse routing) */
final class UrlGenerator
{
    public function __construct(
        private readonly Router $router,        // scaffold «scaffolds/router.php»
        private readonly string $basePath = '', // مثلا '/app' در استقرار زیرپوشه‌ای
    ) {}

    /** URL نسبی از نام route؛ پارامترهای {placeholder} جایگزین می‌شوند */
    public function to(string $name, array $params = [], array $query = []): string
    {
        $url = $this->router->url($name, $params, $query);
        if ($url === '') {
            throw new RuntimeException('مسیر بدون نام یا یافت‌نشده: ' . $name);
        }
        return $this->basePath . $url;
    }

    /** URL مطلق — فقط برای ایمیل، RSS و API خارجی */
    public function absolute(string $name, array $params = [], array $query = []): string
    {
        return rtrim($this->publicBase(), '/') . $this->to($name, $params, $query);
    }

    /** حفظ Query String فعلی و به‌روزرسانی کلیدهای داده‌شده */
    public function withQuery(string $path, array $merge): string
    {
        $parts = parse_url($path); // مسیر داخلی از Router، نه ورودی خام کاربر
        parse_str($parts['query'] ?? '', $current);
        $qs = http_build_query(array_merge($current, $merge));
        return ($parts['path'] ?? '/') . ($qs !== '' ? '?' . $qs : '');
    }

    /** URL صفحه‌ی بعد در الگوی صفحه‌بندی (C-35) با حفظ فیلترها */
    public function next(string $path, int $currentPage): string
    {
        return $this->withQuery($path, ['page' => $currentPage + 1]);
    }

    /** پایه‌ی مطلق از پیکربندی/SERVER_NAME — هرگز از HTTP_HOST کاربر */
    private function publicBase(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['SERVER_NAME'] ?? 'localhost');
        return $scheme . '://' . $host . ($this->basePath !== '' ? '/' . trim($this->basePath, '/') : '');
    }
}
```

### جدول تصمیم: مطلق یا نسبی؟
| موقعیت | انتخاب | دلیل |
|---|---|---|
| redirect داخلی پس از POST | نسبی | مستقل از host و پشت پروکسی هم درست است |
| لینک در ایمیل یا RSS | مطلق | کلاینت خارجی، context ندارد |
| لینک داخلی صفحه | نسبی | سبک‌تر و ساده‌تر |
| URL در پاسخ API (HATEOAS) | مطلق | مصرف‌کننده ممکن است دامنه را نشناسد |
| asset استاتیک | نسبی یا CDN مطلق | کش CDN و نسخه‌بندی (C-37) |

## 7. مثال استفاده (Usage)
```php
$router = new Pure\Http\Router();
$router->get('/users/{id}', 'UserController@show', 'user.show');
$urls = new Pure\Http\UrlGenerator($router);

echo $urls->to('user.show', ['id' => 5]);                    // /users/5
echo $urls->to('user.show', ['id' => 5], ['tab' => 'logs']); // /users/5?tab=logs
echo $urls->withQuery('/users?status=active&page=2', ['page' => 3]); // /users?status=active&page=3
echo htmlspecialchars($urls->absolute('user.show', ['id' => 5]), ENT_QUOTES, 'UTF-8');
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
$r = new Pure\Http\Router(); $r->get("/users/{id}", "h", "user.show");
$u = new Pure\Http\UrlGenerator($r);
echo $u->to("user.show", ["id" => 5], ["tab" => "logs"]);'
/users/5?tab=logs
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- اگر مسیر نام نداشته باشد یا نام تکراری ثبت شود، `Router::url` خالی/استثنا برمی‌گرداند؛ هنگام تعریف، نام یکتا بدهید.
- `parse_url` روی URL کاملِ خارجی استفاده نشود؛ این کلاس فقط مسیرهای داخلی می‌گیرد.
- URL مطلق پشت پروکسی/CDN ممکن است به scheme اشتباه بیفتد؛ `X-Forwarded-Proto` را فقط از پروکسی معتمد بخوانید.
- host از ورودی کاربر (`Host`, `X-Forwarded-Host`) هرگز ساخته نمی‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون اتکا به HTTP_HOST + escape در هنگام چاپ)
- [ ] همه‌ی مسیرهای برنامه نام یکتا دارند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.parse-url.php
- https://www.php.net/manual/en/function.http-build-query.php
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/reserved.variables.server.php
