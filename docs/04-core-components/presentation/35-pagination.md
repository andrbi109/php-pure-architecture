# C-35 — Pagination

## 1. هدف (Purpose)
صفحه‌بندی نتایج روی Query به دو روش Offset و Keyset (Cursor)، ساخت پیوندهای امن ناوبری و حفظ کامل Query String (فیلترها و جست‌وجو) بین صفحات. پیاده‌سازی مرجع: scaffold «scaffolds/pagination.php» (کلاس `Pure\Web\Paginator`) و الگوی سند P-15.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و اتصال پایگاه‌داده (C-12: PDO Factory)
- scaffold مرجع «scaffolds/pagination.php»؛ سند P-15 (الگوی Keyset) و C-14 (Query Builder)

## 3. مفهوم (Concept)
- **Offset**: `LIMIT n OFFSET m` ساده و خوانا؛ برای صفحات اول مناسب است، اما در صفحات عمیق بانک باید m+n ردیف را بخواند و دور بریزد.
- **Keyset/Cursor**: «از آخرین شناسه‌ی دیده‌شده ادامه بده»؛ یعنی `WHERE id < :last ORDER BY id DESC LIMIT n` — پایدار در برابر تغییر داده و سریع، ولی بدون شماره‌ی صفحه و پرش دلخواه.
- قاعده‌ی انتخاب: پنل ادمین و لیست کوتاه ⇒ Offset؛ feed، API و جدول بزرگ ⇒ Keyset.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | Offset | Keyset/Cursor |
|---|---|---|
| پیچیدگی SQL | ساده | متوسط |
| عملکرد در صفحات عمیق | افت شدید با رشد offset | ثابت (با ایندکس) |
| پایداری در برابر insert/delete | ردیف تکراری یا گم‌شده | پایدار |
| پرش به صفحه‌ی دلخواه | بله | خیر |
| سناریوی مناسب | پنل ادمین، لیست کوچک (نیاز به COUNT گران) | feed، API، جدول چند میلیونی |

مقایسه با جایگزین: صفحه‌بندیِ ORMها همین دو روش را می‌دهند اما وابستگی می‌آورند؛ Paginator ما حدود صد خط است و منطق صفحه/پنجره/لینک/شرط keyset را در یک نقطه متمرکز می‌کند (P-15).

## 5. طراحی (Design)
- `Paginator` محض است: `total/page/perPage` ⇒ `pages()/offset()/window()/hasMore()`.
- `links()` با callable تولید URL کار می‌کند و همه‌ی مقادیر در attributeها escape می‌شوند.
- `keysetCondition()` نام ستون را با الگوی امن اعتبارسنجی و مقدار را برای bind به `:last_id` برمی‌گرداند (P-15).
- حفظ Query String با `http_build_query(array_merge($_GET, ['page' => $n]))` تا فیلترهای کاربر از بین نرود؛ سقف `perPage` هم ۱۰۰ است.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Web/Paginator.php` (سازگار با scaffold):

```php
<?php
declare(strict_types=1);

namespace Pure\Web;

use InvalidArgumentException;

/** صفحه‌بندی: محاسبه صفحات، پنجره‌ی شماره‌ها، لینک امن و شرط keyset (P-15) */
final class Paginator
{
    public function __construct(
        private readonly int $total,
        private readonly int $page,
        private readonly int $perPage,
    ) {
        if ($page < 1 || $perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('page/perPage نامعتبر است');
        }
    }

    /** تعداد کل صفحات (حداقل ۱) */
    public function pages(): int { return max(1, (int) ceil($this->total / $this->perPage)); }

    /** صفحه‌ی فعلی محدودشده به بازه‌ی مجاز */
    public function current(): int { return min($this->page, $this->pages()); }

    /** مقدار OFFSET برای SQL */
    public function offset(): int { return ($this->current() - 1) * $this->perPage; }

    public function hasMore(): bool { return $this->current() < $this->pages(); }

