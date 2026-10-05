# C-32 — Workflow Engine سبک

## 1. هدف (Purpose)
این سند منطق Workflow Engine سبک (Saga محلی) را مستند می‌کند: تعریف گام‌ها، اجرای ترتیبی، گام شرطی، Retry با مکث کوتاه، و Compensation به‌عنوان rollback منطقی برای گام‌هایی که تراکنش DB ندارند. پیاده‌سازی مرجع `Pure\State\Workflow` در `scaffolds/workflow.php` است. هدف: پردازش فرایند چندگامی مثل «رزرو موجودی → کسر کیف پول → ثبت سفارش → ایمیل» با مکانیزم بازگشت مشخص، بدون هیچ صف یا وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php`.
- کپی `scaffolds/workflow.php` در `src/Pure/State/Workflow.php`.
- مفاهیم Saga و rollback منطقی در سند A-13؛ Transaction Manager سند C-13 برای گام‌های تراکنشی.

## 3. مفهوم (Concept)
Workflow فهرستی از step است که هر کدام چهار ویژگی دارد: نام، تابع اجرا (`fn(&$ctx)`)، شرط پرش (`condition($ctx): bool`) و تعداد retry. گام‌ها روی یک زمینه‌ی مشترک (`$ctx` آرایه‌ی by-reference) اجرا می‌شوند؛ هر گام خروجی‌اش را در `$ctx` می‌گذارد تا گام بعدی بخواند. اجرا ترتیبی و همگام است.

Retry یعنی «تا n بار دیگر» با مکث ۵۰ میلی‌ثانیه بین تلاش‌ها — مناسب خطاهای گذرا (قفل شلوغ، timeout شبکه‌ی کوتاه). اگر گام بعد از تمام تلاش‌ها شکست بخورد، `run()` exception را می‌گیرد و **جبران‌سازها را از آخر به اول** اجرا می‌کند: جبران‌سازیِ آخرین گامِ موفق اول اجرا می‌شود، تا اثر آن گام‌ها با ترتیب معکوس خنثی شود — این همان Saga است: به‌جای تراکنش ACID سراسری، هر گامِ غیرقابل‌بازگشت یک جبران‌ساز تعریف می‌کند.

نتیجه‌ی `run()` همیشه یک ساختار گزارش است: `['ok' => bool, 'done' => list<string>, 'failed' => ?string]`.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی فرایند چندگامی | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| همه در یک تراکنش DB | ACID کامل | گام‌های غیرDB (ایمیل، API) داخل تراکنش نمی‌گیرند؛ قفل طولانی | فقط برای گام‌های DB |
| Workflow + Compensation (Saga) | گام‌های ترکیبی DB/غیرDB؛ بازگشت منطقی | جبران‌ساز باید idempotent و کامل نوشته شود | انتخاب پیش‌فرض |
| صف پیام + worker (C-20) | durability، پاسخ فوری | زیرساخت؛ پیگیری وضعیت در فایل | برای فرایند سنگین/کند |
| کتابخانه‌ی BPMN/Orchestrator | dashboard، مدل بصری | وابستگی خارجی سنگین | رد شده |

مقایسه با State Machine (جدول §5): FSM «وضعیت فعلی یک موجودیت» را مدل می‌کند و پاسخ به «رویداد» است؛ Workflow «زنجیره‌ی گام‌ها برای رسیدن به هدف» است و اجرایش یک‌بار و رو به جلو است. FSM وضعیتِ میانی را در DB نگه می‌دارد؛ Workflow وضعیت را در `$ctx` حافظه‌ای نگه می‌دارد.

## 5. طراحی (Design)
| جنبه | State Machine (C-31) | Workflow (C-32) |
|---|---|---|
| سؤال | «در وضعیت X، رویداد E به کجا می‌رود؟» | «برای رسیدن به نتیجه، چه گام‌هایی به‌ترتیب؟» |
| عمر | طولانی: state در DB می‌ماند | کوتاه: یک اجرا، وضعیت در `$ctx` |
| ورودی | رویداد | زمینه‌ی آغازین (آرگومان‌ها) |
| شکست | RuntimeException در گذار نامعتبر | اجرای جبران‌سازها + گزارش `failed` |
| تکرار | هر رویداد مجدد | retry داخل گام، نه کل workflow |

```
run($ctx)
├─ foreach step:
│   ├─ condition($ctx) === false → skip (گزارش نمی‌آید در done)
│   └ـ runStep: تا retries+1 تلاش، مکث ۵۰ms؛ خطای نهایی → throw
├─ catch Throwable → failed = نام گام؛ جبران‌سازها از آخر به اول
│   └ـ خطای جبران‌ساز بلعیده می‌شود (جریان نمی‌شکند) — باید لاگ شود
└ـ return ['ok', 'done', 'failed']
```
تصمیم‌ها: (۱) `$ctx` by-reference است — گام‌ها می‌توانند بنویسند؛ ولی فقط داده‌ی میان‌گام، نه آبجکت‌های سنگین. (۲) ترتیب جبران‌سازها مستقل از ترتیب گام‌هاست: جبران‌سازها در همان جایی که گام ثبت می‌شود، کنارش ثبت می‌شوند و از انتها معکوس اجرا می‌شوند. (۳) خطای جبران‌ساز، جریان بقیه‌ی جبران‌سازها را نمی‌شکند (شبکه‌ی بازگشت باید کامل اجرا شود) ولی حتماً لاگ (سند C-08).

## 6. پیاده‌سازی (Implementation)
مثال پردازش سفارش سه‌گامی با retry و compensation — کد کامل:
```php
<?php
declare(strict_types=1);

