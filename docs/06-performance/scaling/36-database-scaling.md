# P-36 — Database Scaling

## 1. هدف (Purpose)
مقیاس‌پذیری لایه‌ی داده در PHP خالص: تفکیک خواندن/نوشتن (**Read Replica** با دو اتصال PDO جدا)، پایبندی تراکنش‌ها به Primary، و شاردینگ به‌صورت مفهومی — با یک لایه‌ی شفاف `ReadWriteConnection` که منطق کسب‌وکار را از توپولوژی DB جدا می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و scaffold `pdo-factory.php` — اجرا با `bin/php`
- MariaDB از گام ۲ environment-setup؛ سند C-12 (PDO Factory) و C-13 (Transaction Manager)

## 3. مفهوم (Concept)
- **Read/Write Splitting**: اکثر بار DB خواندن است؛ Primary برای write و خواندن‌های حساس، Replica(ها) برای خواندن‌های قابل‌تحمل تأخیر همگام‌سازی. در PDO این یعنی دو DSN جدا — کد باید بداند هر query به کدام می‌رود.
- **قواعد مسیریابی**: `SELECT` → replica؛ `INSERT/UPDATE/DELETE` + `SELECT ... FOR UPDATE` و هر خواندن داخل تراکنش باز → Primary. پیگیری تراکنش با یک پرچم در اتصالِ wrapper، نه بررسی متن query.
- **Replication Lag**: پس از write، خواندن فوری از replica ممکن است داده‌ی قدیم بدهد (read-your-own-writes) — حل: بعد از هر write، خواندن بعدی همان request را به Primary پین می‌کنیم (کوکی اتصال).
- **Sharding مفهومی**: تقسیم افقی داده بین چند DB بر اساس کلید (مثلاً `hash(user_id) % N`)؛ هر shard یک PDO جدا؛ بدون router هوشمند، فقط نگاشت ساده در کد — مفهومی است و برای مقیاس واقعی به بازطراحی queryهای cross-shard نیاز دارد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| راهبرد | سود | هزینه/ریسک | پیچیدگی |
|---|---|---|---|
| Index/Query tuning (C-14) | بیشترین سود اولیه | صفر زیرساختی | کم |
| Read Replica | توزیع بار خواندن | lag، دوبل اتصال | متوسط |
| Vertical DB (سرور بزرگ‌تر) | بدون تغییر کد | سقف، هزینه | کم |
| Sharding | سقف تقریباً باز | پیچیدگی query/جمع‌آوری | بالا |

مقایسه با جایگزین: ProxySQL/Proxy برای splitting خارج از سیاست Zero-Dependency است (ADR-0001)؛ splitting در لایه‌ی اپ با wrapper زیر شفافیت و کنترل کامل می‌دهد. Cache (C-20) مکمل است و پیش از replica باید سنجیده شود.

## 5. طراحی (Design)
- کلاس `ReadWriteConnection`: دو PDO تزریق‌شده (`write`، `read`)؛ متدهای `select()` (replica یا primary در صورت پین)، `statement()` (همیشه primary)، و `transaction(callable)` روی primary با پین تا پایان.
- **Transaction Pinning**: از شروع تراکنش تا commit، همه‌ی خواندن‌ها به Primary می‌روند — استثنای امن روی قاعده‌ی SELECT.
- API مشابه PDO (prepare/execute ساده‌شده) تا Repositoryها (C-15) بدون تغییر قابل مهاجرت باشند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Db;

/** اتصال دوگانه: write→Primary، read→Replica؛ با پین تراکنش به Primary */
final class ReadWriteConnection
{
    private bool $pinned = false;      // true = همه‌ی خواندن‌ها به Primary

    public function __construct(
        private readonly \PDO $write,  // Primary — INSERT/UPDATE/DELETE
        private readonly \PDO $read,   // Replica — SELECTهای قابل تحمل lag
    ) {}

