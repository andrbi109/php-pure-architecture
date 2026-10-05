<?php
declare(strict_types=1);

/**
 * ماشین وضعیت — گذار وضعیت‌ها بر اساس رویداد با guard و action
 * استفاده:
 *   $sm = new StateMachine('draft', [
 *       'draft'     => ['submit' => 'review', 'discard' => 'archived'],
 *       'review'    => ['approve' => 'published', 'reject' => 'draft'],
 *       'published' => [],
 *   ]);
 *   if ($sm->can('submit')) { $sm->apply('submit'); }
 *   echo $sm->current();  // review
 * guard امضا: fn(string $from, string $event, string $to): bool — false یعنی رد گذار
 * action امضا: fn(string $from, string $to, string $event): void — پس از تغییر وضعیت
 * reset() ماشین را به وضعیت آغازین برمی‌گرداند.
 */

namespace Pure\State;

use RuntimeException;

final class StateMachine
{
    private string $state;

    /** @param array<string, array<string, string>> $transitions نگاشت fromState => [event => toState] */
    public function __construct(
        private readonly string $initial,
        private readonly array $transitions,
    ) {
        $this->state = $initial;
    }

    /** وضعیت فعلی ماشین */
    public function current(): string
    {
        return $this->state;
    }

    /** آیا رویداد در وضعیت فعلی مجاز است؟ */
    public function can(string $event): bool
    {
        return isset($this->transitions[$this->state][$event]);
    }

    /** اعمال رویداد و بازگرداندن وضعیت جدید */
    public function apply(string $event, ?callable $guard = null, ?callable $action = null): string
    {
        if (!$this->can($event)) {
            throw new RuntimeException('transition not allowed: ' . $event . ' from ' . $this->state);
        }
        $to = $this->transitions[$this->state][$event];
        if ($guard !== null && !$guard($this->state, $event, $to)) {
            throw new RuntimeException('guard rejected transition: ' . $event);
        }
        $from = $this->state;
        $this->state = $to;
        if ($action !== null) {
            $action($from, $to, $event); // Action پس از گذار موفق
        }
        return $this->state;
    }

    /** بازگشت به وضعیت آغازین */
    public function reset(): void
    {
        $this->state = $this->initial;
    }
}
