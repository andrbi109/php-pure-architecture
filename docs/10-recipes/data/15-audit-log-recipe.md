# R-15 — Audit Log

## 1. هدف (Purpose)
ثبت غیرقابل‌تغییرِ تغییرات داده (چه کسی، چه زمانی، چه چیزی)، امکان Query و گزارش تجمیعی، و تشخیص دستکاری با زنجیرهٔ HMAC؛ اجرا با bin/php و MariaDB.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/pdo-factory.php و scaffolds/migrator.php برای ساخت جدول
- scaffolds/repository.php به‌عنوان لایهٔ دسترسی داده و scaffolds/logger.php
- MariaDB روی پورت 13306 (درایور pdo_sqlite در sandbox غایب است)
- کلید HMAC از scaffolds/config.php

## 3. مفهوم (Concept)
Audit Log یک دفتر پیوست‌فقط (Append-only) است: هر رکورد شامل بازیگر، موجودیت، شناسه، نوع عملیات و diff (old/new به‌صورت JSON) است. برای تشخیص دستکاری، هر رکورد با hash_hmac روی محتوا و هشِ رکورد قبلی امضا می‌شود و صحت زنجیره با hash_equals بازبینی می‌شود. ثبت در همان تراکنش عملیات اصلی انجام می‌شود تا «دیتا بدون لاگ» ممکن نشود. گزارش‌ها فقط خواندنی‌اند و هیچ مسیر Update/Delete برای این جدول وجود ندارد.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب |
| --- | --- | --- |
| جدول در همان DB | تراکنشی و ساده | رشد حجم جدول |
| DB جداگانه | ایزوله‌تر | مدیریت دو اتصال |
| زنجیرهٔ HMAC | تشخیص دستکاری | هزینهٔ محاسبهٔ جزئی |

## 5. طراحی (Design)
- جدول audit_log (occurred_at, actor, entity, entity_id, action, diff, prev_hash, hash) و کلاس AuditLog با متدهای record/query/report/verifyChain
- action فقط create/update/delete؛ برای لاگ فقط INSERT و SELECT مجاز است

## 6. پیاده‌سازی (Implementation)

### گام ۱: مهاجرت ساخت جدول
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../scaffolds/migrator.php';

$migrator->add('001_audit_log', 'CREATE TABLE IF NOT EXISTS audit_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    occurred_at DATETIME(3) NOT NULL,
    actor VARCHAR(64) NOT NULL,
    entity VARCHAR(64) NOT NULL,
    entity_id VARCHAR(64) NOT NULL,
    action VARCHAR(10) NOT NULL,
    diff JSON NOT NULL,
    prev_hash CHAR(64) NOT NULL DEFAULT "",
    hash CHAR(64) NOT NULL,
    INDEX idx_entity (entity, entity_id)
) ENGINE=InnoDB');
$migrator->run();
```

### گام ۲: ثبت رکورد با زنجیرهٔ HMAC
```php
final class AuditLog
{
    public function __construct(private \PDO $pdo, private string $key) {}

    public function record(string $actor, string $entity, string $entityId,
                           string $action, ?array $old, ?array $new): void
    {
        if (!in_array($action, ['create', 'update', 'delete'], true)) {
            throw new \InvalidArgumentException('bad action');
        }
        $payload = json_encode(['old' => $old, 'new' => $new],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $prev = (string) $this->pdo
            ->query('SELECT hash FROM audit_log ORDER BY id DESC LIMIT 1')
            ->fetchColumn();
        $hash = hash_hmac('sha256', $prev . '|' . $actor . '|' . $entity . '|' . $entityId . '|' . $action . '|' . $payload, $this->key);
        $st = $this->pdo->prepare(
            'INSERT INTO audit_log
             (occurred_at, actor, entity, entity_id, action, diff, prev_hash, hash)
             VALUES (NOW(3), :actor, :entity, :id, :action, :diff, :prev, :hash)');
        $st->execute([':actor' => $actor, ':entity' => $entity, ':id' => $entityId,
            ':action' => $action, ':diff' => $payload, ':prev' => $prev, ':hash' => $hash]);
    }
}
```

### گام ۳: اتصال به Repository در همان تراکنش
```php
// درون سرویس به‌روزرسانی، با scaffolds/transaction-manager.php
$tx->begin();
try {
    $repo->update($id, $data);                                   // عملیات اصلی
    $audit->record($actor, 'order', (string) $id, 'update', $before, $data);
    $tx->commit();
} catch (\Throwable $e) { $tx->rollback(); throw $e; }
```

### گام ۴: Query با فیلترهای Prepared
```php
public function query(string $entity, ?string $entityId, int $limit = 50): array
{
    $sql    = 'SELECT occurred_at, actor, action, diff FROM audit_log WHERE entity = :entity';
    $params = [':entity' => $entity];
    if ($entityId !== null) {
        $sql .= ' AND entity_id = :id';
        $params[':id'] = $entityId;
    }
    $sql .= ' ORDER BY id DESC LIMIT :lim';
    $st = $this->pdo->prepare($sql);
    foreach ($params as $k => $v) { $st->bindValue($k, $v); }
    $st->bindValue(':lim', $limit, \PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(\PDO::FETCH_ASSOC);
}
```

### گام ۵: گزارش تجمیعی و بازبینی زنجیره
```php
public function report(): array
{
    return $this->pdo->query(
        'SELECT entity, action, COUNT(*) AS total FROM audit_log
         GROUP BY entity, action ORDER BY total DESC LIMIT 20'
    )->fetchAll(\PDO::FETCH_ASSOC);
}
public function verifyChain(): bool
{
    $prev = '';
    foreach ($this->pdo->query('SELECT * FROM audit_log ORDER BY id') as $r) {
        $expect = hash_hmac('sha256', $r['prev_hash'] . '|' . $r['actor'] . '|' . $r['entity'] . '|' . $r['entity_id'] . '|' . $r['action'] . '|' . $r['diff'], $this->key);
        if (!hash_equals($expect, $r['hash']) || !hash_equals($prev, $r['prev_hash'])) {
            return false;
        }
        $prev = $r['hash'];
    }
    return true;
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/audit-demo.php
# خروجی انتظاری:
# recorded: order#42 update
# report: [{"entity":"order","action":"update","total":1}]
# chain: valid  (دستکاری دستی diff در DB → chain: tampered)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- زنجیرهٔ HMAC حذف/ویرایش را «تشخیص» می‌دهد نه «جلوگیری»؛ دسترسی نوشتن روی جدول باید محدود بماند.
- درایور pdo_sqlite غایب است؛ این Recipe روی MariaDB پورت 13306 است و پردازش‌ها ephemeral هستند؛ گزارش‌گیری در یک اجرای کامل bin/php انجام شود.
- حجم جدول با زمان رشد می‌کند؛ آرشیو دوره‌ای باید خودش فقط INSERT/SELECT باشد.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، HMAC با hash_equals، بدون مسیر حذف/ویرایش لاگ)
- [ ] ثبت Audit در همان تراکنش عملیات اصلی انجام می‌شود

## 10. منابع و ارجاعات (References)
- PHP: PDO — https://www.php.net/manual/book.pdo.php
- PHP: hash_hmac — https://www.php.net/manual/function.hash-hmac.php
- PHP: hash_equals — https://www.php.net/manual/function.hash-equals.php
