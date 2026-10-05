<?php

declare(strict_types=1);

/**
 * Pure\Security\Session — مدیریت Session امن (سند C-23، S-39)
 *
 * پیش‌فرض‌های سخت: use_strict_mode، use_only_cookies، HttpOnly، SameSite=Strict، Secure.
 * Flash Messages و Regenerate ID برای Session Fixation prevention.
 */
namespace Pure\Security;

final class Session
{
    private bool $started = false;

    /** شروع امن session — قبل از هر خروجی صدا زده شود */
    public function start(array $overrides = []): self
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) { return $this; }
        $secureCookies = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off');
        $params = [
            'use_strict_mode' => true,          // ردِ session id نامعتبر
            'use_only_cookies' => true,         // بدون session id در URL
            'cookie_httponly' => true,          // JS دسترسی ندارد
            'cookie_secure' => $secureCookies,  // فقط HTTPS
            'cookie_samesite' => 'Strict',      // ضد CSRF
            'cookie_path' => '/',
            'cookie_lifetime' => 0,             // session cookie
            'gc_maxlifetime' => 7200,           // ۲ ساعت
            // رفع F18: sid_length/sid_bits_per_character از PHP 8.4 deprecated است؛
            // id پیش‌فرض CSPRNG خود PHP (random) کافی و سخت‌گیرانه است.
            ...$overrides,
        ];
        foreach ($params as $k => $v) { @ini_set('session.' . $k, (string) $v); }
        session_name('PURESESS');
        $this->started = session_start();
        if (!$this->started) { throw new \RuntimeException('session start failed'); }
        return $this;
    }

    public function id(): string { return session_id() ?: ''; }

    /** Regenerate پس از Login/تغییر سطح دسترسی (Session Fixation — سند S-01) */
    public function regenerate(): void
    {
        if (!session_regenerate_id(true)) { throw new \RuntimeException('regenerate failed'); }
    }

    public function set(string $key, mixed $value): void
    { $_SESSION[$key] = $value; }

    public function get(string $key, mixed $default = null): mixed
    { return $_SESSION[$key] ?? $default; }

    public function has(string $key): bool { return isset($_SESSION[$key]); }

    public function remove(string $key): void { unset($_SESSION[$key]); }

    /** Flash: یک‌بارمصرف — خوانده شود حذف می‌شود */
    public function flash(string $key, mixed $value = null): mixed
    {
        if ($value === null) {
            $v = $_SESSION['_flash'][$key] ?? null;
            unset($_SESSION['_flash'][$key]);
            return $v;
        }
        $_SESSION['_flash'][$key] = $value;
        return $value;
    }

    /** خروج کامل: حذف داده + کوکی + destroy */
    public function destroy(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000, 'path' => $p['path'], 'domain' => $p['domain'],
                'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'] ?? 'Strict',
            ]);
        }
        session_destroy();
        $this->started = false;
    }
}
