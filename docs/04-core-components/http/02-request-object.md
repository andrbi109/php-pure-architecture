# C-02 — Request Object

## 1. هدف (Purpose)
ساخت یک شیء Request امن، Immutable و تایپ‌دار از سوپرگلوبال‌های PHP (`$_GET`، `$_POST`، `$_SERVER`، `$_COOKIE`، `$_FILES` و `php://input`) به‌گونه‌ای که باقی کد برنامه هرگز مستقیماً به سوپرگلوبال‌ها دسترسی نداشته باشد و هر مقدار ورودی با امضای تایپ‌دار خوانده شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `declare(strict_types=1)` و readonly properties؛ سند C-01 برای جایگاه Request در چرخه.
- scaffold: `scaffolds/request.php` (کلاس کامل `Pure\Http\Request`) و ساخت دستی با `Request::create()` برای تست بدون وب‌سرور.

## 3. مفهوم (Concept)
سوپرگلوبال‌ها آرایه‌های mutable سراسری با مقادیر `string|array` بی‌قاعده‌اند؛ خواندن مستقیم آن‌ها کد شکننده و ناامن می‌سازد. شیء Request این دنیای خام را یک‌بار در ابتدای چرخه به Value Object قابل‌اعتماد تبدیل می‌کند:
- **Immutability**: همه‌ی فیلدها `public readonly` و سازنده‌ی private است؛ ساخت فقط از دو کارخانه (`fromGlobals` و `create`) ممکن است.
- **دسترسی تایپ‌دار + پارس**: متدهایی مثل `queryInt()` با cast قطعی، هدرها با نام Canonical-Case و بدنه‌ی JSON فقط در صورت نیاز پارس می‌شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| کلاس Request اختصاصی (scaffold) | سبک، Immutable، بدون وابستگی | فاقد قابلیت‌های PSR-7 مثل stream | انتخاب پروژه |
| پیاده‌سازی PSR-7 کامل | استاندارد، سازگار با ecosystem | حجم کد بالا، زنجیره‌ی decoratorها | رد (zero-dependency) |
| استفاده‌ی مستقیم از سوپرگلوبال‌ها | بدون کد اضافه | غیرتست‌پذیر، نشت امنیتی، تکرار | رد مطلق |

مقایسه با جایگزین: PSR-7 برای کتابخانه‌های عمومی عالی است، اما در پروژه‌ی خالص، داربست ~۱۳۰ خطی همان ۸۰٪ نیازها را با قابل‌فهمی بیشتر فراهم می‌کند؛ در صورت نیاز به PSR-15، همین کلاس نقطه‌ی مهاجرت است.

## 5. طراحی (Design)

```text
fromGlobals() ──نقشه‌برداری──> Request(readonly)
  $_SERVER[REQUEST_METHOD]       → method (upper)
  $_SERVER[REQUEST_URI]          → path (rawurldecode فقط روی مسیر)
  $_GET/$_POST/$_FILES/$_COOKIE  → query/post/files/cookies (کپی)
  HTTP_* + CONTENT_* + php://input → headers (Canonical-Case) + body خام
  REMOTE_ADDR / HTTPS            → ip / https (بدون اعتماد کور به X-Forwarded-For)
create(method,path,opts)        → همان Request، برای تست و CLI
```

تصمیمات: سازنده‌ی `private` + `readonly` یعنی تغییر سوپرگلوبال‌ها در میانه‌ی درخواست بی‌اثر است؛ decode فقط روی `path` انجام می‌شود نه `query` تا شلوغی `%` بین دو context قاطی نشود.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Http;
final class Request
{
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $queryString,
        /** @var array<string,mixed> */ public readonly array $query,
        /** @var array<string,mixed> */ public readonly array $post,
        /** @var array<string,array<string,mixed>> */ public readonly array $files,
        /** @var array<string,string> */ public readonly array $cookies,
        /** @var array<string,string> */ public readonly array $headers,
        public readonly string $body,
        public readonly string $ip,
        public readonly bool $https,
    ) {}
    /** نام هدر به Canonical-Case */
    private static function canon(string $name): string
    { return str_replace(' ', '-', ucwords(strtolower(str_replace(['-', '_'], ' ', $name)))); }
    /** ساخت از سوپرگلوبال‌ها — تنها نقطه‌ی اتصال به دنیای PHP-Web */
    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) { $headers[self::canon(substr($k, 5))] = (string) $v; }
        }
        foreach (['CONTENT_TYPE' => 'Content-Type', 'CONTENT_LENGTH' => 'Content-Length'] as $k => $n) {
            if (isset($_SERVER[$k])) { $headers[$n] = (string) $_SERVER[$k]; }
        }
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'),
            $_SERVER['QUERY_STRING'] ?? '',
            $_GET, $_POST, $_FILES, $_COOKIE, $headers,
            (string) file_get_contents('php://input'),
            $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', // بدون اعتماد کور به X-Forwarded-For
            (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
        );
    }
    /** ساخت آزمایشی — تست بدون وب‌سرور */
    public static function create(string $method, string $path, array $options = []): self
    {
        return new self(
            strtoupper($method), $path,
            $options['query_string'] ?? '', $options['query'] ?? [], $options['post'] ?? [],
            $options['files'] ?? [], $options['cookies'] ?? [], $options['headers'] ?? [],
            $options['body'] ?? '', $options['ip'] ?? '127.0.0.1', $options['https'] ?? false,
        );
    }
    /** خوانش تایپ‌دار query با cast قطعی و پیش‌فرض */
    public function queryInt(string $key, int $default = 0): int
    { $v = $this->query[$key] ?? null; return is_numeric($v) ? (int) $v : $default; }
    /** هدر با مقایسه‌ی case-insensitive روی نام normalized */
    public function header(string $name, string $default = ''): string
    { return $this->headers[self::canon($name)] ?? $default; }
    /** Content-Type اصلی (بدون پارامتر charset) */
    public function contentType(): string
    { return trim(explode(';', $this->header('Content-Type'), 2)[0]); }
    /** پارس بدنه‌ی JSON؛ در خطا null */
    public function json(): ?array
    {
        if ($this->body === '' || !str_contains($this->contentType(), 'json')) { return null; }
        try { $d = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR); } catch (\JsonException) { return null; }
        return is_array($d) ? $d : null;
    }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "scaffolds/request.php";
$r = Pure\Http\Request::create("POST", "/api/items", ["headers" => ["Content-Type" => "application/json"], "body" => "{\"title\":\"کتاب\",\"qty\":2}"]);
var_dump($r->method, $r->contentType(), $r->json());
echo $r->queryInt("page", 1), PHP_EOL;
'
```

خروجی انتظاری:
```text
string(4) "POST"
string(16) "application/json"
array(2) { ["title"]=> string(10) "کتاب" ["qty"]=> int(2) }
1
```

در وب: `$r = \Pure\Http\Request::fromGlobals();` در Front Controller و سپس دسترسی فقط با readonly properties و متدهای تایپ‌دار.

## 8. محدودیت‌ها و هشدارها (Limitations)
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ هر Request فقط برای همان چرخه اعتبار دارد.
- `queryInt` فقط عدد صریح را می‌پذیرد؛ اعتبارسنجی دامنه وظیفه‌ی `scaffolds/validator.php` است.
- هرگز ورودی کاربر را بدون escape در HTML چاپ نکنید (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`) و در SQL فقط Prepared Statement بنویسید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] Immutable کامل: هیچ setter و هیچ دسترسی public mutable وجود ندارد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/reserved.variables.php
- https://www.php.net/manual/en/language.oop5.properties.php
