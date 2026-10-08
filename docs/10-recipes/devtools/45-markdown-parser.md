# R-45 — Markdown Parser سبک

## 1. هدف (Purpose)
پیاده‌سازی یک پارسر Markdown حداقلی و امن با PHP خالص که فقط Heading، Bold، Italic، Link و Code را پشتیبانی می‌کند و خروجی HTML امن تولید می‌کند؛ قاعده‌ی طلایی: **اول escape با htmlspecialchars، بعد تبدیل**.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php` (ext-pcre)
- شناخت `htmlspecialchars` با پرچم `ENT_QUOTES | ENT_SUBSTITUTE`
- تمام فایل‌ها با `declare(strict_types=1);`
- هیچ وابستگی خارجی مجاز نیست
- امنیت خط پایه: بدون `eval/exec/shell_exec/system/passthru/proc_open/popen`

## 3. مفهوم (Concept)
قاعده‌ی امنیت: **قبل از هر تبدیل Markdown، کل ورودی با htmlspecialchars escape می‌شود**؛ سپس قواعد Markdown روی متنِ امن اعمال می‌شوند و تنها تگ‌هایی که خودمان تولید می‌کنیم در خروجی ظاهر می‌شوند. ترتیب پردازش:
1. Escape کامل ورودی (خنثی‌سازی `<script>` و هر HTML خام).
2. سطری: `#` تا `######` → `h1..h6`؛ بقیه خطوط → `<p>`.
3. درون‌خطی به‌ترتیب: `` `code` `` → `**bold**` → `*italic*` → `[text](url)`.
4. لینک فقط با scheme مجاز (`http`, `https`, `mailto`)؛ در غیر این صورت فقط متن نمایش داده می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| Escape-then-transform | امنیت ذاتی، سادگی | امکانات Markdown محدود | ✅ انتخاب این Recipe |
| Transform-then-strip | پشتیبانی MD کامل‌تر | ریسک XSS بالا و خطاخیز | ❌ |
| کتابخانه‌ی کامل MD | غنی | وابستگی خارجی | ❌ |
| غیرفعال‌سازی کامل HTML | ساده‌ترین مسیر | HTML ورودی حذف می‌شود | ✅ همین کار را می‌کنیم |

## 5. طراحی (Design)
- کلاس `MarkdownLite` با متد `render(string $md): string`.
- ورودی با `preg_split('/\R/')` به خطوط تقسیم و هر خط مستقل پردازش می‌شود.
- regexها به‌ترتیب: code → bold → italic → link (تا تداخل ستاره‌ها حداقل شود).
- اعتبارسنجی URL با `parse_url` + whitelist scheme؛ سپس دوباره escape برای href.
- خروجی فقط شامل تگ‌های `h1..h6, strong, em, code, a, p` است.

## 6. پیاده‌سازی (Implementation)

### گام ۱: کلاس پارسر — `src/Text/MarkdownLite.php`
```php
<?php
declare(strict_types=1);

namespace App\Text;

final class MarkdownLite
{
    public function render(string $md): string
    {
        // قاعده‌ی طلایی: اول escape، بعد تبدیل
        $safe = htmlspecialchars($md, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = [];
        foreach (preg_split('/\R/', $safe) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $out[] = $this->inline($line);
        }
        return implode("\n", $out);
    }

    private function inline(string $line): string
    {
        if (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m) === 1) {
            $level = strlen($m[1]);
            return '<h' . $level . '>' . $this->spans($m[2]) . '</h' . $level . '>';
        }
        return '<p>' . $this->spans($line) . '</p>';
    }

    private function spans(string $s): string
    {
        $s = (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $s);
        $s = (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s);
        $s = (string) preg_replace('/\*([^*]+)\*/', '<em>$1</em>', $s);
        $s = (string) preg_replace_callback(
            '/\[([^\]]+)\]\(([^)\s]+)\)/',
            fn (array $m): string => $this->link($m[1], $m[2]),
            $s
        );
        return $s;
    }

    private function link(string $text, string $url): string
    {
        $raw = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
        $scheme = strtolower((string) parse_url($raw, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https', 'mailto'], true)) {
            return $text; // URL نامجاز: فقط متن، بدون لینک
        }
        $href = htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<a href="' . $href . '" rel="noopener noreferrer">' . $text . '</a>';
    }
}
```

### گام ۲: تست سریع — `bin/devtools/md-test.php`
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../../src/Text/MarkdownLite.php';

use App\Text\MarkdownLite;

$p = new MarkdownLite();
$in = "# سلام\nاین **مهم** و *کوتاه* است.\n[منبع](https://example.com)\n<b>تگ خام</b>";
echo $p->render($in), PHP_EOL;
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/devtools/md-test.php
```
خروجی انتظاری:
```html
<h1>سلام</h1>
<p>این <strong>مهم</strong> و <em>کوتاه</em> است.</p>
<p><a href="https://example.com" rel="noopener noreferrer">منبع</a></p>
<p>&lt;b&gt;تگ خام&lt;/b&gt;</p>
```
تگ خام escape شده است ⇒ XSS ممکن نیست.

## 8. محدودیت‌ها و هشدارها (Limitations)
- فقط Heading/Bold/Italic/Link/Code پشتیبانی می‌شود؛ لیست، جدول، تصویر و بلوک چندخطی نیست.
- Escape اول یعنی `<` و `>` در خروجی entity خواهند بود؛ این رفتار عمدی و امن است.
- هر خط مستقل پردازش می‌شود؛ بلوک‌های تو در تو پشتیبانی نمی‌شوند.
- اگر خروجی را در template می‌گذارید دوباره escape نکنید (دو escape ⇒ نمایش entity به‌جای تگ).
- توابع ممنوع در هیچ گامی استفاده نشده‌اند.
- `pdo_sqlite` غایب است و به این Recipe ربطی ندارد؛ همه‌چیز با `bin/php` و پردازش‌ها ephemeral.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (escape قبل از transform، whitelist scheme لینک)
- [ ] خروجی deterministic است (ورودی یکسان ⇒ خروجی یکسان)

## 10. منابع و ارجاعات (References)
- php.net — `htmlspecialchars`: https://www.php.net/manual/en/function.htmlspecialchars.php
- php.net — `preg_replace_callback`: https://www.php.net/manual/en/function.preg-replace-callback.php
- php.net — `parse_url`: https://www.php.net/manual/en/function.parse-url.php
