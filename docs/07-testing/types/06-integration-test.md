# T-06 — Integration Test

## 1. هدف (Purpose)
تست تعامل چند کلاس با هم: یک Repository کوچک روی دیتابیس SQLite in-memory ساخته و رفتار insert/find/unique و Transaction Rollback را می‌سنجیم؛ بدون pdo_sqlite با پیام SKIP شفاف اجرا حذف می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-05
- scaffold های `pdo-factory.php` و `repository.php` (برای اتصال به DB واقعی در CI)
- در sandbox: `pdo_sqlite` غایب است → تست با `markTestSkipped` شفاف حذف می‌شود (جایگزین سند T-10 با ext sqlite3)

## 3. مفهوم (Concept)
- Integration Test مرزهای بین ماژول‌ها را می‌سنجد: این‌جا «Repository ↔ PDO ↔ SQLite».
- `sqlite::memory:` یک دیتابیس کامل در RAM است: هر اتصال = یک دیتابیس تازه و ایزوله؛ teardown یعنی فقط بستن اتصال.
- الگوی پاک‌سازی با **Transaction Rollback**: `beginTransaction → کارها → rollBack` — سریع‌تر از حذف ردیف‌ها و بدون دست‌زدن به schema.
- SKIP باید **علت و راه‌حل** را بگوید، نه فقط «skip شد» — این شرط «شفاف» است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی پاک‌سازی | سرعت | ایزولاسیون | ریسک |
|---|---|---|---|
| Transaction Rollback | بسیار سریع | کامل | تستِ خودِ تراکنش ممکن نیست |
| DROP/CREATE در setUp | متوسط | کامل | کند با schema بزرگ |
| DELETE FROM همه‌ی جدول‌ها | متوسط | متوسط | فراموش‌کردن جدولی |
| در-memory per test | بسیار سریع | کامل | تفاوت dialect با MySQL |

**مقایسه با جایگزین:** MariaDB واقعی (scaffold `setup-mariadb.sh`) وفاداری SQL بالاتری دارد اما راه‌اندازی و پاک‌سازی سنگین است؛ SQLite in-memory برای تست منطق Repository بهترین نسبت سرعت/ایزولاسیون را دارد.

## 5. طراحی (Design)
- متد کمکی `requireSqlitePdo()`: چک درایور، ساخت PDO با `ERRMODE_EXCEPTION`.
- `setUp` هر بار اتصال تازه + schema حداقلی؛ `tearDown` فقط `$pdo = null`.
- Repository کوچک در خود فایل تست تعریف می‌شود تا سند خودبسنده باشد.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use PDO;
use PDOException;
use Pure\Testing\TestCase;

final class UserRepositoryIntegrationTest extends TestCase
{
    private ?PDO $pdo = null;

    private function requireSqlitePdo(): PDO
    {
        if (!class_exists(PDO::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite نصب نیست — پسوند را فعال کنید یا سند T-10 (ext sqlite3) را ببینید');
        }
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    protected function setUp(): void
    {
        $this->pdo = $this->requireSqlitePdo();
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE NOT NULL)');
    }

    protected function tearDown(): void
    {
        $this->pdo = null; // اتصال in-memory با نابودی، دیتابیس هم از بین می‌رود
    }

    private function insertUser(string $email): int
    {
        $statement = $this->pdo->prepare('INSERT INTO users (email) VALUES (:email)');
        $statement->execute([':email' => $email]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testInsertThenFindReturnsSameEmail(): void
    {
        $id = $this->insertUser('ali@example.com');
        $row = $this->pdo->query('SELECT email FROM users WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row);
        $this->assertSame('ali@example.com', (string) $row['email']);
    }

    public function testUniqueEmailIsRejected(): void
    {
        $this->insertUser('sara@example.com');
        $this->assertThrows(fn (): int => $this->insertUser('sara@example.com'), PDOException::class);
    }

    public function testTransactionRollbackDiscardsInsert(): void
    {
        $this->pdo->beginTransaction();
        $this->insertUser('reza@example.com');
        $this->pdo->rollBack();
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $this->assertSame(0, $count);
    }
}
```

## 7. مثال استفاده (Usage)

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=UserRepositoryIntegrationTest
```

خروجی انتظاری در sandbox (بدون pdo_sqlite):

```
SKIP  UserRepositoryIntegrationTest::testInsertThenFindReturnsSameEmail  (pdo_sqlite نصب نیست — پسوند را فعال کنید یا سند T-10 (ext sqlite3) را ببینید)
SKIP  UserRepositoryIntegrationTest::testUniqueEmailIsRejected  (...)
SKIP  UserRepositoryIntegrationTest::testTransactionRollbackDiscardsInsert  (...)

0 passed, 0 failed, 3 skipped
```

در محیطی با pdo_sqlite: سه خط `PASS` و کد خروج `0`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- SQLite با MySQL در نوع‌ها، collation و برخی دستورات SQL تفاوت دارد — تست parity واقعی نیست (سند T-10).
- رشته‌ی اتصال in-memory به‌ازای هر اتصال جدا است؛ دو `$pdo` یک «دیتابیس» نیستند.
- تست‌هایی که خودِ commit/rollback را می‌سنجند با این الگوی پاک‌سازی قابل نوشتن نیستند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط pdo_mysql/sqlite در زمان اجرا)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — هیچ اتصال به DB واقعی/سرور بیرونی ندارد
- [ ] SKIP شفاف با علت و راه‌حل هنگام غیبت pdo_sqlite

## 10. منابع و ارجاعات (References)
- PDO — https://www.php.net/manual/en/class.pdo.php
- Transactions — https://www.php.net/manual/en/pdo.transactions.php
- PDO::getAvailableDrivers — https://www.php.net/manual/en/pdo.getavailabledrivers.php
