# L-03 — PHP 8.4 در معماری: Property Hooks و Asymmetric Visibility

## 1. هدف (Purpose)
این سند دو ویژگی کلیدی PHP 8.4 — یعنی Property Hooks و Asymmetric Visibility (دید نامتقارن) — را به‌صورت کامل و در قالب یک کلاس مرجع `Money` مستند می‌کند: validation در لحظه‌ی خواندن/نوشتن، property مجازی (Virtual) و کنترل جداگانه‌ی دیدِ خواندن/نوشتن. همچنین الگوی ایمن سازگاری با PHP 8.2 (فایل جدا + require مشروط با `PHP_VERSION_ID`) و جدول «hooks یا getter/setter» را ارائه می‌دهد.

## 2. پیش‌نیازها (Prerequisites)
- برای اجرای بخش hooks: باینری PHP 8.4.x به‌صورت `bin/php` (نصب: سند 0-2، انتخاب نسخه).
- برای مسیر جایگزین: PHP ≥ 8.2 کافی است.
- خواندن L-01 §6.9 و §6.10 (نمونه‌های کوتاه) و `SECURITY-CHECKLIST.md` (لحاظ کنترل دسترسی).

## 3. مفهوم (Concept)
Property Hooks منطقِ دسترسی به property را از متدهای جداگانه به خودِ property منتقل می‌کند: hookهای `get` و `set` (و نیز در نسخه‌های بعدی احتمالاً hookهای بیشتر) در لحظه‌ی هر خواندن/نوشتن اجرا می‌شوند — حتی از داخل constructor. اگر یک property فقط `get` داشته باشد و هیچ مقدار backing ذخیره نکند، مجازی (Virtual) است و حافظه‌ای نگه نمی‌دارد؛ مثلاً `$amount` که همیشه از `$cents` محاسبه می‌شود.

Asymmetric Visibility دیدِ خواندن و نوشتن را جدا می‌کند: `public private(set)` یعنی همه می‌خوانند، فقط خود کلاس می‌نویسد. این دقیقاً همان قرارداد «خواندنی برای بیرون، تغییر فقط از مسیر متدهای دامنه» است که پیش‌تر با جفت public getter/private setter و ۶-۸ خط boilerplate ساخته می‌شد. دو ویژگی ترکیب می‌شوند: می‌توان `public private(set) int $cents { set => ...; }` نوشت و هم‌زمان کنترل دسترسی و validation داشت. برای درvariants پولی (مثبت بودن مقدار، اعتبار کد ارز) این یعنی «نقض ناوردای غیرممکن» در سطح زبان.

## 4. تحلیل گزینه‌ها (Trade-offs)

| سناریو | Property Hooks + Asymmetric | getter/setter کلاسیک | ملاک |
|---|---|---|---|
| validation/نرمال‌سازی در هر نوشتن | بهتر — در خود property، قابل‌فراموش‌شدن نیست | خوب ولی setterها ممکن است رد شوند | hooks |
| مقدار مشتق‌شده (derived) بدون ذخیره | بهتر — virtual get، حافظه صفر | getter ساده هم کافی است | hooks |
| خواندن عمومی/نوشتن خصوصی | بهتر — یک تعریف واحد | ۲ عضو + کامنت قرارداد | asymmetric |
| افکت جانبی سنگین (لاگ/رویداد) در نوشتن | ضعیف‌تر — hook باید سبک بماند | بهتر — متد Setters صریح | getter/setter |
| سازگاری با نسخه‌های قدیمی‌تر | نیاز 8.4 + فایل جدا | همه‌ی نسخه‌ها | getter/setter |
| قرارداد در interface | ممکن — interface هم می‌تواند hook declare کند | ممکن (abstract method) | برابر |

جایگزین کامل 8.2 در §6.2 نشان داده شده: همان ناوردایها با setter خصوصی حفظ می‌شود؛ هزینه‌اش boilerplate و امکان دورزدن از مسیر validation توسط توسعه‌دهنده‌ی ناآگاه است.

