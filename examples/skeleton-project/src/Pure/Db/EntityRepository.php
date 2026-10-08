<?php

declare(strict_types=1);

/**
 * Pure\Db\EntityRepository — Repository پایه با PDO (سند C-15)
 *
 * قرارداد: کلاس‌های فرزند فقط mapping و کوئری‌های دامنه را تعریف می‌کنند.
 * Mapping دستی (سند C-18): hydrate(Entity,row) — پشتیبانی از Enum casting.
 */
namespace Pure\Db;

abstract class EntityRepository
{
    public function __construct(
        protected readonly \PDO $pdo,
        protected readonly string $table,
        protected readonly string $entityClass,
        protected readonly string $pk = 'id',
    ) {}

    /** @return object|null Entity هایdrate شده */
    public function find(int|string $id): ?object
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} WHERE {$this->pk} = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->hydrate($row);
    }

    /** @return object[] */
    public function all(int $limit = 100, int $offset = 0): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} LIMIT ? OFFSET ?");
        $stmt->execute([$limit, $offset]);
        return array_map(fn (array $r) => $this->hydrate($r), $stmt->fetchAll());
    }

    public function insert(object $entity): int|string
    {
        $data = $this->dehydrate($entity);
        $cols = array_keys($data);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)',
            $this->table, implode(', ', $cols), implode(', ', array_fill(0, count($cols), '?')));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($data));
        return $this->pdo->lastInsertId();
    }

    public function update(int|string $id, array $fields): int
    {
        $sets = []; $b = [];
        foreach ($fields as $c => $v) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', (string) $c)) { throw new \InvalidArgumentException('bad col'); }
            $sets[] = "{$c} = ?"; $b[] = $v;
        }
        $b[] = $id;
        $stmt = $this->pdo->prepare("UPDATE {$this->table} SET " . implode(', ', $sets) . " WHERE {$this->pk} = ?");
        $stmt->execute($b);
        return $stmt->rowCount();
    }

    public function delete(int|string $id): int
    {
        $stmt = $this->pdo->prepare("DELETE FROM {$this->table} WHERE {$this->pk} = ?");
        $stmt->execute([$id]);
        return $stmt->rowCount();
    }

    public function count(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) AS c FROM {$this->table}")->fetch()['c'];
    }

    /**
     * Mapping ردیف → Entity. کلاس‌های فرزند override می‌کنند.
     * پشتیبانی پیش‌فرض: Constructor Promotion + Enum backing (string/int).
     */
    protected function hydrate(array $row): object
    {
        return EntityHydrator::hydrate($row, $this->entityClass);
    }

    /** Mapping Entity → آرایه برای insert/update */
    protected function dehydrate(object $entity): array
    {
        $data = (array) $entity; // شامل private/protected در این scope کلاس فرزند نیست — فرزند override می‌کند
        return array_filter($data, fn ($k) => !str_contains($k, "\0"), ARRAY_FILTER_USE_KEY);
    }
}

/**
 * Mapping Entity → آرایه برای insert/update
 */

// یادداشت (رفع F4): کلاس EntityHydrator فقط یک‌بار و در scaffolds/hydrator.php تعریف می‌شود.
// bootstrap-project.php هر دو فایل را کپی می‌کند: EntityRepository.php + EntityHydrator.php.
// تعریف دوباره‌ی همین کلاس در این فایل «Cannot declare class» در بارگذاری دوباره می‌داد.
