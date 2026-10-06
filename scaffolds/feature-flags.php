<?php
declare(strict_types=1);

/**
 * پرچم‌های قابلیت (Feature Flags) — فعال‌سازی کلی، درصدی و کاربران خاص
 * استفاده:
 *   $flags = new FeatureFlags([
 *       'new-ui' => ['enabled' => true, 'percentage' => 25],  // ۲۵٪ کاربران
 *       'beta'   => ['enabled' => true, 'users' => [42, 99]], // کاربران صریح
 *       'dark'   => ['enabled' => false],                     // خاموش
 *   ]);
 *   if ($flags->enabled('new-ui', ['user_id' => '42'])) { ... }
 * درصد بر اساس crc32(user_id) % 100 پایدار است (یک کاربر همیشه همان نتیجه).
 * بدون user_id کلید از نام پرچم ساخته می‌شود؛ پرچم ناشناخته پیش‌فرض false است.
 */

namespace Pure\Infra;

final class FeatureFlags
{
    /** @var array<string, bool> overrideهای موقت برای تست‌ها */
    private array $overrides = [];

    /** @param array<string, array{enabled?:bool, percentage?:int, users?:list<int|string>}> $flags */
    public function __construct(
        private readonly array $flags,
    ) {
    }

    /** آیا پرچم برای این زمینه فعال است؟ (پیش‌فرض false) */
    public function enabled(string $name, array $context = []): bool
    {
        if (array_key_exists($name, $this->overrides)) {
            return $this->overrides[$name];
        }
        $flag = $this->flags[$name] ?? null;
        if (!is_array($flag) || ($flag['enabled'] ?? false) !== true) {
            return false;
        }
        $userId = $context['user_id'] ?? null;
        // کاربران صریح همیشه فعال‌اند
        $allowed = array_map('strval', (array) ($flag['users'] ?? []));
        if ($userId !== null && in_array((string) $userId, $allowed, true)) {
            return true;
        }
        // انتشار درصدی پایدار بر اساس crc32
        $percentage = (int) ($flag['percentage'] ?? 100);
        if ($percentage >= 100) {
            return true;
        }
        if ($percentage <= 0) {
            return false;
        }
        $bucket = crc32((string) ($userId ?? $name)) % 100;
        return $bucket < $percentage;
    }

    /** override برای تست‌ها (مستقل از تعریف پرچم) */
    public function overrideForTests(string $name, bool $enabled): void
    {
        $this->overrides[$name] = $enabled;
    }

    /** تعریف کامل همه‌ی پرچم‌ها */
    public function all(): array
    {
        return $this->flags;
    }
}
