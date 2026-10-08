<?php

declare(strict_types=1);

/**
 * tests/SmokeTest.php — تست نمونه‌ی اسکلت (سند T-05/T-01)
 * اجرا: bin/php scripts/test-runner.php
 */
use Pure\Testing\TestCase;

final class SmokeTest extends TestCase
{
    public function testRouterMatchesPathWithTypedParam(): void
    {
        $router = new Pure\Http\Router();
        $router->get('/users/{id:\d+}', 'handler');
        $m = $router->match('GET', '/users/42');
        $this->assertTrue(is_array($m), 'route should match');
        $this->assertSame('42', $m[1]['id']);
    }

    public function testRouterRejectsNonNumericId(): void
    {
        $router = new Pure\Http\Router();
        $router->get('/users/{id:\d+}', 'handler');
        $this->assertNull($router->match('GET', '/users/abc'));
    }

    public function testResponseJsonHasSecureFlags(): void
    {
        $res = Pure\Http\Response::json(['a' => '<b>x</b>']);
        // فلگ‌های امن (JSON_HEX_TAG|...) تگ را به \u003C تبدیل می‌کنند — نه خام
        $this->assertStringContains('\u003C', $res->body(), 'JSON باید < را با JSON_HEX_TAG امن کند');
        $this->assertFalse(str_contains($res->body(), '<b>'), 'HTML خام در خروجی JSON ممنوع است');
        $this->assertSame(200, $res->status());
    }

    public function testValidatorAcceptsValidEmail(): void
    {
        $v = (new Pure\Validation\Validator())->rules(['email' => 'required|email']);
        $this->assertTrue($v->validate(['email' => 'ali@example.com']));
    }

    public function testAutoloadedEntityUsesEnum(): void
    {
        $u = new App\Models\User(name: 'Ali', status: App\Models\UserStatus::Active);
        $this->assertTrue($u->isActive());
    }
}
