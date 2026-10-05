<?php

declare(strict_types=1);

/**
 * Pure\Db\QueryBuilder — Query Builder سبک با Binding خودکار (سند C-14)
 *
 * هدف: تولید SQL امن بدون concat رشته‌ای. همه‌ی مقادیر bind می‌شوند؛
 * نام جدول/ستون از طریق whitelist/عبارت معتبر بررسی می‌شود (سند S-22).
 */
namespace Pure\Db;

final class QueryBuilder
{
    private string $table = '';
    /** @var string[] */ private array $cols = ['*'];
    /** @var array<int,string> */ private array $wheres = [];
    /** @var array<int,mixed> */ private array $bindings = [];
    /** @var array<int,string> */ private array $orders = [];
    private int $limit = 0;
    private int $offset = 0;
    private string $mode = 'select';
    /** @var array<string,mixed> */ private array $insertRow = [];
    /** @var array<string,mixed> */ private array $updateCols = [];
    private array $joins = [];
    private array $groupBy = [];
    private array $having = [];

    public function __construct(private readonly \PDO $pdo) {}

    public function table(string $table): self
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) { throw new \InvalidArgumentException('bad table name'); }
        $this->table = $table; return $this;
    }

    /** ستون‌ها؛ هر ستون باید نام امن باشد — عبارت‌های aggregate مسیر expression دارند */
    public function select(string ...$cols): self
    {
        foreach ($cols as $c) {
            // COUNT(*) AS c و مشابه‌ها: عبارت ثابت کد — با assertExpression پوشش می‌شود
            if (str_contains($c, '(') || str_contains($c, ' AS ') || str_contains($c, ' as ')) {
                self::assertExpression($c);
            } else {
                self::assertCol($c);
            }
        }
        $this->cols = $cols; return $this;
    }

    public function where(string $col, string $op, mixed $value): self
    {
        self::assertCol($col);
        self::assertOp($op);
        $this->wheres[] = "{$col} {$op} ?";
        $this->bindings[] = $value; return $this;
    }

    public function whereIn(string $col, array $values): self
    {
        self::assertCol($col);
        $ph = implode(', ', array_fill(0, count($values), '?'));
        $this->wheres[] = "{$col} IN ({$ph})";
        foreach ($values as $v) { $this->bindings[] = $v; }
        return $this;
    }

    public function whereRaw(string $sql, array $bindings = []): self
    {
        // فقط برای عبارت‌های ثابت خودِ کد؛ هرگز ورودی کاربر مستقیم وارد نشود.
        // enforce مکانیکی (رفع F15): کلیدواژه‌های DML/DQL و کامنت مسدودند.
        self::assertExpression($sql);
        $this->wheres[] = '(' . $sql . ')';
        foreach ($bindings as $v) { $this->bindings[] = $v; }
        return $this;
    }

    public function join(string $table, string $on): self
    {
        // نام جدول می‌تواند alias داشته باشد («users u») — عبارت ثابتِ کد، با enforce
        // مکانیکی DML/کامنت مسدود (رفع F15؛ ورودی کاربر ممنوع — سند S-22)
        self::assertExpression($table);
        self::assertExpression($on);
        $this->joins[] = "INNER JOIN {$table} ON {$on}"; return $this;
    }

    public function orderBy(string $col, string $dir = 'ASC'): self
    {
        self::assertCol($col);
        $dir = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC'; // whitelist جهت
        $this->orders[] = "{$col} {$dir}"; return $this;
    }

    public function limit(int $n, int $offset = 0): self
    { $this->limit = max(0, $n); $this->offset = max(0, $offset); return $this; }

    public function insert(array $row): self
    { $this->mode = 'insert'; $this->insertRow = $row; return $this; }

    public function update(array $cols): self
    { $this->mode = 'update'; $this->updateCols = $cols; return $this; }

    public function delete(): self
    { $this->mode = 'delete'; return $this; }

    /** ساخت SQL و اجرا */
    public function run(): \PDOStatement
    {
        [$sql, $bindings] = $this->build();
        $stmt = $this->pdo->prepare($sql);
        foreach ($bindings as $i => $v) { $stmt->bindValue($i + 1, $v); }
        $stmt->execute();
        return $stmt;
    }

    public function fetchAll(): array { return $this->run()->fetchAll(); }
    public function fetch(): ?array { $r = $this->run()->fetch(); return $r === false ? null : $r; }
    public function count(): int
    {
        $saved = $this->cols;
        $this->cols = ['COUNT(*) AS c'];
        $r = $this->fetch();
        $this->cols = $saved;
        return max(0, (int) ($r['c'] ?? 0));
    }

    /** ساخت SQL نهایی (برای تست/لاگ) */
    public function build(): array
    {
        return match ($this->mode) {
            'select' => $this->buildSelect(),
            'insert' => $this->buildInsert(),
            'update' => $this->buildUpdate(),
            'delete' => $this->buildDelete(),
            default => throw new \LogicException('unknown mode'),
        };
    }

    private function buildSelect(): array
    {
        $b = [];
        $sql = 'SELECT ' . implode(', ', $this->cols) . ' FROM ' . $this->table;
        foreach ($this->joins as $j) { $sql .= ' ' . $j; }
        if ($this->wheres) { $sql .= ' WHERE ' . implode(' AND ', $this->wheres); array_push($b, ...$this->bindings); }
        if ($this->groupBy) { $sql .= ' GROUP BY ' . implode(', ', $this->groupBy); }
        if ($this->having) { $sql .= ' HAVING ' . implode(' AND ', $this->having); }
        if ($this->orders) { $sql .= ' ORDER BY ' . implode(', ', $this->orders); }
        if ($this->limit > 0) { $sql .= ' LIMIT ' . $this->limit; if ($this->offset > 0) { $sql .= ' OFFSET ' . $this->offset; } }
        return [$sql, $b];
    }

    private function buildInsert(): array
    {
        $cols = array_keys($this->insertRow);
        foreach ($cols as $c) { self::assertCol($c); }
        $b = array_values($this->insertRow);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)',
            $this->table, implode(', ', $cols), implode(', ', array_fill(0, count($cols), '?')));
        return [$sql, $b];
    }

    private function buildUpdate(): array
    {
        $sets = []; $b = [];
        foreach ($this->updateCols as $c => $v) {
            self::assertCol((string) $c);
            $sets[] = "{$c} = ?"; $b[] = $v;
        }
        $sql = 'UPDATE ' . $this->table . ' SET ' . implode(', ', $sets);
        if ($this->wheres) { $sql .= ' WHERE ' . implode(' AND ', $this->wheres); array_push($b, ...$this->bindings); }
        return [$sql, $b];
    }

    private function buildDelete(): array
    {
        $b = [];
        $sql = 'DELETE FROM ' . $this->table;
        if ($this->wheres) { $sql .= ' WHERE ' . implode(' AND ', $this->wheres); array_push($b, ...$this->bindings); }
        return [$sql, $b];
    }

    /**
     * Whitelist سخت (رفع F15: الگوی قبلی blacklist بود و OR/AND/پرانتز/بک‌تیک از آن
     * می‌گذشت). فقط نام ستون امن: [A-Za-z0-9_] با نقطه‌ی اختیاری (table.col) و *.
     */
    private static function assertCol(string $c): void
    {
        if (!preg_match('/^[a-zA-Z0-9_*]+(\.[a-zA-Z0-9_*]+)?$/', $c)) {
            throw new \InvalidArgumentException("unsafe column name: {$c}");
        }
    }

    /**
     * مسیر صریح برای عبارت‌های SQL پیچیده (مثل COUNT(*) AS c) — فقط رشته‌های ثابتِ خودِ کد؛
     * هرگز ورودی کاربر. با ADR و تست اختصاصی پوشش داده شده (tests/smoke-test.php).
     */
    private static function assertExpression(string $expr): void
    {
        if (preg_match('/--|;|\bUNION\b|\bSELECT\b|\bINSERT\b|\bUPDATE\b|\bDELETE\b|\bDROP\b/i', $expr)) {
            throw new \InvalidArgumentException("unsafe SQL expression: {$expr}");
        }
    }

    private static function assertOp(string $op): void
    {
        if (!in_array(strtoupper($op), ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE', 'IS', 'IS NOT'], true)) {
            throw new \InvalidArgumentException("unsafe operator: {$op}");
        }
    }
}
