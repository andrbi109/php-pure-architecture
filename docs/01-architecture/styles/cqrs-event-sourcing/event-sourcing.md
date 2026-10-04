# A-07 — معماری Event Sourcing

## 1. هدف (Purpose)
ذخیره‌ی رویداد به‌جای وضعیت: هر تغییر دامنه به‌صورت رویدادِ تغییرناپذیر در Event Store ثبت می‌شود و «وضعیت فعلی» صرفاً حاصل بازپخش (Replay) رویدادهاست. هدف این سند پیاده‌سازی Event Store دستی با PDO — هم‌راستا با `scaffolds/event-store.php` و جدول `events(aggregate_id, version, type, payload, recorded_at)` — به‌همراه بازسازی وضعیت با `applyEvent`، Projection برای Read Model و Snapshot برای عملکرد، در سناریوی سفارش‌های فروشگاه کوچک (Order/Stock) و فقط با PHP خالص.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با pdo_mysql متصل به MariaDB کاربر-فضا (پورت 13306) یا بک‌اند SQLite3.
- مطالعه‌ی `scaffolds/event-store.php` (`Pure\Bus\EventStore`)، `scaffolds/pdo-factory.php` (`Pure\Db\PDOFactory`) و `scaffolds/ulid.php`.
- اجرای همه‌ی نمونه‌ها فقط با `bin/php`.

## 3. مفهوم (Concept)
- **رویداد دامنه:** واقعیتِ رخ‌داده و تغییرناپذیر؛ «OrderPlaced» یا «StockReserved» با payload به‌صورت JSON.
- **Event Store:** دفتر ثبت ترتیبی رویدادها؛ کلید یکتا روی `(aggregate_id, version)` ترتیب بازپخش را تضمین می‌کند.
- **بازپخش (Replay):** وضعیت Aggregate از اعمال ترتیبی رویدادها با `applyEvent` ساخته می‌شود؛ هیچ setter وضعیتی وجود ندارد.
- **Projection و Snapshot:** Projection رویدادها را به Read Model بهینه‌ی Query (سمت «خواندن» CQRS) تبدیل می‌کند؛ Snapshot وضعیت در یک نسخه را نگه می‌دارد تا بازپخش از آن ادامه یابد و هزینه می‌کاهد.
- **Optimistic Concurrency:** هر append با `expectedVersion` انجام می‌شود؛ نخواندنِ انتظار یعنی تعارض همزمانی و مردودشدن نوشتن.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| CRUD با وضعیت فعلی | سادگی؛ کوئری مستقیم روی جدول | تاریخچه گم می‌شود؛ اشکال‌زدایی سخت | منطق ساده بدون نیاز به حسابرسی |
| Event Sourcing خالص | حسابرسی کامل، Time-Travel، بازپخش | پیچیدگی و نیاز به Projection | سفارش/انبار با نیاز به ردیابی و گزارش |
| Event Sourcing + Snapshot | بازپخش سریع در جریان‌های بلند | جدول و منطق اضافه برای Snapshot | Aggregate با صدها رویداد |
| CRUD + جدول Audit | حداقل تغییر در کد موجود | دو منبع حقیقت؛ احتمال ناهماهنگی | وقتی فقط «گزارش» لازم است نه بازسازی |

مقایسه‌ی صریح با جایگزین نزدیک: نزدیک‌ترین جایگزین «CRUD + جدول Audit» است؛ در Audit جدول اصلی منبع حقیقت می‌ماند و لاگ صرفاً گزارش است، اما در Event Sourcing خودِ رویدادها منبع حقیقت‌اند و وضعیت از آن‌ها مشتق می‌شود. اگر بازسازی وضعیت، سفر در زمان یا CQRS لازم است، Event Sourcing برتری قطعی دارد؛ در غیر این صورت CRUD ساده‌تر و کافی است.

