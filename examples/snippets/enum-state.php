<?php

declare(strict_types=1);

/**
 * enum-state.php — Enum وضعیت سفارش با متدها (canTransition با Match) + دموی چرخه‌ی وضعیت
 * اجرا: bin/php examples/snippets/enum-state.php
 */

enum OrderStatus: string
{
    case Pending   = 'pending';
    case Paid      = 'paid';
    case Shipped   = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    /** چرخه‌ی وضعیت: منبع واحد حقیقت گذارهای مجاز — یک match، صفر if تودرتو */
    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending   => $next === self::Paid || $next === self::Cancelled,
            self::Paid      => $next === self::Shipped || $next === self::Cancelled,
            self::Shipped   => $next === self::Delivered,
            self::Delivered => false, // وضعیت پایانی
            self::Cancelled => false, // وضعیت پایانی
        };
    }

    /** برچسب فارسی برای UI — باز هم match */
    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'در انتظار پرداخت',
            self::Paid      => 'پرداخت‌شده',
            self::Shipped   => 'ارسال‌شده',
            self::Delivered => 'تحویل‌شده',
            self::Cancelled => 'لغوشده',
        };
    }

    public function isFinal(): bool { return in_array($this, [self::Delivered, self::Cancelled], true); }
}
$current = OrderStatus::Pending;
echo 'شروع: ', $current->label(), ' (', $current->value, ')', PHP_EOL;

// تلاش برای گذارها؛ آخرین گذار عمداً غیرمجاز است (وضعیت پایانی)
$steps = [OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Delivered, OrderStatus::Cancelled];
foreach ($steps as $next) {
    if ($current->canTransitionTo($next)) {
        echo "  ✔ {$current->label()} → {$next->label()}", PHP_EOL;
        $current = $next;
    } else {
        echo "  ✘ گذار رد شد: {$current->label()} → {$next->label()} (وضعیت پایانی یا غیرمجاز)", PHP_EOL;
    }
}
echo 'وضعیت نهایی: ', $current->label(), ' | پایانی است: ', var_export($current->isFinal(), true), PHP_EOL;
// بازیابی از رشته‌ی ذخیره‌شده در DB با from و tryFrom (نسخه‌ی امن):
$restored = OrderStatus::from('shipped');
echo 'بازیابی از DB: ', $restored->label(), ' | tryFrom ناشناخته: ', (OrderStatus::tryFrom('unknown')?->label() ?? 'null'), PHP_EOL;