namespace App\Order;

use Pure\State\Workflow;
use PDO;

final class ProcessOrderWorkflow
{
    public function __construct(private readonly PDO $pdo) {}

    public function build(int $orderId): Workflow
    {
        $pdo = $this->pdo;
        return (new Workflow())
            // گام ۱: رزرو موجودی (DB — خودش تراکنشی کوچک با Prepared)
            ->step('reserve', static function (array &$ctx) use ($pdo, $orderId): void {
                $st = $pdo->prepare('UPDATE stock SET reserved = reserved + 1 WHERE sku = ? AND available > 0');
                $st->execute([$ctx['sku']]);
                if ($st->rowCount() === 0) { throw new \RuntimeException('out of stock'); }
                $ctx['reserved'] = true;
            }, retries: 2)
            // گام ۲: کسر کیف پول (DB) — فقط اگر رزرو موفق بود
            ->step('charge', static function (array &$ctx) use ($pdo, $orderId): void {
                $st = $pdo->prepare('UPDATE wallet SET balance = balance - ? WHERE user_id = ? AND balance >= ?');
                $st->execute([$ctx['amount'], $ctx['userId'], $ctx['amount']]);
                if ($st->rowCount() === 0) { throw new \RuntimeException('insufficient funds'); }
                $ctx['charged'] = true;
            }, condition: static fn (array $ctx): bool => (bool) ($ctx['reserved'] ?? false), retries: 1)
            // گام ۳: ایمیل تأیید (غیرDB) — بدون تراکنش
            ->step('notify', static function (array &$ctx): void {
                // در این sandbox فقط ثبت می‌کنیم؛ در واقعیت Mailer سند C-17
                $ctx['notifiedAt'] = date(DATE_ATOM);
            }, condition: static fn (array $ctx): bool => (bool) ($ctx['charged'] ?? false))
            // جبران‌سازها — از آخر به اول اجرا می‌شوند:
            ->compensate(static function (array $ctx) use ($pdo, $orderId): void {
                if ($ctx['charged'] ?? false) {
                    $pdo->prepare('UPDATE wallet SET balance = balance + ? WHERE user_id = ?')
                        ->execute([$ctx['amount'], $ctx['userId']]); // برگشت پول
                }
            })
            ->compensate(static function (array $ctx) use ($pdo, $orderId): void {
                if ($ctx['reserved'] ?? false) {
                    $pdo->prepare('UPDATE stock SET reserved = reserved - 1 WHERE sku = ?')
                        ->execute([$ctx['sku']]); // آزادسازی موجودی
                }
            });
    }
}
// اجرا: $r = (new ProcessOrderWorkflow($pdo))->build(10)->run(['sku'=>'A1','amount'=>250000,'userId'=>7]);
```

## 7. مثال استفاده (Usage)
```bash
# فایل: examples/c32-workflow-demo.php
bin/php examples/c32-workflow-demo.php
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use Pure\State\Workflow;
$wf = (new Workflow())
    ->step('reserve', static function (array &$ctx): void {
        if (++$ctx['tries'] < 3) { throw new \RuntimeException('flaky'); } // ۲ بار خطای گذرا
        $ctx['reserved'] = true;
    }, retries: 3)
    ->step('fail', static function (array &$ctx): void { throw new \RuntimeException('boom'); })
    ->compensate(static function (array $ctx): void { echo 'compensate: reserve released', PHP_EOL; });
print_r($wf->run(['tries' => 0]));
```
خروجی انتظاری (گام reserve با retry موفق می‌شود، گام fail شکست می‌خورد و جبران‌ساز اجرا می‌شود):
```
compensate: reserve released
Array
(
    [ok] => 
    [done] => Array
        (
            [0] => reserve
        )

    [failed] => fail
)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Workflow حافظه‌ای و همگام است؛ اگر process بین گام‌ها بمیرد، وضعیت گم می‌شود — برای فرایندهای حیاتی از Queue ماندگار (سند C-20) یا Event Store (C-14) استفاده کنید.
- جبران‌ساز باید idempotent باشد: اگر خودش دوباره شکست بخورد، پیگیری دستی لازم است (الگوی جدول compensation_log).
- شرط گام فقط هنگام رسیدن به آن گام چک می‌شود؛ تغییر `$ctx` در گام قبلی، گام‌های بعدی را پرش می‌دهد — این را در طراحی ctx صریح کنید.
- مکث ثابت ۵۰ms است (بدون exponential backoff)؛ برای منابع پرمشغله، تعداد retry را محدود نگه دارید.
- `$ctx` آرایه است و type-safety ندارد؛ کلیدهای آن باید در کلاس builder مستند و ثابت باشند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (named arguments، union)
- [ ] اجراشدنی با bin/php
- [ ] امن (همه‌ی دسترسی DB با Prepared Statement؛ بدون eval/exec/shell_exec/system/passthru/proc_open/popen)
- [ ] اختصاصی: جبران‌سازها idempotent و با ترتیب معکوس نوشته شده‌اند
- [ ] اختصاصی: خطای جبران‌ساز جریان بازگشت را نمی‌شکند و لاگ می‌شود

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/workflow.php` — `Pure\State\Workflow`
- php.net: https://www.php.net/manual/en/function.usleep.php
- php.net: https://www.php.net/manual/en/class.throwable.php
- اسناد مرتبط: A-13 (Saga)، C-31 (StateMachine)، C-13 (Transaction)، C-20 (Queue)، C-08 (Logger)
