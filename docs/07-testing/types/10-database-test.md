# T-10 — Database Test با SQLite

## 1. هدف (Purpose)
الگوی تست دیتابیس با ext `sqlite3` (چون `pdo_sqlite` در sandbox غایب است): schema setup و teardown به‌ازای هر تست، Seeder داده‌ی اولیه، و سناریوی Rollback — با SKIP شفاف اگر اکستنشن فعال نباشد.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-06
- scaffold های `pdo-factory.php` و `repository.php` برای خط تولید واقعی (MariaDB در ADR-0005)
- ext `sqlite3` یا در نبود آن فقط SKIP شفاف

## 3. مفهوم (Concept)
- **مزایا:** `:memory:` یعنی دیتابیس کامل در RAM، بدون نصب، هر تست یک دیتابیس تازه، سرعت فوق‌العاده، صفر پیکربندی.
- **محدودیت‌ها:** SQLite یک نویسنده‌ی هم‌زمان دارد (قفل سطح فایل)، dialect با MySQL/MariaDB متفاوت است (نوع‌ها، collation، برخی توابع)، و pragma هایی مثل `foreign_keys` به‌صورت پیش‌فرض خاموش‌اند — پس تست parity کامل MySQL نیست.
- **Setup/Teardown:** در `setUp` ساخت schema حداقلی + seeder؛ در `tearDown` فقط `close()` — با `:memory:` هیچ چیز روی دیسک نمی‌ماند.
- **Seeder:** متد کوچک با prepared statement که داده‌ی شناخته‌شده تزریق می‌کند تا assert ها deterministic باشند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| بستر تست | راه‌اندازی | سرعت | وفاداری به MySQL | sandbox |
|---|---|---|---|---|
| SQLite3 `:memory:` | صفر | بسیار زیاد | متوسط | بله |
| MariaDB واقعی | `setup-mariadb.sh` | متوسط | کامل | سنگین |
| Fake آرایه‌ای | صفر | زیاد | صفر — SQL تست نمی‌شود | بله |

**مقایسه با جایگزین:** MariaDB واقعی استاندارد طلایی parity است اما پاک‌سازی و پایداری CI را پرهزینه می‌کند؛ SQLite `:memory:` SQL واقعی را با هزینه‌ی تقریباً صفر می‌سنجد و برای منطق Repository بهترین تعادل است.

## 5. طراحی (Design)
- هر تست: `new SQLite3(':memory:')` + `enableExceptions(true)` تا خطاها استثنا شوند.
- `setUp`: CREATE TABLE → `seed()`؛ `tearDown`: `close()` و null.
- دو الگوی پاک‌سازی: «دیتابیس نو per test» (اینجا) و «Rollback» برای تست‌های پرحجم (سند T-06).

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use SQLite3;
use Pure\Testing\TestCase;

final class SqliteUserRepositoryTest extends TestCase
{
    private ?SQLite3 $db = null;

    protected function setUp(): void
    {
        if (!class_exists(SQLite3::class)) {
            $this->markTestSkipped('ext sqlite3 فعال نیست — php.ini را اصلاح کنید تا این تست اجرا شود');
        }
        $this->db = new SQLite3(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE)');
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db?->close();
        $this->db = null;
    }

    private function seed(): void
    {
        $insert = $this->db->prepare('INSERT INTO users (email) VALUES (:email)');
        foreach (['ali@example.com', 'sara@example.com'] as $email) {
            $insert->bindValue(':email', $email, SQLITE3_TEXT);
            $insert->execute();
        }
        $insert->close();
    }

    private function findIdByEmail(string $email): ?int
    {
        $statement = $this->db->prepare('SELECT id FROM users WHERE email = :email');
        $statement->bindValue(':email', $email, SQLITE3_TEXT);
        $result = $statement->execute();
        $id = $result->fetchArray(SQLITE3_ASSOC)['id'] ?? null;
        $result->finalize();
        $statement->close();
        return $id === null ? null : (int) $id;
    }

    public function testSeederInsertedTwoRows(): void
    {
        $this->assertSame(2, (int) $this->db->querySingle('SELECT COUNT(*) FROM users'));
    }

    public function testFindReturnsSeededUserOnly(): void
    {
        $this->assertNotNull($this->findIdByEmail('ali@example.com'));
        $this->assertNull($this->findIdByEmail('ghost@example.com'));
    }

    public function testRollbackDiscardsInsert(): void
    {
        $this->db->exec('BEGIN');
        $this->db->exec("INSERT INTO users (email) VALUES ('reza@example.com')");
        $this->db->exec('ROLLBACK');
        $this->assertNull($this->findIdByEmail('reza@example.com'));
    }
}
```

## 7. مثال استفاده (Usage)

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=SqliteUserRepositoryTest
```

خروجی انتظاری (با ext sqlite3):

```
PASS  SqliteUserRepositoryTest::testSeederInsertedTwoRows
PASS  SqliteUserRepositoryTest::testFindReturnsSeededUserOnly
PASS  SqliteUserRepositoryTest::testRollbackDiscardsInsert

3 passed, 0 failed, 0 skipped
```

بدون اکستنشن: سه خط `SKIP` با پیام «ext sqlite3 فعال نیست…» و کد خروج `0`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- رفتار هم‌زمانی MySQL (row lock) در SQLite شبیه‌سازی نمی‌شود؛ تست concurrency را با mutex scaffold جدا کنید.
- تفاوت dialect: `AUTO_INCREMENT` به‌جای `AUTOINCREMENT`، نوع‌های `DATETIME`، collation فارسی — کوئری‌های خاص MySQL را روی SQLite تست نکنید.
- `:memory:` با هر اتصال جدید گم می‌شود؛ دو `SQLite3` در یک تست یعنی دو دیتابیس جدا.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط ext هسته‌ی sqlite3)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — هیچ داده‌ی واقعی و هیچ دیسک اشتراکی درگیر نیست
- [ ] Setup/Teardown و Seeder کامل + SKIP شفاف بدون اکستنشن

## 10. منابع و ارجاعات (References)
- SQLite3 — https://www.php.net/manual/en/class.sqlite3.php
- SQLite3Stmt — https://www.php.net/manual/en/class.sqlite3stmt.php
- SQLite3Result — https://www.php.net/manual/en/class.sqlite3result.php
