<?php

declare(strict_types=1);

/**
 * Pure\Security\Csrf — CSRF امضاشده با HMAC (سند C: د،-24 / S-24)
 *
 * سه لایه:
 *  1) توکن تصادفی ذخیره در Session (random_bytes)
 *  2) امضای HMAC روی توکن با Secret اپ (توکن بدون امضا = تخلف)
 *  3) مقایسه با hash_equals (ضد Timing Attack)
 */
namespace Pure\Security;

final class Csrf
{
    private const FIELD = '_csrf';

    public function __construct(
        private readonly string $secret, // حداقل ۳۲ بایت hex — از Config/.env
        private readonly \Pure\Security\Session $session,
    ) {}

    /** تولید/خوانش توکن امضاشده‌ی فعلی session */
    public function token(): string
    {
        $raw = $this->session->get('_csrf_raw');
        if (!is_string($raw) || strlen($raw) !== 32) {
            $raw = bin2hex(random_bytes(16));
            $this->session->set('_csrf_raw', $raw);
        }
        return $raw . '.' . hash_hmac('sha256', $raw, $this->secret);
    }

    /** فیلد hidden برای فرم (Escape شده برای HTML) */
    public function hiddenField(): string
    {
        return sprintf(
            '<input type="hidden" name="%s" value="%s">',
            self::FIELD,
            htmlspecialchars($this->token(), ENT_QUOTES, 'UTF-8')
        );
    }

    /** اعتبارسنجی: از $_POST یا هدر X-CSRF-Token (برای AJAX) */
    public function validate(?string $provided = null): bool
    {
        $provided ??= ($_POST[self::FIELD] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null));
        if (!is_string($provided) || !str_contains($provided, '.')) { return false; }
        [$raw, $sig] = explode('.', $provided, 2);
        $expectedSig = hash_hmac('sha256', $raw, $this->secret);
        if (!hash_equals($expectedSig, $sig)) { return false; }           // امضا
        $sessionRaw = $this->session->get('_csrf_raw');
        return is_string($sessionRaw) && hash_equals($sessionRaw, $raw); // انطباق با session
    }

    /** میان‌بر برای endpointها: throw در صورت تخلف */
    public function requireValid(?string $provided = null): void
    {
        if (!$this->validate($provided)) {
            throw new \RuntimeException('CSRF token invalid', 403);
        }
    }

    /** Double Submit Cookie (لایه‌ی دوم — سند S-24): کوکی امضاشده + فیلد فرم */
    public function doubleSubmitCookieValue(): string
    {
        $raw = bin2hex(random_bytes(16));
        return $raw . '.' . hash_hmac('sha256', $raw, $this->secret);
    }
}