    /** پنجره‌ی شماره‌ها: [1,'…',4,5,6,'…',13] */
    public function window(int $radius = 2): array
    {
        $last = $this->pages();
        $start = max(1, $this->current() - $radius);
        $end = min($last, $this->current() + $radius);
        $out = [];
        if ($start > 1) { $out[] = 1; if ($start > 2) { $out[] = '…'; } }
        for ($i = $start; $i <= $end; $i++) { $out[] = $i; }
        if ($end < $last) { if ($end < $last - 1) { $out[] = '…'; } $out[] = $last; }
        return $out;
    }

    /** پیوند ناوبری امن؛ $urlFn شماره صفحه را به URL تبدیل می‌کند */
    public static function links(self $p, callable $urlFn): string
    {
        $html = '';
        foreach ($p->window() as $item) {
            if ($item === '…') { $html .= '<span>…</span>'; continue; }
            $u = htmlspecialchars((string) $urlFn((int) $item), ENT_QUOTES, 'UTF-8');
            $html .= $item === $p->current()
                ? '<strong aria-current="page">' . $item . '</strong>'
                : '<a href="' . $u . '">' . $item . '</a>';
        }
        return '<nav class="pagination">' . $html . '</nav>';
    }

    /** شرط keyset امن: ستون فقط الگوی شناسه؛ مقدار برای bind به :last_id */
    public static function keysetCondition(string $column, ?string $lastValue): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) !== 1) {
            throw new InvalidArgumentException('نام ستون نامعتبر است');
        }
        return $lastValue === null ? '1=1' : $column . ' < :last_id';
    }

    /** URL صفحه‌ی بعد با حفظ کامل Query String فعلی */
    public static function nextPageUrl(self $p, string $path, array $query): ?string
    {
        if (!$p->hasMore()) return null;
        $q = $query;
        $q['page'] = $p->current() + 1;
        return $path . '?' . http_build_query($q);
    }
}
```

## 7. مثال استفاده (Usage)
```php
$page = max(1, (int) ($_GET['page'] ?? 1));
$total = (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn();
$p = new Pure\Web\Paginator($total, $page, 10);
$stmt = $pdo->prepare('SELECT title FROM posts ORDER BY id DESC LIMIT 10 OFFSET :off');
$stmt->bindValue(':off', $p->offset(), PDO::PARAM_INT);
$stmt->execute();
$makeUrl = fn(int $n): string => '/posts?' . http_build_query(array_merge($_GET, ['page' => $n]));
echo Pure\Web\Paginator::links($p, $makeUrl);

// Keyset برای جدول بزرگ:
$lastId = ($_GET['cursor'] ?? null) !== null ? (int) $_GET['cursor'] : null;
$cond = Pure\Web\Paginator::keysetCondition('id', $lastId === null ? null : (string) $lastId);
$stmt = $pdo->prepare("SELECT id, title FROM posts WHERE $cond ORDER BY id DESC LIMIT 20");
if ($lastId !== null) $stmt->bindValue(':last_id', $lastId, PDO::PARAM_INT);
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php"; $p = new Pure\Web\Paginator(123, 4, 10);
echo json_encode($p->window(2));'
[1,"…",2,3,4,5,6,"…",13]
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- OFFSET بزرگ یعنی خواندن و دور ریختن هزاران ردیف؛ در جدول‌های سنگین keyset اجباری است.
- keyset به ORDER BY یکتا روی ستون ایندکس‌دار نیاز دارد وگرنه نتیجه ناپایدار می‌شود.
- هرگز `keysetCondition()` را با نام ستونِ ورودی کاربر صدا نزنید — الگوی اعتبارسنجی فقط دفاع دوم است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (escape کامل لینک‌ها + اعتبارسنجی نام ستون)
- [ ] فیلترها و Query String کاربر بین صفحات حفظ می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.http-build-query.php
- https://www.php.net/manual/en/function.preg-match.php
- https://www.php.net/manual/en/pdo.prepare.php
