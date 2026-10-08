<?php

declare(strict_types=1);

/**
 * match-dispatch.php — Match به‌عنوان dispatcher رویدادها (چند نوع رویداد → رفتار)
 * اجرا: bin/php examples/snippets/match-dispatch.php
 */

// انواع رویداد (شبیه‌سازی ورودی از صف/HTTP — string-backed Enum)
enum EventType: string
{
    case UserRegistered = 'user.registered';
    case OrderPaid      = 'order.paid';
    case OrderRefunded  = 'order.refunded';
}

// Payload رویداد به‌صورت DTO تغییرناپذیر؛ نام کلاس AppEvent است چون «Event» با کلاس هم‌نامِ ext/event تداخل دارد.
final readonly class AppEvent
{
    public function __construct(
        public EventType $type,
        public string $subjectId,
        public int $amount,
    ) {}
}

// Dispatcher: یک match به‌جای if/switch تودرتو؛ match پیش‌فرض exhaustive است و case گم‌شده را با UnhandledMatchError می‌گیرد.
function dispatch(AppEvent $event): string
{
    return match ($event->type) {
        EventType::UserRegistered => "خوش‌آمد به کاربر {$event->subjectId}؛ ایمیل خوش‌آمد در صف.",
        EventType::OrderPaid      => "سفارش {$event->subjectId} پرداخت شد؛ مبلغ {$event->amount} در حسابداری ثبت شد.",
        EventType::OrderRefunded  => "بازگشت وجه سفارش {$event->subjectId}؛ مبلغ {$event->amount} معکوس شد.",
    };
}
$events = [
    new AppEvent(EventType::UserRegistered, 'user-42', 0),
    new AppEvent(EventType::OrderPaid, 'order-1001', 250_000),
    new AppEvent(EventType::OrderRefunded, 'order-1001', 250_000),
];
foreach ($events as $event) {
    echo '[', $event->type->value, '] ', dispatch($event), PHP_EOL;
}

// match با شرط مرکب (match(true)): دسته‌بندی مبلغ برای گزارش
foreach ([15_000, 400_000, 90_000] as $amount) {
    $bucket = match (true) {
        $amount < 50_000  => 'ریز',
        $amount < 300_000 => 'متوسط',
        default           => 'بزرگ',
    };
    echo "مبلغ {$amount} → دسته‌ی {$bucket}", PHP_EOL;
}

// خروجی نمونه:
// [user.registered] خوش‌آمد به کاربر user-42؛ ایمیل خوش‌آمد در صف.
// [order.paid] سفارش order-1001 پرداخت شد؛ مبلغ 250000 در حسابداری ثبت شد. / [order.refunded] بازگشت وجه سفارش order-1001؛ مبلغ 250000 معکوس شد.
// مبلغ 15000 → ریز | مبلغ 400000 → بزرگ | مبلغ 90000 → متوسط
