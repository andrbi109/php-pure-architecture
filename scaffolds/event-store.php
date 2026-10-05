<?php
declare(strict_types=1);

/**
 * فروشگاه رویداد (Event Store) — ذخیره‌ی رویدادهای دامنه با کنترل نسخه‌ی خوش‌بینانه
 * استفاده:
 *   $store = new EventStore($pdo);
 *   $v1 = $store->append('order-1', 0, 'OrderCreated', ['total' => 120000]);
 *   $v2 = $store->append('order-1', $v1, 'ItemAdded', ['sku' => 'A-1']);
 *   $events = $store->load('order-1');        // مرتب بر اساس version
 *   $last   = $store->latestVersion('order-1');
 * اگر آخرین نسخه‌ی aggregate با expectedVersion برابر نباشد RuntimeException
 * با پیام 'concurrency conflict' پرتاب می‌شود؛ payload با json_encode ذخیره می‌شود.
 */

namespace Pure\Bus;

use PDO;
use RuntimeException;

final class EventStore
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
        $this->ensureTable();
    }

    /** ساخت جدول events در صورت نبود (گویش SQLite) */
    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                aggregate_id TEXT,
                version INTEGER,
                type TEXT,
                payload TEXT,
                recorded_at TEXT
            )'
        );
    }

    /** افزودن رویداد با بررسی تداخل و بازگرداندن نسخه‌ی جدید */
    public function append(string $aggregateId, int $expectedVersion, string $type, array $payload): int
    {
        if ($this->latestVersion($aggregateId) !== $expectedVersion) {
            throw new RuntimeException('concurrency conflict');
        }
        $version = $expectedVersion + 1;
        $stmt = $this->pdo->prepare(
            'INSERT INTO events (aggregate_id, version, type, payload, recorded_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $aggregateId,
            $version,
            $type,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            date('c'),
        ]);
        return $version;
    }

    /** بارگذاری همه‌ی رویدادهای یک aggregate به‌ترتیب نسخه */
    public function load(string $aggregateId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT version, type, payload FROM events WHERE aggregate_id = ? ORDER BY version ASC, id ASC'
        );
        $stmt->execute([$aggregateId]);
        $events = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['payload'], true);
            $events[] = [
                'version' => (int) $row['version'],
                'type' => (string) $row['type'],
                'payload' => is_array($decoded) ? $decoded : [],
            ];
        }
        return $events;
    }

    /** آخرین نسخه‌ی ثبت‌شده‌ی aggregate (صفر اگر رویدادی نیست) */
    public function latestVersion(string $aggregateId): int
    {
        $stmt = $this->pdo->prepare('SELECT MAX(version) FROM events WHERE aggregate_id = ?');
        $stmt->execute([$aggregateId]);
        $value = $stmt->fetchColumn();
        return ($value === false || $value === null) ? 0 : (int) $value;
    }
}
