# C-03 — Response Object

## 1. هدف (Purpose)
تولید یک شیء Response امن و Immutable که وضعیت HTTP، هدرها، کوکی‌های امن و بدنه را نگه می‌دارد و تنها نقطه‌ی ارسال خروجی به کلاینت است؛ همراه با سازنده‌های آماده برای JSON/HTML/Redirect/File/Empty و گارد صریح در برابر Header Injection.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `declare(strict_types=1)`؛ سند C-01 — تنها جایی که `send()` فراخوانی می‌شود؛ سند C-02 برای جفت درخواست/پاسخ.
- scaffold: `scaffolds/response.php` (کلاس کامل `Pure\Http\Response`).

## 3. مفهوم (Concept)
Response یک Value Object است: هر متد تغییر (`withStatus`، `withHeader`، `withBody`، `withCookie`) نمونه‌ی جدیدی می‌سازد و نمونه‌ی قبلی دست‌نخورده می‌ماند؛ پس middlewareها پاسخ را پیرایش می‌کنند بدون اثر جانبی. سازنده‌های آماده نکات امنیتی را پیش‌فرض اعمال می‌کنند: JSON با فلگ‌های HEX برای خنثی‌سازی XSS، کوکی با `Secure`+`HttpOnly`+`SameSite=Strict`، و ردِ هر مقدار هدر/URL حاوی CR/LF.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| Response Immutable اختصاصی | سبک، امن به‌صورت پیش‌فرض، تست‌پذیر | بدون stream واقعی PSR-7 | انتخاب پروژه |
| echo مستقیم در handler | کد کوتاه | غیرتست‌پذیر، header injection، تکرار | رد |
| PSR-7 ResponseInterface | سازگاری با ecosystem | پیچیدگی stream و factory | رد (zero-dependency) |

مقایسه با جایگزین: `echo`/`header()` خام هیچ نقطه‌ای برای گارد CR/LF یا پیش‌فرض‌های امن کوکی ندارد؛ هر فراموشی یک حفره است. کلاس Response این نگهبان‌ها را یک‌بار و در یک‌جا می‌سازد.

## 5. طراحی (Design)

```text
Response
  سازنده‌های آماده: json / html / text / redirect / empty / download / fileStream
  تغییرات Immutable: withStatus / withHeader / withBody / withCookie
  ارسال: send() — فقط در Front Controller و فقط یک‌بار
  گاردها: مقدار هدر یا redirect url با CR/LF → InvalidArgumentException
          filename دانلود بدون " و CR/LF؛ همیشه nosniff
fileStream: مسیر در هدر داخلی X-Meta-Stream-Path و در send() با fpassthru استریم می‌شود.
```

