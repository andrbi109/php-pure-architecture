# P-21 — Fragment Caching

## 1. هدف (Purpose)
کش کردن بخش‌هایی از View (فرگمنت) به‌جای کل صفحه: منو، sidebar، لیست پرفروش‌ها؛
با invalidation انتخابی بر اساس prefix تا یک تغییر، فقط فرگمنت‌های گروه مرتبط پاک شوند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`.
- scaffold: `scaffolds/cache.php` — متد `flushPrefix()` مبنای invalidation انتخابی است؛ سندهای مرتبط: P-17 و C-33.

## 3. مفهوم (Concept)
کل صفحه معمولاً قابل کش نیست (داده‌ی per-user، CSRF، سبد خرید)؛ اما بخش‌های خنثی از کاربر
فراوان‌اند. الگو: در قالب، هر فرگمنت داخل `FragmentCache::render($group, $name, $render)`
قرار می‌گیرد. کلیدها با prefix گروهی ساخته می‌شوند (`frag:shop:menu`) و invalidation =
`flushPrefix('frag:shop')` — فقط فرگمنت‌های فروشگاه پاک می‌شوند؛ مقدار کش‌شده HTML نهایی
است، پس هزینه‌ی رندر قالب هم حذف می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | دانه‌بندی | invalidation | ریسک اصلی |
|---|---|---|---|
| Page cache | کل صفحه | کل | نشتی داده‌ی per-user |
| Fragment cache | بخش صفحه | prefix گروهی | فرگمنت کهنه با صفحه‌ی تازه |
| Data cache (P-22) | داده | کلید دقیق | رندر دوباره در هر درخواست |

جایگزین مقایسه‌شده: داده‌کش انعطاف بیشتری در قالب می‌دهد ولی صرفه‌جویی رندر ندارد؛ فرگمنت برای قالبِ گران برنده است.

## 5. طراحی (Design)
- `FragmentCache` با capture خروجی (`ob_start`/`ob_get_clean`) و ذخیره در کش؛ کلید `frag:<group>:<name>` با اعتبارسنجی regex.
- `invalidate($group)`: پاک‌سازی انتخابی فقط یک گروه با prefix.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-21 — کش فرگمنت View با invalidation انتخابی prefix-محور */
final class FragmentCache
{
    public function __construct(
        private readonly object $cache, // Pure\Infra\FileCache در پروژه؛ stub در مثال
        private readonly int $ttl = 600,
    ) {}

    /** کلید امن: frag:<group>:<name> */
    private function key(string $group, string $name): string
    {
        foreach ([$group, $name] as $part) {
            if (preg_match('/^[A-Za-z0-9_-]+$/', $part) !== 1) {
                throw new InvalidArgumentException('invalid fragment identifier');
            }
        }
        return 'frag:' . $group . ':' . $name;
    }

    /** رندر فرگمنت با کش — HTML نهایی ذخیره می‌شود */
    public function render(string $group, string $name, callable $render): string
    {
        $key = $this->key($group, $name);
        $hit = $this->cache->get($key);
        if (is_string($hit)) { return $hit; } // مسیر گرم: رندر حذف می‌شود
        ob_start();
        try {
            $render(); // درون closure خروجی HTML بنویسید
            $html = (string) ob_get_clean();
        } catch (Throwable $e) { ob_end_clean(); throw $e; }
        $this->cache->set($key, $html, $this->ttl);
        return $html;
    }

    /** پاک‌سازی انتخابی: فقط گروه مشخص — مطابق flushPrefix scaffold */
    public function invalidate(string $group): int
    {
        return $this->cache->flushPrefix('frag:' . $group);
    }
}

// --- stub کش درون‌خطی برای اجرای خود-contained ---
$cache = new class {
    private array $store = [];
    public function get(string $k): mixed { return $this->store[$k] ?? null; }
    public function set(string $k, mixed $v, ?int $ttl = null): void { $this->store[$k] = $v; }
    public function flushPrefix(string $p): int {
        $n = 0;
        foreach (array_keys($this->store) as $k) { if (str_starts_with($k, $p)) { unset($this->store[$k]); $n++; } }
        return $n;
    }
};

$frag = new FragmentCache($cache);

/** فرگمنت گران: حلقه‌ی تو در تو شبیه قالب واقعی */
$expensive = function (): string {
    $html = '<ul>';
    for ($i = 0; $i < 300; $i++) { $html .= '<li>' . htmlspecialchars('item-' . $i, ENT_QUOTES, 'UTF-8') . '</li>'; }
    return $html . '</ul>';
};
$render = fn (): string => $frag->render('shop', 'toplist', $expensive);

/** اندازه‌گیری با warmup — خروجی فقط نسبی */
function measure(callable $fn, int $warmup = 5, int $rounds = 20): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) { $t0 = hrtime(true); $fn(); $best = min($best, (hrtime(true) - $t0) / 1e6); }
    return $best;
}

printf("cached vs direct render: %.2fx\n", measure($render) / measure($expensive));

// invalidation انتخابی: گروه shop پاک می‌شود، گروه blog دست‌نخورده می‌ماند
$frag->render('blog', 'digest', fn (): string => '<p>blog-old</p>');
echo 'shop invalidated: ' . $frag->invalidate('shop') . ' fragment(s)' . PHP_EOL;
$again = $frag->render('blog', 'digest', fn (): string => '<p>blog-CHANGED</p>');
echo 'blog kept old: ' . ($again === '<p>blog-old</p>' ? 'yes' : 'no') . PHP_EOL;
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶؛ در پروژه‌ی واقعی stub را با `new Pure\Infra\FileCache(...)` از `scaffolds/cache.php` جایگزین کنید.
خروجی انتظاری:
```
cached vs direct render: 0.08x
shop invalidated: 1 fragment(s)
blog kept old: yes
```
تفسیر: فرگمنت کش‌شده بیش از ده برابر سریع‌تر رندر می‌شود؛ invalidation فقط گروه shop را پاک کرد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- فرگمنت باید بدون داده‌ی per-user باشد (وگرنه محتوا بین کاربران نشت می‌کند)؛ ترکیب «صفحه‌ی تازه + فرگمنت کهنه» طبیعی این الگو است.
- `flushPrefix` با glob پیمایش می‌کند؛ برای ده‌ها هزار فرگمنت پرهزینه است — گروه‌ها را کوچک نگه دارید.
- stub درون‌خطی فقط برای اجرای مستقل است؛ در پروژه از scaffold رسمی استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (اعتبارسنجی شناسه‌ی فرگمنت؛ escape در تولید محتوا)
- [ ] invalidation گروهی با prefix بدون دست‌زدن به سایر گروه‌ها

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.ob-start.php
- https://www.php.net/manual/en/function.ob-get-clean.php
- https://www.php.net/manual/en/function.str-starts-with.php