## 5. طراحی (Design)
```
Money (8.4)
├─ public private(set) int $cents      ← set-hook: منفی ممنوع
├─ public private(set) string $currency ← set-hook: نرمال‌سازی + الگوی ISO-4217
├─ public float $amount { get }         ← virtual: از cents محاسبه، بدون backing store
└─ add(Money): Money                    ← تغییرناپذیری عملیاتی: خروجی شیء جدید
```
تصمیم‌ها: (۱) وضعیت داخلی با `private(set)` بسته می‌شود؛ تغییر فقط با متدهای دامنه یا با شیء جدید. (۲) validation در set-hook تا «هر مسیر نوشتن» — حتی constructor و `clone` — از همان گید بگذرد. (۳) چون خطای سینتکس 8.4 در parse-time رخ می‌دهد، پیاده‌سازی hooks در فایل جداگانه و بارگذاری با `PHP_VERSION_ID >= 80400` انجام می‌شود؛ گاردِ درون‌فایلی کافی نیست. (۴) کلاس `Money` نهایی و بدون ارث‌بری — hooks قابل override بودن را برای نیاز آینده باز می‌گذاریم اما در این مخزن به سمت composition می‌رویم.

## 6. پیاده‌سازی (Implementation)

### 6.1) کلاس کامل با hooks — فقط PHP 8.4 (فایل: `money-hooks.php`)
```php
<?php declare(strict_types=1);
/** Money با Property Hooks و Asymmetric Visibility — فقط PHP 8.4+ (سند L-03) */
final class Money
{
    // دید نامتقارن: همه می‌خوانند، نوشتن فقط از درون کلاس + validation در لحظه‌ی نوشتن
    public private(set) int $cents {
        set (int $v) {
            if ($v < 0) { throw new \InvalidArgumentException('مقدار پول نمی‌تواند منفی باشد'); }
            $this->cents = $v;              // درون set-hook، انتساب مستقیم به backing store است (بدون بازگشت)
        }
    }
    public private(set) string $currency {
        set (string $v) {
            $v = strtoupper($v);            // نرمال‌سازی در لحظه‌ی نوشتن
            if (preg_match('/^[A-Z]{3}$/', $v) !== 1) {
                throw new \InvalidArgumentException('کد ارز باید ISO-4217 سه‌حرفی باشد');
            }
            $this->currency = $v;
        }
    }
    /** property مجازی: فقط get، بدون ذخیره — همیشه مشتق از cents */
    public float $amount { get => $this->cents / 100; }

    public function __construct(int $cents, string $currency = 'IRR') {
        $this->cents = $cents;              // hookها در constructor هم اجرا می‌شوند
        $this->currency = $currency;
    }
    /** عملیات دامنه به‌صورت تغییرناپذیر: خروجی شیء جدید */
    public function add(Money $other): Money {
        if ($other->currency !== $this->currency) {
            throw new \InvalidArgumentException('عدم تطابق ارز در جمع دو Money');
        }
        return new self($this->cents + $other->cents, $this->currency);
    }
}
```

### 6.2) جایگزین برای PHP 8.2 — همان ناوردایها با setter خصوصی (فایل: `money-82.php`)
```php
<?php declare(strict_types=1);
/** جایگزین کلاسیک — همان قرارداد بدون hooks (سند L-03 §6.2) */
final class Money
{
    private int $cents; private string $currency;
    public function __construct(int $cents, string $currency = 'IRR') {
        $this->setCents($cents); $this->setCurrency($currency);   // همان validation
    }
    public function getCents(): int { return $this->cents; }
    public function getAmount(): float { return $this->cents / 100; }
    private function setCents(int $v): void {
        if ($v < 0) { throw new \InvalidArgumentException('مقدار پول نمی‌تواند منفی باشد'); }
        $this->cents = $v;
    }
    private function setCurrency(string $v): void {
        $v = strtoupper($v);
        if (preg_match('/^[A-Z]{3}$/', $v) !== 1) { throw new \InvalidArgumentException('کد ارز نامعتبر'); }
        $this->currency = $v;
    }
    public function add(Money $o): Money {
        if ($o->currency !== $this->currency) { throw new \InvalidArgumentException('عدم تطابق ارز'); }
        return new self($this->cents + $o->cents, $this->currency);
    }
}
```

