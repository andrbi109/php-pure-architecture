# C-07 — Content Negotiation

## 1. هدف (Purpose)
انتخاب فرمت پاسخ (JSON/XML/HTML) بر اساس هدر `Accept` کلاینت با احترام به q-values، ارائه‌ی یک Negotiator کامل و یک middleware که فرمت مذاکره‌شده را روی Request نشان می‌دهد — تا هر endpoint یک‌بار نوشته شود و خروجی به فرمت پذیرفته‌شده‌ی کلاینت رندر شود.

## 2. پیش‌نیازها (Prerequisites)
- سند C-02 — خواندن هدر `Accept` با `$req->header('Accept')`؛ سند C-03 — سازنده‌های `json`/`html`/`text`؛ سند C-05 — NegotiateMiddleware در زنجیره.
- scaffold: `scaffolds/request.php`، `scaffolds/response.php`، `scaffolds/pipeline.php`.

## 3. مفهوم (Concept)
Content Negotiation سرور-محور است: کلاینت در `Accept` ترجیحاتش را با ساختار `type/subtype;q=weight` می‌فرستد (مثل `application/json;q=0.9, text/html;q=1.0`). سرور اولویت‌ها را مرتب می‌کند، با مجموعه‌ی فرمت‌های قابل تولید خودش تلاقی می‌دهد و بهترین match را انتخاب می‌کند. اگر هیچ تطابقی نبود، دو رفتار قراردادی وجود دارد: fallback به فرمت پیش‌فرض (رویکرد عملی این سند) یا پاسخ `406 Not Acceptable` (رویکرد سخت‌گیرانه‌ی RFC).

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| سرور-محور (Accept) | استاندارد HTTP، کلاینت کنترل دارد | parse درست q-values لازم | انتخاب پروژه |
| پسوند مسیر (`/users.json`) | ساده و cache-friendly | دو URL برای یک منبع، تکرار سئو | برای APIهای عمومی |

جدول اولویت‌بندی q-values — نمونه‌ی هدر `text/html;q=1.0, application/json;q=0.9, */*;q=0.1`:

