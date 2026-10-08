<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Entity با ویژگی‌های PHP 8.x: readonly + Constructor Promotion + Enum (سند L-01)
 * Enum وضعیت در فایل خودش است: App/Models/UserStatus.php (رفع F21 — Autoloader per-class)
 */
final class User
{
    public function __construct(
        public readonly int $id = 0,
        public readonly string $name = '',
        public readonly string $email = '',
        public readonly UserStatus $status = UserStatus::Pending,
        public readonly \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
    ) {}

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }
}