    /** اتصال مناسب برای query جاری */
    private function pdoFor(string $sql): \PDO
    {
        $isSelect = str_starts_with(strtoupper(ltrim($sql)), 'SELECT');
        return ($isSelect && !$this->pinned) ? $this->read : $this->write;
    }

    /** خواندن چند ردیف — از replica مگر پین شده باشد */
    public function selectAll(string $sql, array $params = []): array
    {
        $st = $this->pdoFor($sql)->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** خواندن یک ردیف یا null */
    public function selectOne(string $sql, array $params = []): ?array
    {
        $rows = $this->selectAll($sql, $params);
        return $rows[0] ?? null;
    }

    /** نوشتن — همیشه primary؛ بازگشت تعداد ردیف متأثر */
    public function execute(string $sql, array $params = []): int
    {
        $st = $this->write->prepare($sql);
        $st->execute($params);
        $this->pinned = true; // read-your-own-writes: خواندن بعدی از primary
        return $st->rowCount();
    }

    /** اجرای callback در تراکنش primary — خواندن‌های داخلش پین می‌مانند */
    public function transaction(callable $fn): mixed
    {
        $this->write->beginTransaction();
        $this->pinned = true;
        try {
            $result = $fn($this);
            $this->write->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->write->rollBack();
            throw $e;
        } finally {
            $this->pinned = false; // بازگشت به مسیر عادی
        }
    }
}
```

## 7. مثال استفاده (Usage)
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/read-write-connection.php';
$cfg = ['host' => '127.0.0.1', 'port' => 3306, 'db' => 'app', 'user' => 'app', 'pass' => '...'];
$db = new Pure\Db\ReadWriteConnection(
    write: Pure\Db\PDOFactory::fromConfig($cfg),                    // Primary
    read:  Pure\Db\PDOFactory::fromConfig($cfg + ['port' => 3307]), // Replica — DSN/پورت جدا
);
$db->execute('UPDATE users SET seen = seen + 1 WHERE id = ?', [7]); // primary + پین
$me  = $db->selectOne('SELECT * FROM users WHERE id = ?', [7]);      // هنوز primary (lag-safe)
$all = $db->selectAll('SELECT id, name FROM users LIMIT 50');        // replica — بار سبک
```
خروجی انتظاری (نسبی — توزیع بار):
| query | مقصد | دلیل |
|---|---|---|
| UPDATE / INSERT / DELETE | Primary | منبع حقیقت |
| SELECT بعد از write (در همان request) | Primary | read-your-own-writes |
| SELECT داخل تراکنش | Primary | consistency تراکنش |
| SELECT عادی (فهرست، گزارش) | Replica | بار اصلی خواندن |

## 8. محدودیت‌ها و هشدارها (Limitations)
- lag واقعی بین primary و replica محیط‌به‌محیط متفاوت است؛ در sandbox با یک MariaDB، replica مفهومی است — کد باید آماده‌ی دو DSN باشد (environment-setup گام ۲).
- wrapper از queryهای متنوع PDO پشتیبانی نمی‌کند؛ نیازهای خاص (cursor، batch insert) باید متد مشخص اضافه کنند — متنی route نکنید.
- شاردینگ cross-shard (JOIN بین shardها) در این لایه پشتیبانی نمی‌شود — طراحی داده باید کلید shard را در queryها نگه دارد.
- در FPM اتصال‌ها per-request است؛ connection pool واقعی وجود ندارد — تعداد اتصال‌ها را در پیکربندی MariaDB در نظر بگیرید (P-33).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ routing بر اساس متن query جز تفکیک SELECT/نوشتن؛ تراکنش همیشه primary

## 10. منابع و ارجاعات (References)
- php.net — PDO Transactions: https://www.php.net/manual/en/pdo.transactions.php
- php.net — PDO::prepare: https://www.php.net/manual/en/pdo.prepare.php
- php.net — PDO::fetchAll: https://www.php.net/manual/en/pdostatement.fetchall.php