| entry | فرمت | q | رتبه |
|---|---|---|---|
| text/html;q=1.0 | html | 1.0 | ۱ |
| application/json;q=0.9 | json | 0.9 | ۲ |
| */*;q=0.1 | wildcard | 0.1 | ۳ |

قواعد: wildcard `*/*` فقط وقتی می‌برد که تطابق صریح وجود نداشته باشد؛ برابری q با ترتیب ذکر در هدر شکسته می‌شود (stable sort).

## 5. طراحی (Design)

```text
Accept: text/html;q=1.0, application/json;q=0.9, */*;q=0.1
   │ parse: لیست (type, q, index) → sort نزولی q، سپس index
   ▼
تلاقی با AVAILABLE (json/xml/html/text → MIME) → تطابق صریح؛ وگرنه wildcard؛ وگرنه fallback
   ▼
NegotiateMiddleware → هدر X-Negotiated-Format + Vary: Accept → endpoint با $negotiator->respond()
```

تصمیمات: نگاشت فرمت→MIME در Negotiator متمرکز است؛ HTML همیشه با escape امن (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`) تولید می‌شود؛ middleware فقط «فرمت» را تعیین و `Vary: Accept` می‌فرستد تا کش per-format جدا شود.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Http;
/** Negotiator: انتخاب فرمت از هدر Accept و تولید پاسخ متناسب */
final class Negotiator
{
    /** @var array<string,string> فرمت => MIME قابل تولید */
    private const AVAILABLE = ['json' => 'application/json', 'xml' => 'application/xml', 'html' => 'text/html', 'text' => 'text/plain'];
    /** پارس Accept: q-values + stable sort (اولویت q، سپس ترتیب ذکر) */
    public function negotiate(string $acceptHeader, array $available = ['json']): string
    {
        $entries = [];
        foreach (explode(',', $acceptHeader) as $i => $part) {
            $pieces = explode(';', trim($part));
            $type = strtolower(trim($pieces[0])); $q = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)$/i', $param, $m)) { $q = (float) $m[1]; if ($q < 0.0 || $q > 1.0) { $q = 1.0; } }
            }
            if ($type !== '') { $entries[] = ['type' => $type, 'q' => $q, 'index' => $i]; }
        }
        usort($entries, fn ($a, $b) => $b['q'] <=> $a['q'] ?: $a['index'] <=> $b['index']);
        // تطابق صریح، سپس wildcard، سپس fallback
        foreach ($entries as $e) {
            foreach ($available as $format) {
                if (self::AVAILABLE[$format] !== null && $e['type'] === self::AVAILABLE[$format]) { return $format; }
            }
        }
        foreach ($entries as $e) {
            if ($e['q'] > 0.0 && ($e['type'] === '*/*' || str_ends_with($e['type'], '/*'))) { return $available[0]; }
        }
        return $available[0]; // قرارداد عملی: fallback، نه 406
    }
    /** تولید پاسخ متناسب فرمت — data یکی، presentation متفاوت */
    public function respond(array $data, Request $req): Response
    {
        return match ($this->negotiate($req->header('Accept'), ['json', 'xml', 'html', 'text'])) {
            'xml' => Response::text(self::toXml($data))->withHeader('Content-Type', 'application/xml; charset=UTF-8'),
            'html' => Response::html(self::toHtml($data)),
            'text' => Response::text(json_encode($data, JSON_UNESCAPED_UNICODE) ?: ''),
            default => Response::json($data),
        };
    }
    /** XML امن: کلیدها sanitize و مقادیر escape می‌شوند */
    private static function toXml(array $data): string
    {
        $root = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><root/>');
        array_walk_recursive($data, function (mixed $v, string $k) use ($root): void {
            $tag = preg_replace('/[^A-Za-z0-9_\-]/', '_', $k) ?: 'item';
            $root->addChild($tag, htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'));
        });
        return (string) $root->asXML();
    }
    /** HTML امن: escape با ENT_QUOTES + UTF-8 در هر context متن */
    private static function toHtml(array $data): string
    {
        $rows = '';
        foreach ($data as $k => $v) {
            $rows .= '<tr><th>' . htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8')
                . '</th><td>' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }
        return '<table>' . $rows . '</table>';
    }
}
/** middleware: فرمت را تعیین و هدرهای کش را می‌نشان‌د */
final class NegotiateMiddleware
{
    public function __construct(private readonly Negotiator $negotiator = new Negotiator()) {}
    public function handle(Request $req, callable $next): Response
    {
        $format = $this->negotiator->negotiate($req->header('Accept'), ['json', 'xml', 'html', 'text']);
        return $next($req)->withHeader('X-Negotiated-Format', $format)
                          ->withHeader('Vary', 'Accept'); // کش باید per-format جدا شود
    }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "scaffolds/request.php"; require "scaffolds/response.php"; require "scaffolds/pipeline.php";
require "src/Pure/Http/Negotiator.php"; // کلاس Negotiator بخش ۶ را ذخیره کنید
$n = new Pure\Http\Negotiator();
var_dump($n->negotiate("text/html;q=1.0, application/json;q=0.9", ["json","html"]));
var_dump($n->negotiate("*/*", ["json","html"]));
var_dump($n->negotiate("application/xml;q=0.5", ["json","html"]));
'
```

خروجی انتظاری:
```text
string(4) "html"
string(4) "json"
string(4) "json"   ← xml موجود نیست؛ fallback به اولین فرمت موجود
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- هدر Accept کلاینت‌ها متفاوت است؛ قرارداد fallback یعنی 406 صادر نمی‌شود — اگر RFC سخت‌گیرانه لازم است، رفتار `negotiate` را بازنویسی کنید.
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ نتیجه را فقط با کلید شامل فرمت کش کنید؛ XML از داده‌ی تو در تو پشتیبانی کامل ندارد؛ `php -S` تک‌نخی است و بار واقعی نیازمند nginx+FPM.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] q-values درست مرتب می‌شوند و wildcard فقط به‌عنوان fallback می‌برد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.usort.php
- https://www.php.net/manual/en/class.simplexmlelement.php
