# C-17 — Seeder

## 1. هدف (Purpose)
پر کردن داده‌ی اولیه‌ی ضروری (کاربر مدیریتی، تنظیمات پایه، داده‌ی مرجع) به‌صورت تکرارپذیر و Idempotent: اجرای چندباره‌ی seeder هیچ ردیف تکراری نمی‌سازد و seederهای وابسته به‌ترتیب درستی اجرا می‌شوند. پیاده‌سازی مرجع الگو: ترکیب `scaffolds/repository.php` (insert) و `scaffolds/migrator.php` (سبک ردیابی)؛ کد کامل در §6.

## 2. پیش‌نیازها (Prerequisites)
- سند C-12 (اتصال PDO) و سند C-16 (مهاجرت‌ها قبل از seeder اجرا شده باشند).
- کپی `scaffolds/repository.php` و `scaffolds/transaction-manager.php` در `src/Pure/Db/`.
- sandbox: MariaDB کاربر-فضا با `scripts/mariadb-start.sh`.

## 3. مفهوم (Concept)
سه قاعده برای seeder در این معماری:
1. **Idempotency با چک قبل از insert**: هر seeder قبل از نوشتن، وجود رکورد را می‌سنجد (`exists` بر کلید طبیعی مثل `email` یا `code`)؛ اگر موجود بود با پیام `skip` رد می‌شود. به این ترتیب اجرای دوباره بی‌ضرر است.
2. **وابستگی صریح**: seeder وابسته، خودش seederهای پیش‌نیاز را قبل از اجرای بدنه صدا می‌زند (درون همان تراکنش‌سازی یا با chک idempotent) — بدون کاوش خودکار پوشه.
3. **تراکنش واحد**: بدنه‌ی هر seeder در `TransactionManager::transaction` اجرا می‌شود تا داده‌ی نیمه‌راه نماند (سند C-13).

تفکیک مهم: seeder «داده» است نه «ساختار»؛ ساختار با Migrator (سند C-16) و داده با Seeder — هرگز در seeder جدول نسازید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم |
|---|---|---|---|
| چک قبل از insert (exists) | ساده؛ بدون schema اضافه | دو چک هم‌زمان → race | انتخاب (ادمین تک‌فرآیندی) |
| جدول seeded_seederها | وضعیت صریح؛ مثل migrations | schema اضافه؛ همگام‌سازی با کد | برای seed سنگین |
| `INSERT … ON DUPLICATE KEY` | اتمی | مقادیر موجود را بی‌سروصدا بازنویسی می‌کند | رد برای seed مرجع |
| wipe + reseed | محیط تمیز | حذف داده‌ی واقعی | فقط در محیط تست |

مقایسه با جایگزین کل: Faker/factory کتابخانه‌ای برای داده‌ی تصادفی تست عالی است ولی وابستگی خارجی است (ADR-0001)؛ seeder ما داده‌ی «اولیه‌ی قطعی» را هدف دارد و داده‌ی تصادفی تست را با PHP خام می‌سازیم.

## 5. طراحی (Design)
```
bin/seed (CLI)
 └─ SeederRunner->run()
     ├─ AdminUserSeeder::run(pdo, tm)
     │    ├─ depends(): []            ← بدون پیش‌نیاز
     │    └─ exists(email=admin@…) ? skip : INSERT داخل تراکنش
     ├─ DefaultSettingsSeeder::run(pdo, tm)
     │    ├─ depends(): [] 
     │    └─ برای هر کلید: EXISTS(code=…) ? skip : INSERT
     └─ DemoProjectSeeder::run(pdo, tm)
          ├─ depends(): [AdminUserSeeder::class]  ← صریح
          └─ به admin موجود ارجاع می‌دهد
```
تصمیم‌ها: (۱) قرارداد seeder = interface با `name/depends/run`. (۲) خروجی هر اجرا `[ok|skip|fail]` برای لاگ CLI. (۳) در sandbox idempotency با کلید UNIQUE طبیعی انجام می‌شود نه جدول جداگانه.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Db;

/** قرارداد seeder — هر seeder باید idempotent باشد */
interface Seeder
{
    public function name(): string;
    /** @return list<class-string<Seeder>> کلاس‌های پیش‌نیاز */
    public function depends(): array;
    /** @return string یکی از ok|skip|fail */
    public function run(\PDO $pdo, TransactionManager $tm): string;
}

