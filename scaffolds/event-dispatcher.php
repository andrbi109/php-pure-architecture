<?php

declare(strict_types=1);

/**
 * Pure\Core\EventDispatcher — Event Bus دستی (سند C-25، A-12)
 *
 * ویژگی‌ها: Listener با اولویت، Wildcard (user.* )، توقف انتشار، جلوگیری از حلقه.
 * Listenerها callable هستند؛ برای Typed Event از کلاس Event به‌عنوان نام استفاده کنید.
 */
namespace Pure\Core;

final class EventDispatcher
{
    private const MAX_DEPTH = 8; // جلوگیری از حلقه‌ی رویداد (dispatch درون dispatch)

    /** @var array<string, array<int, array<int, callable>>> event => priority => listeners */
    private array $listeners = [];
    private int $depth = 0;

    /** ثبت Listener؛ $event می‌تواند دقیق یا wildcard با * باشد (مثلاً 'user.*') */
    public function listen(string $event, callable $listener, int $priority = 0): void
    {
        $this->listeners[$event][$priority][] = $listener;
    }

    /** حذف Listenerهای یک رویداد (برای تست) */
    public function forget(string $event): void
    {
        unset($this->listeners[$event]);
    }

    /** انتشار رویداد؛ $event می‌تواند رشته یا object باشد (کلاس => نام رویداد) */
    public function dispatch(object|string $event, mixed $payload = null): void
    {
        $name = is_object($event) ? $event::class : $event;
        if (++$this->depth > self::MAX_DEPTH) {
            --$this->depth;
            throw new \RuntimeException('event loop detected (max depth ' . self::MAX_DEPTH . ')');
        }
        try {
            foreach ($this->matching($name) as $listener) {
                $listener($event, $payload); // Listener می‌تواند dispatch دیگری صدا بزند
            }
        } finally {
            --$this->depth;
        }
    }

    /** شمارش Listenerهای منطبق (برای تست) */
    public function listenerCount(string $name): int
    {
        $n = 0;
        foreach ($this->matching($name) as $l) { $n++; }
        return $n;
    }

    /** جمع‌آوری Listenerهای دقیق + wildcardها به ترتیب اولویت */
    private function matching(string $name): \Generator
    {
        $keys = [$name];
        // wildcard سطح دامنه: user.created ← user.*
        foreach (array_keys($this->listeners) as $pattern) {
            if (str_contains($pattern, '*')) {
                $rx = '#^' . str_replace('\*', '[^.]+', preg_quote($pattern, '#')) . '$#';
                if (preg_match($rx, $name)) { $keys[] = $pattern; }
            }
        }
        foreach ($keys as $key) {
            $priorities = $this->listeners[$key] ?? [];
            krsort($priorities, SORT_NUMERIC); // اولویت بالاتر اول
            foreach ($priorities as $list) {
                foreach ($list as $listener) { yield $listener; }
            }
        }
    }
}

// ---------------------------------------------------------------------
// Domain Event پایه (اختیاری برای DDD — سند A-08)
// ---------------------------------------------------------------------
abstract class DomainEvent
{
    public function __construct(
        public readonly \DateTimeImmutable $occurredAt = new \DateTimeImmutable(),
        public readonly string $eventId = '',
    ) {
        $this->eventId = $this->eventId === '' ? bin2hex(random_bytes(16)) : $this->eventId;
    }
}
