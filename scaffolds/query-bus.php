<?php
declare(strict_types=1);

/**
 * اتوبوس پرس‌وجو (Query Bus) — جداسازی پرس‌وجو از اجراکننده (سمت خواندن CQRS)
 * پرس‌وجو تغییر وضعیت ایجاد نمی‌کند و همیشه یک مقدار برمی‌گرداند.
 * استفاده:
 *   final class FindUserById {
 *       public function __construct(public readonly int $id) {}
 *   }
 *   $bus = new QueryBus();
 *   $bus->register(FindUserById::class, function (FindUserById $q) use ($pdo): ?array {
 *       $st = $pdo->prepare('SELECT id, name FROM users WHERE id = ?'); // Prepared Statement
 *       $st->execute([$q->id]);
 *       return $st->fetch(PDO::FETCH_ASSOC) ?: null;
 *   });
 *   $user = $bus->ask(new FindUserById(1)); // mixed
 * handler می‌تواند callable یا شیء دارای متد handle(object $query) باشد؛
 * اگر کلاس پرس‌وجو ثبت نشده باشد RuntimeException پرتاب می‌شود.
 * نکته: برای خواندن از دیتابیس همیشه از Prepared Statement استفاده کنید.
 */

namespace Pure\Bus;

use RuntimeException;

final class QueryBus
{
    /** @var array<string, callable|object> نگاشت کلاس پرس‌وجو به اجراکننده */
    private array $handlers = [];

    /** ثبت اجراکننده برای یک کلاس پرس‌وجو (آخرین ثبت جایگزین می‌شود) */
    public function register(string $queryClass, callable|object $handler): void
    {
        $this->handlers[$queryClass] = $handler;
    }

    /** ارسال پرس‌وجو و بازگرداندن نتیجه‌ی handler */
    public function ask(object $query): mixed
    {
        return $this->resolve($query);
    }

    /** یافتن و اجرای handler متناظر با پرس‌وجو */
    private function resolve(object $query): mixed
    {
        $class = $query::class;
        if (!array_key_exists($class, $this->handlers)) {
            throw new RuntimeException('no handler registered for query: ' . $class);
        }
        $handler = $this->handlers[$class];
        if (is_object($handler) && !is_callable($handler)) {
            if (!method_exists($handler, 'handle')) {
                throw new RuntimeException('handler object must define handle(): ' . $class);
            }
            return $handler->handle($query);
        }
        return $handler($query);
    }
}
