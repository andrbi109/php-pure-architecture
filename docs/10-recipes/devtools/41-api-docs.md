# R-41 — API Documentation

## 1. هدف (Purpose)
تولید و انتشار مستندات OpenAPI به‌صورت دستی و بدون وابستگی خارجی؛ ساخت فایل مشخصات (spec) با کد PHP خالص، ذخیره‌ی آن به‌صورت JSON و ارائه از طریق endpoint مستندات (`GET /docs`) تا قرارداد API همیشه ماشین‌خوان، قابل بازبینی و به‌روز بماند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php` (ext-json و ext-pcre فعال‌اند)
- scaffoldهای موجود: `scaffolds/router.php`، `scaffolds/response.php`، `scaffolds/request.php`
- آشنایی با ساختار OpenAPI 3.0: `info`، `paths`، `components`
- تمام فایل‌ها با `declare(strict_types=1);` شروع شوند
- امنیت خط پایه: استفاده‌نکردن از توابع ممنوع (`eval/exec/shell_exec/system/passthru/proc_open/popen`)

## 3. مفهوم (Concept)
«مستندسازی دستی» یعنی spec با آرایه‌های PHP ساخته و با `json_encode` سریالایز می‌شود؛ نه پارس Annotation و نه ابزار خارجی. سه لایه داریم:
- **SpecBuilder**: آرایه‌ی OpenAPI را از تعاریف endpointها می‌سازد.
- **Exporter**: خروجی JSON را در `docs/openapi.json` ذخیره می‌کند (artifact).
- **DocsEndpoint**: مسیر `GET /docs` که JSON را ارائه می‌دهد.
چون پردازش‌ها در sandbox **ephemeral** هستند، spec باید artifact باشد: یک‌بار build، چندبار serve.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| OpenAPI دستی (آرایه PHP) | بدون وابستگی، کنترل کامل | نگه‌داری دستی و ریسک ناهمگامی با کد | ✅ انتخاب این Recipe |
| Annotation پویا (Reflection) | خودکار بودن | پارسر پیچیده و شکننده | ❌ پیچیدگی بالا |
| ابزار خارجی (composer) | امکانات فراوان | نقض قاعده‌ی «بدون وابستگی خارجی» | ❌ |
| فقط Markdown متنی | ساده | ماشین‌خوان نیست، تست‌پذیر نیست | ❌ کافی نیست |

## 5. طراحی (Design)
- کلاس `ApiDocs` با متدهای `addPath()` و `toJson()`.
- ساختار OpenAPI حداقلی: `openapi`, `info`, `servers`, `paths`.
- هر path شامل `summary`, `responses` و در صورت نیاز `requestBody`.
- Export با فرمان CLI: `bin/php bin/devtools/api-docs.php --export`.
- Endpoint مستندات در bootstrap با router ثبت می‌شود و فقط `GET` را می‌پذیرد.
- خروجی همیشه JSON با هدر `Content-Type: application/json; charset=utf-8`.

## 6. پیاده‌سازی (Implementation)

### گام ۱: کلاس Spec Builder — `src/Docs/ApiDocs.php`
```php
<?php
declare(strict_types=1);

namespace App\Docs;

final class ApiDocs
{
    /** @var array<string, array<string, mixed>> */
    private array $paths = [];

    public function addPath(string $path, string $method, array $spec): self
    {
        $method = strtolower($method);
        if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
            throw new \InvalidArgumentException('متد نادرست: ' . $method);
        }
        $this->paths[$path][$method] = $spec;
        return $this;
    }

    public function toArray(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Pure PHP API', 'version' => '1.0.0'],
            'servers' => [['url' => 'http://localhost:8080']],
            'paths' => $this->paths,
        ];
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }
}
```

### گام ۲: فرمان Export — `bin/devtools/api-docs.php`
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../../src/Docs/ApiDocs.php';

use App\Docs\ApiDocs;

$docs = new ApiDocs();
$docs->addPath('/health', 'GET', [
        'summary' => 'سلامت سرویس',
        'responses' => ['200' => ['description' => 'JSON وضعیت']],
    ])
    ->addPath('/users', 'POST', [
        'summary' => 'ساخت کاربر',
        'requestBody' => ['required' => true,
            'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
        'responses' => ['201' => ['description' => 'ساخته شد']],
    ]);

$target = __DIR__ . '/../../docs/openapi.json';
file_put_contents($target, $docs->toJson());
echo 'export: ' . $target . PHP_EOL;
```

### گام ۳: Endpoint مستندات — ثبت در bootstrap روتر
```php
<?php
declare(strict_types=1);

use App\Docs\ApiDocs;

$spec = json_decode(
    (string) file_get_contents(__DIR__ . '/../docs/openapi.json'),
    true, 512, JSON_THROW_ON_ERROR
);
$router->get('/docs', function () use ($spec) {
    header('Content-Type: application/json; charset=utf-8');
    return json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
});
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/devtools/api-docs.php --export
bin/php -S localhost:8080 public/index.php
curl -s localhost:8080/docs | head -5
```
خروجی انتظاری:
```json
{
  "openapi": "3.0.3",
  "info": { "title": "Pure PHP API", "version": "1.0.0" },
  "paths": { "/health": { "get": { "summary": "سلامت سرویس" } } }
}
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- ابزار اعتبارسنجی رسمی spec در sandbox موجود نیست؛ صحت ساختار را با تست‌های ساختاری بسنجید.
- `pdo_sqlite` غایب است؛ اگر مثال‌ها به DB وصل شدند از `SQLite3` بومی یا MariaDB پورت 13306 استفاده کنید.
- همه‌چیز با `bin/php` اجرا می‌شود و پردازش‌ها ephemeral هستند؛ spec را حتماً artifact ذخیره کنید.
- توابع ممنوع در هیچ گامی استفاده نشده‌اند.
- endpoint مستندات نباید در محیط عملیاتی عمومی و بی‌محافظ باشد؛ حداقل با توکن یا فیلتر IP محدود شود.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (خروجی JSON encode‌شده، بدون تزریق HTML خام)
- [ ] spec به‌صورت artifact در docs/openapi.json ذخیره و بازتولیدپذیر است

## 10. منابع و ارجاعات (References)
- php.net — `json_encode`: https://www.php.net/manual/en/function.json-encode.php
- php.net — `file_put_contents`: https://www.php.net/manual/en/function.file-put-contents.php
- php.net — `header`: https://www.php.net/manual/en/function.header.php
