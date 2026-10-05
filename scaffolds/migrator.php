<?php
declare(strict_types=1);

/**
 * مهاجرت پایگاه‌داده — اجرای فایل‌های *.php پوشه‌ی مهاجرت به‌ترتیب با ثبت وضعیت
 *   $m = new Migrator($pdo, __DIR__ . '/migrations');
 *   $m->migrate();      // اجرای جدیدها و ثبت در جدول migrations(id, name, ran_at)
 *   $m->rollback(1);    // اجرای down برای آخرین مهاجرت
 *   $m->status();       // [['name'=>..., 'ran_at'=>?string, 'y'=>bool], ...]
 * هر فایل باید برگرداند: ['name'=>str, 'up'=>fn(PDO):void, 'down'=>fn(PDO):void]
 */

namespace Pure\Db;

use PDO;
use RuntimeException;

final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $dir,
    ) {
    }

    /** ساخت جدول ردیابی مهاجرت‌ها در صورت نبود */
    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, ran_at TEXT NOT NULL)'
        );
    }

    /** فهرست مرتب‌شده‌ی فایل‌های *.php پوشه‌ی مهاجرت‌ها */
    private function files(): array
    {
        if (!is_dir($this->dir)) {
            return [];
        }
        $files = glob($this->dir . '/*.php') ?: [];
        sort($files);
        return $files;
    }

    /** بارگذاری فایل مهاجرت و اعتبارسنجی ساختار آن */
    private function load(string $path): array
    {
        $def = require $path;
        $ok = is_array($def)
            && is_string($def['name'] ?? null)
            && is_callable($def['up'] ?? null)
            && is_callable($def['down'] ?? null);
        if (!$ok) {
            throw new RuntimeException('invalid migration file: ' . basename($path));
        }
        return $def;
    }

    /** نام مهاجرت‌های اجراشده از جدول migrations */
    private function ranNames(): array
    {
        $stmt = $this->pdo->query('SELECT name FROM migrations ORDER BY id');
        return $stmt === false ? [] : array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
    }

    /** اجرای همه‌ی مهاجرت‌های اجرانشده به‌ترتیب نام فایل‌ها */
    public function migrate(): int
    {
        $this->ensureTable();
        $ran = $this->ranNames();
        $count = 0;
        foreach ($this->files() as $path) {
            $def = $this->load($path);
            if (in_array($def['name'], $ran, true)) {
                continue; // رد مهاجرت تکراری
            }
            ($def['up'])($this->pdo);
            $stmt = $this->pdo->prepare('INSERT INTO migrations (name, ran_at) VALUES (?, ?)');
            $stmt->execute([$def['name'], date('Y-m-d H:i:s')]);
            $ran[] = $def['name'];
            $count++;
        }
        return $count;
    }

    /** اجرای down برای آخرین n مهاجرت به‌ترتیب معکوس */
    public function rollback(int $steps = 1): int
    {
        $this->ensureTable();
        $byName = [];
        foreach ($this->files() as $path) {
            $def = $this->load($path);
            $byName[$def['name']] = $def;
        }
        $done = 0;
        foreach (array_reverse($this->ranNames()) as $name) {
            if ($done >= $steps) {
                break;
            }
            if (!isset($byName[$name])) {
                continue; // فایل مهاجرت یافت نشد؛ رد می‌شود
            }
            ($byName[$name]['down'])($this->pdo);
            $stmt = $this->pdo->prepare('DELETE FROM migrations WHERE name = ?');
            $stmt->execute([$name]);
            $done++;
        }
        return $done;
    }

    /** وضعیت مهاجرت‌ها: نام، زمان اجرا و اجراشده/اجرانشده */
    public function status(): array
    {
        $this->ensureTable();
        $stmt = $this->pdo->query('SELECT name, ran_at FROM migrations ORDER BY id');
        $ran = [];
        if ($stmt !== false) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ran[(string) $row['name']] = (string) $row['ran_at'];
            }
        }
        $out = [];
        foreach ($this->files() as $path) {
            $def = $this->load($path);
            $name = $def['name'];
            $out[] = ['name' => $name, 'ran_at' => $ran[$name] ?? null, 'y' => isset($ran[$name])];
        }
        return $out;
    }
}