## 5. طراحی (Design)
```
        ترکیب CQRS + Event Sourcing — دو مسیرِ جدا برای نوشتن و خواندن
┌────────┐ Command ┌────────────────┐ append(expectedVersion) ┌──────────────┐
│ Client │────────▶│ OrderAggregate │────────────────────────▶│ events (PDO) │
└────────┘         │  (applyEvent)  │                         └──────┬───────┘
                   └───────▲────────┘                                │ خوراک Projection
                           │ replay                                  ▼
                   ┌───────┴────────┐                         ┌──────────────┐
                   │ SnapshotStore  │                         │  Projection  │──▶ orders_read
                   └────────────────┘                         └──────────────┘
```
ساختار فایل/کلاس:
- `src/Ordering/EventStore.php` — append/load/latestVersion با PDO و فقط Prepared Statement.
- `src/Ordering/OrderAggregate.php` — بازپخش با applyEvent (match) و تولید رویداد در متدهای فرمان.
- `src/Ordering/OrderProjection.php` — ساخت و به‌روزرسانی Read Model (جدول orders_read).
- `src/Ordering/OrderSnapshotStore.php` — ذخیره/بازیابی Snapshot برای کوتاه‌کردن زنجیره‌ی بازپخش.
تصمیمات کلیدی:
1. payload فقط JSON معتبر؛ type رشته‌ی قراردادی ثابت (OrderPlaced، ItemAdded، ItemRemoved).
2. version تک‌افزایشی از ۰؛ append اتمی با شرط NOT EXISTS تا تعارض همزمانی تشخیص داده شود.
3. Projection مستقل از Write Model است؛ اصل CQRS حفظ می‌شود و Snapshot هر ۵ رویداد نوشته می‌شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

// Event Store دستی روی جدول events — مرجع: scaffolds/event-store.php
final class EventStore
{
    public function __construct(private \PDO $pdo) {}
    /** ثبت رویداد با قفل بهینه؛ تعارض نسخه خطای صریح می‌دهد */
    public function append(string $aggregateId, int $expectedVersion, string $type, array $payload): int
    {
        $next = $expectedVersion + 1;
        $stmt = $this->pdo->prepare('INSERT INTO events (aggregate_id, version, type, payload, recorded_at) SELECT ?, ?, ?, ?, CURRENT_TIMESTAMP WHERE NOT EXISTS (SELECT 1 FROM events WHERE aggregate_id = ? AND version = ?)');
        $stmt->execute([$aggregateId, $next, $type, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $aggregateId, $next]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('تعارض همزمانی: نسخه‌ی انتظاری ' . $expectedVersion . ' با وضعیت فعلی نخواند');
        }
        return $next;
    }
    /** بارگذاری رویدادها به ترتیب نسخه (اختیاری: از نسخه‌ی پس از Snapshot) */
    public function load(string $aggregateId, int $fromVersion = 1): array
    {
        $stmt = $this->pdo->prepare('SELECT version, type, payload FROM events WHERE aggregate_id = ? AND version >= ? ORDER BY version ASC');
        $stmt->execute([$aggregateId, $fromVersion]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
    public function latestVersion(string $aggregateId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(version), 0) FROM events WHERE aggregate_id = ?');
        $stmt->execute([$aggregateId]);
        return (int) $stmt->fetchColumn();
    }
}
// Aggregate سفارش — وضعیت فقط از راه applyEvent تغییر می‌کند
final class OrderAggregate
{
    /** @var array<string, int> نقشه‌ی کالا به تعداد */
    private array $items = [];
    private bool $placed = false;