final class SeederRunner
{
    /** @param list<Seeder> $seeders */
    public function __construct(
        private readonly \PDO $pdo,
        private readonly TransactionManager $tm,
        private readonly array $seeders,
    ) {}

    /** ترتیب: depends() هر seeder قبل از بدنه‌اش اجرا می‌شود */
    public function run(): void
    {
        foreach ($this->seeders as $s) {
            foreach ($s->depends() as $d) {
                if (!in_array($d, $this->seeders, true)) {
                    throw new \LogicException("missing dependency: {$d}");
                }
            }
            $status = $s->run($this->pdo, $this->tm);
            echo $s->name(), " => ", $status, "\n";
        }
    }
}

/** Seeder نمونه: کاربر مدیریتی — چک قبل از insert */
final class AdminUserSeeder implements Seeder
{
    public function name(): string { return 'admin_user'; }
    public function depends(): array { return []; }

    public function run(\PDO $pdo, TransactionManager $tm): string
    {
        return $tm->transaction(function () use ($pdo) {
            $chk = $pdo->prepare('SELECT COUNT(*) AS c FROM users WHERE email = ?');
            $chk->execute(['admin@example.local']);
            if ((int) $chk->fetch()['c'] > 0) { return 'skip'; } // idempotency
            $ins = $pdo->prepare(
                'INSERT INTO users (email, name, status) VALUES (?, ?, ?)');
            $ins->execute(['admin@example.local', 'مدیر سیستم', 'active']);
            return 'ok';
        });
    }
}
```

Runner در CLI (`bin/seed`)، با اتصال از `PDOFactory` و whitelist صریح فهرست seederها:

```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use Pure\Db\PDOFactory; use Pure\Db\TransactionManager; use Pure\Db\SeederRunner;

$pdo = PDOFactory::mariadbViaSocket(['socket' => 'run/mariadb/mariadb.sock', 'database' => 'app']);
$tm  = new TransactionManager($pdo);
(new SeederRunner($pdo, $tm, [
    new App\Seed\AdminUserSeeder(),
    new App\Seed\DefaultSettingsSeeder(),  // مثل بالا با چک EXISTS روی code
]))->run();
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/seed
bin/php bin/seed   # اجرای دوباره
```
خروجی انتظاری اجرای اول: `admin_user => ok` و `default_settings => ok`. اجرای دوم: `admin_user => skip` و `default_settings => skip` — یعنی idempotency کار می‌کند و هیچ ردیف تکراری ساخته نشده است. بررسی با `bin/php -r '…SELECT COUNT(*) FROM users…'` باید همان تعداد قبل را نشان دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- چک-سپس-درج اتمی نیست؛ اگر دو فرآیند هم‌زمان seed کنند، کلید UNIQUE دیتابیس است که نجات می‌دهد — پس ستون‌های کلیدی seed حتماً UNIQUE باشند.
- رمز کاربر ادمین هرگز داخل کد/مخزن نمی‌آید: از env یا تولید در اولین اجرا با `random_bytes` و هش `password_hash` (سند S-43).
- در sandbox پردازش MariaDB هر نشست دوباره استارت می‌شود (datadir ماندگار)؛ seed فقط یک‌بار مؤثر است و اجرای دوباره skip می‌شود.
- SQLite با PDO در sandbox نیست (سند C-12 §8)؛ برای تست سریع از MariaDB کاربر-فضا استفاده کنید.
- امنیت: همه‌ی کوئری‌ها prepared؛ هیچ ورودی CLI به SQL نمی‌رسد؛ توابع ممنوع استفاده نشده‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (prepared statements + هش رمز؛ بدون Secret در مخزن)
- [ ] Idempotent: اجرای دوباره فقط skip تولید می‌کند

## 10. منابع و ارجاعات (References)
- php.net/manual/function.password-hash.php — رمز امن برای کاربر seed
- php.net/manual/pdo.prepared-statements.php — چک وجود و درج امن
- php.net/manual/language.enumerations.php — اگر وضعیت seeder با enum مدل شود
- `scaffolds/repository.php` و `scaffolds/transaction-manager.php` — اجزای مصرف‌شده
- سند C-13 (تراکنش)، سند C-16 (ترتیب migrate → seed)
