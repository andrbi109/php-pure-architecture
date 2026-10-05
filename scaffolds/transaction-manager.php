<?php

declare(strict_types=1);

/**
 * Pure\Db\TransactionManager — مدیریت تراکنش با Savepoint (سند C-13)
 *
 * - transaction(callable): الگوی callback با commit/rollback خودکار و خطای شفاف
 * - تراکنش تو در تو با SAVEPOINT (شبیه‌سازی nested transaction)
 */
namespace Pure\Db;

final class TransactionManager
{
    private int $depth = 0;

    public function __construct(private readonly \PDO $pdo) {}

    /** اجرای callable درون تراکنش؛ exception => rollback + rethrow */
    public function transaction(callable $fn): mixed
    {
        $this->begin();
        try {
            $result = $fn($this->pdo);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function begin(): void
    {
        if ($this->depth === 0) {
            if (!$this->pdo->beginTransaction()) {
                throw new \RuntimeException('cannot begin transaction');
            }
        } else {
            $this->pdo->exec('SAVEPOINT sp' . $this->depth); // nested => savepoint
        }
        $this->depth++;
    }

    public function commit(): void
    {
        if ($this->depth === 0) { throw new \LogicException('no active transaction'); }
        $this->depth--;
        if ($this->depth === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT sp' . $this->depth);
        }
    }

    public function rollBack(): void
    {
        if ($this->depth === 0) { throw new \LogicException('no active transaction'); }
        $this->depth--;
        if ($this->depth === 0) {
            $this->pdo->rollBack();
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT sp' . $this->depth);
        }
    }

    public function inTransaction(): bool
    { return $this->depth > 0; }
}