### 6.3) بارگذاری مشروط بر نسخه — فایل: `money.php`
```php
<?php declare(strict_types=1);
/** انتخاب پیاده‌سازی بر اساس نسخه — API برای مصرف‌کننده یکسان است */
if (PHP_VERSION_ID >= 80400) {
    require __DIR__ . '/money-hooks.php';    // hooks فقط با 8.4 — خطای parse در نسخه‌ی پایین‌تر
} else {
    require __DIR__ . '/money-82.php';       // همان رفتار با getter/setter
}
$m = new Money(1500);
$total = $m->add(new Money(500));
printf("cents=%d amount=%.2f\n", $total->getCents(), $total->getAmount());
```

## 7. مثال استفاده (Usage)
```bash
# هر سه فایل را کنار هم در /tmp/l03 ذخیره کنید (money.php، money-hooks.php، money-82.php)
bin/php /tmp/l03/money.php
# خروجی انتظاری (روی هر دو نسخه):
# cents=2000 amount=2.00

# اعتبارسنجی در لحظه‌ی نوشتن — روی 8.4:
bin/php -r 'require "/tmp/l03/money-hooks.php"; $m = new Money(-5);'
# PHP Fatal error:  Uncaught InvalidArgumentException: مقدار پول نمی‌تواند منفی باشد

# نوشتن از بیرون ممنوع (private(set)):
bin/php -r 'require "/tmp/l03/money-hooks.php"; $m = new Money(100); $m->cents = 200;'
# Uncaught Error: Cannot modify final property ... / property with private(set)

bin/php -r 'echo PHP_VERSION_ID >= 80400 ? "hooks: yes" : "hooks: no (fallback 8.2)", PHP_EOL;'
# hooks: yes
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- ⚠️ نیاز به PHP 8.4: کد hooks روی 8.2/8.3 حتی داخل `if` هم **خطای Syntax در parse-time** می‌دهد — الگوی صحیح فقط فایل جدا + require مشروط (§6.3) است.
- readonly با hooks و با `private(set)` جمع نمی‌شود؛ برای تغییرناپذیری کامل `final readonly class` بدون set-hook بگیرید (L-01 §6.6).
- hookهای سنگین (I/O، لاگ، dispatch رویداد) در هر خواندن/نوشتن اجرا می‌شوند — مخصوصاً در حلقه‌ها؛ منطق دامنه در متدها بماند.
- خواندن `$this->prop` داخل get-hook و نوشتن `$this->prop` داخل set-hook مستقیم به backing store می‌رود؛ برای فراخوانی بازگشتی باید آگاهانه طراحی کنید.
- property مجازی (فقط get بدون backing) قابل serialize ساده نیست و در var_dump با ساختار hooks نمایش داده می‌شود.
- serialize/clone روی propertyهای hookدار رفتار خاص دارند؛ قبل از cache/serialize کردن تست کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] کد 8.4 در فایل جدا با `PHP_VERSION_ID >= 80400` بارگذاری می‌شود (نه گارد درون‌فایلی)

## 10. منابع و ارجاعات (References)
- Property Hooks: https://www.php.net/manual/en/language.oop5.property-hooks.php
- Asymmetric Visibility: https://www.php.net/manual/en/language.oop5.asymmetric-visibility.php
- ویژگی‌های جدید 8.4: https://www.php.net/manual/en/migration84.new-features.php
- اعلام نسخه‌ی 8.4: https://www.php.net/releases/8.4/
- readonly properties: https://www.php.net/manual/en/language.oop5.properties.php
