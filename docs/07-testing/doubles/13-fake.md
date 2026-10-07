# T-13 — Fake

## 1. هدف (Purpose)
ساخت «پیاده‌سازی واقعی سبک‌وزن» (InMemoryRepository) به‌جای وابستگی سنگین (PDORepository) تا تست‌های منطق کسب‌وکار بدون دیتابیس، سریع و قطعی اجرا شوند. Fake برخلاف Mock رفتار را شبیه‌سازی می‌کند نه تعامل را؛ یعنی کد سرویس واقعاً اجرا و وضعیت در حافظه نگه‌داری می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و اجرای تست با Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- آشنایی با EntityRepository (سند C-15) در `scaffolds/repository.php`
- الگوی Interface Extraction: قرارداد مشترک برای همه پیاده‌سازی‌ها

## 3. مفهوم (Concept)
Fake همان قرارداد کلاس اصلی را پیاده می‌کند اما داده را در آرایه نگه می‌دارد. تفاوت با Stub (خروجی ثابت) و Dummy (کاملاً بی‌اثر): Fake وضعیت دارد و CRUD واقعی ارائه می‌دهد. با یک Contract Test مشترک، هر دو پیاده‌سازی (PDO و InMemory) تست می‌شوند تا رفتارشان همیشه هم‌ارز بماند و جایگزینی در تست بی‌خطر باشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | سرعت | قطعیت | وفاداری به SQL | هزینه نگهداری |
|---|---|---|---|---|
| Fake در حافظه | بسیار سریع | قطعی | فقط CRUD ساده | متوسط |
| SQLite :memory: | سریع | بالا | بالا (JOIN، ترتیب) | کم |
| دیتابیس واقعی | کند | متغیر | کامل | زیاد |

مقایسه با جایگزین: اگر منطق به کوئری پیچیده وابسته است، Fake رفتار SQL (UNIQUE، ORDER BY) را بازسازی نمی‌کند و SQLite in-memory گزینه وفادارتری است؛ اما Fake صفر وابستگی دارد. ترکیب توصیه‌شده: Fake برای Unit، SQLite برای Integration.

## 5. طراحی (Design)
- قرارداد `UserRepositoryContract` با `save/find`؛ سرویس‌ها فقط به قرارداد وابسته‌اند، نه به کلاس PDO.
- پیاده‌سازی ۱: `InMemoryUserRepository` (Fake). پیاده‌سازی ۲: `PDOUserRepository` (سبک‌شده روی PDO).
- Provider `implementations()` همه پیاده‌سازی‌ها را می‌دهد؛ اگر درایور sqlite نبود فقط Fake اجرا می‌شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/T13FakeRepositoryTest.php — Fake + Contract Test (سند T-13)
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Testing\TestCase;

interface UserRepositoryContract
{
    public function save(array $user): string; // $user: ['id', 'name', 'email']
    public function find(string $id): ?array;
}

/** پیاده‌سازی ۱: Fake — واقعی سبک، داده فقط در آرایه */
final class InMemoryUserRepository implements UserRepositoryContract
{
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    public function save(array $user): string
    {
        $id = $user['id'] ?? 'u-' . (count($this->rows) + 1);
        $this->rows[$id] = ['id' => $id] + $user;
        return $id;
    }
    public function find(string $id): ?array { return $this->rows[$id] ?? null; }
}

/** پیاده‌سازی ۲: نسخه PDO (سبک‌شده برای مقایسه قرارداد) */
final class PDOUserRepository implements UserRepositoryContract
{
    public function __construct(private readonly \PDO $pdo) {}

    public function save(array $user): string
    {
        $stmt = $this->pdo->prepare('INSERT INTO users(id, name, email) VALUES (?, ?, ?)');
        $stmt->execute([$user['id'], $user['name'], $user['email']]);
        return (string) $user['id'];
    }
    public function find(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, email FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}

/** تست مشترک قرارداد: هر test روی همه پیاده‌سازی‌ها اجرا می‌شود */
final class UserRepositoryContractTest extends TestCase
{
    /** @return iterable<string, UserRepositoryContract> */
    private function implementations(): iterable
    {
        yield 'fake' => new InMemoryUserRepository();
        if (in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->exec('CREATE TABLE users(id TEXT PRIMARY KEY, name TEXT, email TEXT)');
            yield 'pdo-sqlite' => new PDOUserRepository($pdo);
        }
    }

    public function testSaveThenFindReturnsSameUser(): void
    {
        foreach ($this->implementations() as $label => $repo) {
            $id = $repo->save(['id' => 'u-1', 'name' => 'سارا', 'email' => 'sara@example.com']);
            $user = $repo->find($id);
            $this->assertNotNull($user, $label);
            $this->assertSame('سارا', $user['name'], $label);
        }
    }

    public function testFindUnknownIdReturnsNull(): void
    {
        foreach ($this->implementations() as $repo) {
            $this->assertNull($repo->find('nope'));
        }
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
== UserRepositoryContractTest
  PASS testSaveThenFindReturnsSameUser
  PASS testFindUnknownIdReturnsNull
--------------------------------------------------
Tests: 2 | Passed: 2 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Fake محدودیت UNIQUE، ترتیب ردیف‌ها و کوئری پیچیده را شبیه‌سازی نمی‌کند؛ ادعای «هم‌ارز کامل SQL» نکنید.
- تغییر قرارداد باید هر دو پیاده‌سازی را هم‌زمان درگیر کند؛ در غیر این صورت Contract Test قرمز می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] Contract Test روی همه پیاده‌سازی‌ها اجرا می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/language.oop5.interfaces.php
- https://www.php.net/manual/en/book.pdo.php
