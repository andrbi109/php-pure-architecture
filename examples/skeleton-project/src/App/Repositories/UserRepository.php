<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\User;
use App\Models\UserStatus;
use Pure\Db\EntityRepository;

/**
 * Repository با PDO (سند C-15) — فقط Prepared Statement.
 * mapping با EntityHydrator (سند C-18) شامل Enum casting.
 */
final class UserRepository extends EntityRepository
{
    public function __construct(\PDO $pdo)
    {
        parent::__construct($pdo, 'users', User::class, 'id');
    }

    /** @return User[] */
    public function findActive(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} WHERE status = ? ORDER BY id DESC LIMIT ?");
        $stmt->execute([UserStatus::Active->value, $limit]);
        return array_map(fn (array $r) => $this->hydrate($r), $stmt->fetchAll());
    }

    public function save(User $user): int
    {
        $data = [
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status->value,
            'created_at' => $user->createdAt->format('Y-m-d H:i:s'),
        ];
        if ($user->id > 0) {
            $this->update($user->id, $data);
            return $user->id;
        }
        return (int) $this->insert($user);
    }

    /**
     * ساخت جدول — گویش‌آگاه (رفع F21: DDL MariaDB قبلاً SQLite dialect بود و در شاخه‌ی
     * MariaDB هرگز صدا زده نمی‌شد). driver: 'sqlite' | 'mysql' (MariaDB/MySQL).
     */
    public function createTable(string $driver = 'sqlite'): void
    {
        $ddl = $driver === 'mysql'
            ? "CREATE TABLE IF NOT EXISTS users (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                email VARCHAR(190) NOT NULL UNIQUE,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            : "CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL
            )";
        $this->pdo->exec($ddl);
    }

    /** hydrate سفارشی: تبدیل created_at به DateTimeImmutable */
    protected function hydrate(array $row): object
    {
        $row['created_at'] = new \DateTimeImmutable((string) ($row['created_at'] ?? 'now'));
        return EntityRepository::hydrate($row, $this->entityClass);
    }
}