تصمیمات: کوکی‌ها در شیء جمع می‌شوند تا ترتیب هدرها قطعی بماند؛ HTML تولیدی در handler باید مقادیر کاربر را با `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')` escape کند — Response خودش escape نمی‌کند چون context را نمی‌شناسد.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Http;
final class Response
{
    private array $headers = [];
    /** @var array<array{name,value,options}> */ private array $cookies = [];
    public function __construct(
        private int $status = 200,
        array $headers = [],
        private string $body = '',
    ) {
        foreach ($headers as $k => $v) { $this->headers[$this->normalize($k)] = (string) $v; }
    }
    private function normalize(string $name): string
    { return str_replace(' ', '-', ucwords(strtolower(str_replace('-', ' ', $name)))); }
    public static function html(string $html, int $status = 200): self
    { return (new self($status))->withHeader('Content-Type', 'text/html; charset=UTF-8')->withBody($html); }
    public static function text(string $text, int $status = 200): self
    { return (new self($status))->withHeader('Content-Type', 'text/plain; charset=UTF-8')->withBody($text); }
    /** JSON با فلگ‌های امن: خنثی‌سازی XSS در context اسکریپت */
    public static function json(mixed $data, int $status = 200): self
    {
        $flags = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
        return (new self($status))->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withBody(json_encode($data, $flags));
    }
    public static function redirect(string $url, int $status = 302): self
    {
        if (preg_match('/[\r\n]/', $url)) { throw new \InvalidArgumentException('invalid redirect url'); }
        return (new self($status))->withHeader('Location', $url); // گارد Header Injection
    }
    public static function empty(int $status): self { return new self($status); } // شامل 204
    public static function download(string $content, string $filename, string $mime = 'application/octet-stream'): self
    {
        $safe = str_replace(['"', "\r", "\n"], '', $filename); // گارد injection در filename
        return (new self(200))->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safe . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')->withBody($content);
    }
    /** فایل حجیم: بدنه در send() با fpassthru استریم می‌شود */
    public static function fileStream(string $path, string $filename, string $mime = 'application/octet-stream'): self
    { return self::download('', $filename, $mime)->withHeader('X-Meta-Stream-Path', $path); }
    public function withStatus(int $status): self { $c = clone $this; $c->status = $status; return $c; }
    public function withHeader(string $name, string $value): self
    {
        if (preg_match('/[\r\n]/', $value)) { throw new \InvalidArgumentException('header injection detected'); }
        $c = clone $this; $c->headers[$this->normalize($name)] = $value; return $c;
    }
    public function withBody(string $body): self { $c = clone $this; $c->body = $body; return $c; }
    public function withCookie(string $name, string $value, array $options = []): self
    {
        $c = clone $this;
        $c->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options + [
            'expires' => 0, 'path' => '/', 'domain' => '', 'secure' => true,
            'httponly' => true, 'samesite' => 'Strict', // پیش‌فرض امن کوکی
        ]];
        return $c;
    }
    public function status(): int { return $this->status; }
    public function body(): string { return $this->body; }
    public function headers(): array { return $this->headers; }
    /** ارسال به خروجی — فقط یک‌بار، فقط در Front Controller */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            if (str_starts_with($name, 'X-Meta-')) { continue; }
            header($name . ': ' . $value);
        }
        foreach ($this->cookies as $c) { setcookie($c['name'], $c['value'], $c['options']); }
        $path = $this->headers['X-Meta-Stream-Path'] ?? null;
        if ($path !== null && is_file($path)) {
            header('Content-Length: ' . (string) filesize($path));
            $fp = fopen($path, 'rb');
            if ($fp !== false) { fpassthru($fp); fclose($fp); }
            return;
        }
        echo $this->body;
    }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "scaffolds/response.php";
use Pure\Http\Response;
$r = Response::json(["ok" => true])->withStatus(201)
    ->withHeader("X-Request-Id", bin2hex(random_bytes(8)))
    ->withCookie("sid", bin2hex(random_bytes(16)));
var_dump($r->status(), $r->headers()["Content-Type"]);
'
```

خروجی انتظاری: `int(201)` و `string(25) "application/json; charset=UTF-8"`. برای تست واحد به‌جای HTTP واقعی `status()/body()/headers()` را assert کنید؛ در وب، Front Controller یک‌بار `send()` می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `send()` تنها یک‌بار و بدون هیچ خروجی قبلی فراخوانی شود؛ `echo` زودهنگام هدرها را می‌سوزاند («headers already sent»).
- `fileStream` در `php -S` تک‌نخی بار هم‌زمان فایل‌های حجیم را قفل می‌کند؛ استقرار واقعی نیازمند nginx+FPM است.
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ `Location` را نسبی/همان-origin بسازید و Content-Type را خودتان تعیین کنید نه بر اساس ورودی کاربر.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] همه‌ی سازنده‌های آماده هدر Content-Type مناسب را خودکار تنظیم می‌کنند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.header.php
- https://www.php.net/manual/en/function.setcookie.php
- https://www.php.net/manual/en/function.http-response-code.php
- https://www.php.net/manual/en/function.fpassthru.php
