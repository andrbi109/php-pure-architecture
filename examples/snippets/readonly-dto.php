<?php

declare(strict_types=1);

/**
 * readonly-dto.php — DTO تغییرناپذیر با Constructor Promotion + Named Arguments + DNF type
 * اجرا: bin/php examples/snippets/readonly-dto.php
 */

// دو قرارداد کوچک برای ترکیب DNF (Disjunctive Normal Form — PHP 8.2)
interface HasId   { public function id(): int; }
interface HasName { public function name(): string; }

/** DTO کاربر: readonly کلاس + promoted properties = یک‌بار ساخته می‌شود، هرگز تغییر نمی‌کند */
final readonly class User implements HasId, HasName
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public array $roles = ['member'],   // مقدار پیش‌فرض؛ فراخوانی با named arguments
    ) {}

    public function id(): int { return $this->id; }
    public function name(): string { return $this->name; }

    public function withRole(string $role): self
    {
        return new self(id: $this->id, name: $this->name, email: $this->email, roles: [...$this->roles, $role]);
    }
}

/** پارامتر با DNF type: ((HasId & HasName) | string | null) — سه حالت با یک امضا */
function greet((HasId & HasName) | string | null $who): string
{
    return match (true) {
        $who === null   => 'مهمان عزیز، خوش آمدید.',
        is_string($who) => "سلام {$who}!",
        default         => "سلام {$who->name()} (شناسه {$who->id()})!",
    };
}
$user = new User(id: 42, name: 'سارا', email: 'sara@example.com'); // named arguments — ترتیب آزاد
echo greet($user), PHP_EOL;          // مسیر شیء (هر دو اینترفیس)
echo greet('بازدیدکننده'), PHP_EOL;  // مسیر رشته
echo greet(null), PHP_EOL;           // مسیر null
$admin = $user->withRole('admin');   // with-er: نسخه‌ی جدید، نسخه‌ی اصلی دست‌نخورده
echo "{$admin->name()} با نقش‌ها: ", implode(', ', $admin->roles), PHP_EOL;
echo 'نسخه‌ی اصلی هنوز: ', implode(', ', $user->roles), PHP_EOL;
// تلاش برای نوشتن مستقیم روی readonly → Error (تخلف در مرز، نه باگ خاموش)
try {
    $user->name = 'دیگری';
} catch (Error $e) {
    echo 'تغییر مستقیم ممنوع: ', $e->getMessage(), PHP_EOL;
}

// خروجی نمونه:
// سلام سارا (شناسه 42)! / سلام بازدیدکننده! / مهمان عزیز، خوش آمدید.
// سارا با نقش‌ها: member, admin | نسخه‌ی اصلی هنوز: member
// تغییر مستقیم ممنوع: Cannot modify readonly property User::$name