    private function __construct(public readonly string $id) {}
    /** بازپخش: ساخت وضعیت از دنباله‌ی رویدادها */
    public static function reopen(string $id, array $events): self
    {
        $self = new self($id);
        foreach ($events as $e) {
            $self->applyEvent($e['type'], json_decode($e['payload'], true, 512, JSON_THROW_ON_ERROR));
        }
        return $self;
    }
    /** تنها نقطه‌ی تغییر وضعیت — تصمیم بر اساس نوع رویداد */
    private function applyEvent(string $type, array $p): void
    {
        match ($type) {
            'OrderPlaced' => $this->placed = true,
            'ItemAdded'   => $this->items[$p['sku']] = ($this->items[$p['sku']] ?? 0) + $p['qty'],
            'ItemRemoved' => unset($this->items[$p['sku']]),
            default       => throw new RuntimeException('رویداد ناشناخته: ' . $type),
        };
    }
    /** فرمان ثبت سفارش: تصمیم + تولید رویداد (ذخیره با EventStore انجام می‌شود) */
    public function place(array $items): array
    {
        if ($this->placed) { throw new RuntimeException('سفارش قبلاً ثبت شده است'); }
        if ($items === []) { throw new RuntimeException('سفارش خالی مجاز نیست'); }
        return [['OrderPlaced', ['items' => $items]]];
    }
}
// Projection — ساخت Read Model برای پرس‌وجوهای سریع سمت فروش
final class OrderProjection
{
    public function __construct(private \PDO $pdo) {}
    public function project(string $aggregateId): void
    {
        $stmt = $this->pdo->prepare('SELECT type, payload FROM events WHERE aggregate_id = ? ORDER BY version ASC');
        $stmt->execute([$aggregateId]);
        $items = []; $status = 'draft';
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $e) {
            $p = json_decode($e['payload'], true, 512, JSON_THROW_ON_ERROR);
            match ($e['type']) {
                'OrderPlaced' => $status = 'placed',
                'ItemAdded'   => $items[] = $p['sku'] . '×' . $p['qty'],
                default       => null,
            };
        }
        // Upsert برای MariaDB؛ معادل SQLite3: INSERT OR REPLACE
        $up = $this->pdo->prepare('INSERT INTO orders_read (aggregate_id, status, summary) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), summary = VALUES(summary)');
        $up->execute([$aggregateId, $status, implode(', ', $items)]);
    }
}
// Snapshot برای عملکرد — هر N رویداد یک‌بار وضعیت ذخیره می‌شود
final class OrderSnapshotStore
{
    public function __construct(private \PDO $pdo) {}
    public function save(string $aggregateId, int $version, array $state): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO order_snapshots (aggregate_id, version, state) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE version = VALUES(version), state = VALUES(state)');
        $stmt->execute([$aggregateId, $version, json_encode($state, JSON_UNESCAPED_UNICODE)]);
    }
    /** آخرین Snapshot؛ null یعنی بازپخش باید از صفر شروع شود */
    public function latest(string $aggregateId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT version, state FROM order_snapshots WHERE aggregate_id = ? ORDER BY version DESC LIMIT 1');
        $stmt->execute([$aggregateId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : ['version' => (int) $row['version'], 'state' => json_decode($row['state'], true)];
    }
}
```
Use Case کامل: مشتری «دو کیلو پسته‌ی اکبری» سفارش می‌دهد — فرمان `place` رویداد OrderPlaced می‌سازد، `append` با expectedVersion آن را اتمی ثبت می‌کند، `reopen` وضعیت را بازمی‌سازد، Projection سطر orders_read را تازه می‌کند و Snapshot هر ۵ رویداد بازپخش بعدی را ارزان می‌کند.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "scaffolds/pdo-factory.php";
$pdo = Pure\Db\PDOFactory::mariadbViaSocket(["socket" => "run/mariadb/mariadb.sock", "database" => "app"]);
$pdo->exec("CREATE TABLE IF NOT EXISTS events (aggregate_id TEXT, version INT, type TEXT, payload TEXT, recorded_at TEXT, PRIMARY KEY(aggregate_id, version))");
require "src/Ordering/EventStore.php";
$store = new EventStore($pdo);
$store->append("ORD-1", 0, "OrderPlaced", ["items" => [["sku" => "pistachio", "qty" => 2]]]);
echo "نسخه: " . $store->latestVersion("ORD-1") . PHP_EOL;
try { $store->append("ORD-1", 0, "OrderPlaced", []); } catch (RuntimeException $e) { echo "تعارض تشخیص داده شد" . PHP_EOL; }
'
# خروجی انتظاری:
# نسخه: 1
# تعارض تشخیص داده شد
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- pdo_sqlite در بیلد استاتیک sandbox غایب است → به‌جای آن SQLite3 یا MariaDB کاربر-فضا روی پورت 13306؛ نوع Upsert را با موتور انتخابی هماهنگ کنید.
- php -S تک‌نخی است؛ Projection را همگام و درخواستی اجرا کنید نه پس‌زمینه‌ای.
- پردازش‌ها در هر نشست دوباره استارت می‌شوند؛ حالت بین‌درخواستی در حافظه ندارید.
- اجرای همه‌چیز فقط با bin/php؛ توابع eval/exec/system/passthru/proc_open/popen در هیچ کدی مجاز نیست.
- رشد بی‌رویه‌ی رویدادها حجم جدول را بالا می‌برد؛ Snapshot و آرشیو دوره‌ای را برنامه‌ریزی کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فقط Prepared Statement و بدون توابع اجرای فرمان)
- [ ] تغییرناپذیری رویدادها: هیچ مسیر UPDATE/DELETE روی جدول events وجود ندارد

## 10. منابع و ارجاعات (References)
- php.net/manual/en/language.match.php — عبارت match برای applyEvent و Projection
- php.net/manual/en/pdo.prepared-statements.php — Prepared Statement و مقیدسازی پارامترها
- php.net/manual/en/function.json-encode.php — سریال‌سازی payload رویدادها
