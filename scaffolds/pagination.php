<?php
declare(strict_types=1);

/**
 * صفحه‌بندی — محاسبه‌ی صفحات، پنجره‌ی شماره‌ها و پیوند امن + شرط keyset (سند P-15)
 * استفاده:
 *   $p = new Paginator(total: 123, page: 4, perPage: 10);
 *   $p->pages(); $p->offset(); $p->hasMore();
 *   $p->window(2);  // [1, '...', 2, 3, 4, 5, 6, '...', 13]
 *   echo Paginator::links($p, fn(int $n) => '/list?page=' . $n);
 *   // برای جدول‌های بزرگ به‌جای OFFSET:
 *   $sql = 'SELECT * FROM t WHERE ' . Paginator::keysetCondition('id', $lastId) . ' ORDER BY id DESC LIMIT 20';
 * در keysetCondition نام ستون با الگوی امن اعتبارسنجی و مقدار escape می‌شود.
 */

namespace Pure\Web;

use InvalidArgumentException;

final class Paginator
{
    public function __construct(
        private readonly int $total,
        private readonly int $page,
        private readonly int $perPage,
    ) {
        if ($page < 1 || $perPage < 1) {
            throw new InvalidArgumentException('page and perPage must be >= 1');
        }
    }

    /** تعداد کل صفحات (حداقل ۱) */
    public function pages(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    /** مقدار OFFSET برای SQL */
    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /** آیا صفحه‌ی بیشتری وجود دارد؟ */
    public function hasMore(): bool
    {
        return $this->page < $this->pages();
    }

    /** پنجره‌ی شماره صفحات با جداساز '...' */
    public function window(int $radius = 2): array
    {
        $last = $this->pages();
        $start = max(1, $this->page - $radius);
        $end = min($last, $this->page + $radius);
        $out = [];
        if ($start > 1) {
            $out[] = 1;
            if ($start > 2) {
                $out[] = '...';
            }
        }
        for ($i = $start; $i <= $end; $i++) {
            $out[] = $i;
        }
        if ($end < $last) {
            if ($end < $last - 1) {
                $out[] = '...';
            }
            $out[] = $last;
        }
        return $out;
    }

    /** ساخت پیوندهای HTML امن (همه‌ی مقادیر escape می‌شوند) */
    public static function links(self $p, callable $urlFn): string
    {
        $parts = [];
        foreach ($p->window() as $item) {
            if ($item === '...') {
                $parts[] = '<span class="gap">…</span>';
                continue;
            }
            $url = self::e((string) $urlFn((int) $item));
            $active = $item === $p->page ? ' class="active"' : '';
            $parts[] = '<a href="' . $url . '"' . $active . '>' . self::e((string) $item) . '</a>';
        }
        return implode(' ', $parts);
    }

    /** شرط امن برای keyset pagination — مقدار خام هرگز بدون escape تزریق نمی‌شود */
    public static function keysetCondition(string $idCol, int|string $lastId): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $idCol) !== 1) {
            throw new InvalidArgumentException('invalid column name for keyset');
        }
        $value = is_int($lastId)
            ? (string) $lastId
            : "'" . str_replace(["\\", "'"], ["\\\\", "''"], $lastId) . "'";
        return $idCol . ' < ' . $value;
    }

    /** escape HTML */
    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    }
}
