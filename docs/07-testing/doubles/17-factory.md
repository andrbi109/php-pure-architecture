# T-17 — Factory

## 1. هدف (Purpose)
تولید دسته‌ای Entity با «داده تصادفی اما قطعی (Deterministic)»: با Seed کنترل‌شده هر اجرا خروجی یکسان می‌دهد، پس شکست تست قابل بازتولید است. Factory روی Builder (T-16) سوار می‌شود و سه قابلیت اضافه می‌کند: داده تصادفی، Sequence شماره‌دار، و Relationship بین Entity ها.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- سند T-16 (Test Data Builder) و T-19 (تزریق مولد تصادفی)
- ممنوعیت `mt_srand` و `rand` در تست: قطعیت فقط با مولد دستی seedable

## 3. مفهوم (Concept)
توابع تصادفی جهانی (`mt_srand`، `random_int`) در تست دو مشکل دارند: seed سراسری بین تست‌ها نشتی می‌کند و `random_int` اصلاً seed نمی‌پذیرد. راه‌حل «مولد دستی»: یک LCG ساده با state داخل شیء که با seed اولیه کاملاً تکرارپذیر است. Factory این مولد را تزریق می‌گیرد و با Sequence (`user1@...`) یکتایی می‌سازد و با Relationship (پست‌های هر کاربر) ساختارهای وابسته را یک‌جا تولید می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | قطعیت | یکتایی داده | کیفیت آماری |
|---|---|---|---|
| مولد دستی LCG + seed | کامل | با Sequence | برای تست کافی (نه رمزنگاری) |
| `mt_srand` سراسری | با نشتی بین تست‌ها | کم | متوسط |
| `random_int` واقعی | صفر (غیرقطعی) | با uniqid | بالا |

مقایسه با جایگزین: `random_bytes`/`random_int` برای تولید و امنیت درست است (سند S-21) اما برای تست قطعی نامناسب است؛ LCG سبک هیچ ادعای امنیتی ندارد و دقیقاً برای همین فقط در تست به‌کار می‌رود.

## 5. طراحی (Design)
- `SeededRandom`: LCG داخل شیء با `next()/intBetween()/pick()`؛ state خصوصی پس هیچ نشتی بین تست‌ها نیست.
- `UserFactory`: نگه‌داری `seq` برای ایمیل‌های یکتا؛ `make()` ادغام override ها؛ `makeWithPosts()` رابطه یک‌به‌چند با تعداد تصادفی ۰ تا ۲.
- تست قطعیت: دو Factory با seed یکسان باید خروجی کاملاً یکسان بدهند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/T17UserFactoryTest.php — Factory با Seed کنترل‌شده (سند T-17)
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Testing\TestCase;

/** مولد دستی seedable — mt_srand/random_int در تست قطعی ممنوع */
final class SeededRandom
{
    public function __construct(private int $state) {}
    public function next(): int
    {
        $this->state = ($this->state * 1103515245 + 12345) & 0x7FFFFFFF; // LCG سبک
        return $this->state;
    }
    public function intBetween(int $min, int $max): int
    { return $min + $this->next() % max(1, $max - $min + 1); }
    /** @param list<mixed> $items */
    public function pick(array $items): mixed { return $items[$this->next() % count($items)]; }
}

/** Factory: داده تصادفی قطعی + Sequence + Relationship */
final class UserFactory
{
    private int $seq = 0;
    public function __construct(private readonly SeededRandom $rng) {}

    /** @param array<string, mixed> $overrides */
    public function make(array $overrides = []): array
    {
        $this->seq++;
        return [
            'id'    => 'u-' . $this->seq,
            'name'  => 'کاربر ' . $this->seq,
            'email' => 'user' . $this->seq . '@example.test', // Sequence یکتا
            'age'   => $this->rng->intBetween(18, 60),        // تصادفی قطعی
        ] + $overrides;
    }
    /** رابطه (Relationship): هر کاربر ۰ تا ۲ پست دارد */
    public function makeWithPosts(array $overrides = []): array
    {
        $user = $this->make($overrides);
        $user['posts'] = [];
        foreach (range(1, $this->rng->intBetween(0, 2)) as $i) {
            $user['posts'][] = [
                'id'      => 'p-' . $i,
                'user_id' => $user['id'], // کلید خارجی همیشه صحیح
                'title'   => $this->rng->pick(['سلام', 'یادداشت', 'گزارش']),
            ];
        }
        return $user;
    }
}

final class UserFactoryTest extends TestCase
{
    public function testSameSeedProducesIdenticalData(): void
    {
        $a = (new UserFactory(new SeededRandom(123)))->makeWithPosts();
        $b = (new UserFactory(new SeededRandom(123)))->makeWithPosts();
        $this->assertSame($a, $b, 'seed یکسان باید خروجی یکسان بدهد');
    }
    public function testSequenceEmailsAreUnique(): void
    {
        $f = new UserFactory(new SeededRandom(7));
        $emails = [$f->make()['email'], $f->make()['email'], $f->make()['email']];
        $this->assertCount(3, array_unique($emails));
    }
    public function testRelationshipPostsBelongToUser(): void
    {
        $u = (new UserFactory(new SeededRandom(9)))->makeWithPosts(['name' => 'سارا']);
        $this->assertArrayHasKey('posts', $u);
        $this->assertTrue(count($u['posts']) <= 2);
        foreach ($u['posts'] as $p) { $this->assertSame($u['id'], $p['user_id']); }
    }
}
```

## 7. مثال استفاده (Usage)
فایل را در `tests/testing/` ذخیره کنید:

```bash
bin/php scripts/test-runner.php tests/testing
```

خروجی انتظاری:

```
== UserFactoryTest
  PASS testSameSeedProducesIdenticalData
  PASS testSequenceEmailsAreUnique
  PASS testRelationshipPostsBelongToUser
--------------------------------------------------
Tests: 3 | Passed: 3 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- LCG توزیع آماری ضعیفی دارد؛ برای مقادیر مرزی مولد دیگری با کیفیت بالاتر بنویسید.
- اگر Factory دو بار `rng` را با ترتیب متفاوت صدا بزند، خروجی seed یکسان هم متفاوت می‌شود؛ ترتیب فراخوانی را ثابت نگه دارید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] خروجی با seed ثابت در هر اجرا بازتولیدپذیر است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.random-int.php
- https://www.php.net/manual/en/language.operators.arithmetic.php
