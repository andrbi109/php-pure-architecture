<?php

declare(strict_types=1);

/**
 * Pure\Testing — Mini Test Runner + Assertion Library (سند T-01، T-02؛ کپی scripts/test-runner.php)
 *
 * بدون وابستگی: کشف *Test.php، اجرای متدهای test*، setUp/tearDown، گزارش PASS/FAIL، exit code.
 * استفاده: bin/php scaffolds/test-runner.php [tests-dir] [--filter=Name]
 */
namespace Pure\Testing;

use Pure\Testing\TestCase;
use Pure\Testing\AssertionFailed;
use Pure\Testing\SkipTestException;

// ---------- Assertion Library ----------
class AssertionFailed extends \RuntimeException {}

/**
 * پرتاب در بدنه‌ی تست یعنی «skip» — شمرده می‌شود اما FAIL نیست (رفع F19: skip دیگر PASS نیست)
 */
class SkipTestException extends \RuntimeException {}

abstract class TestCase
{
    public function setUp(): void {}
    public function tearDown(): void {}

    protected function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(sprintf('%sexpected %s, got %s',
                $msg !== '' ? $msg . ': ' : '',
                var_export($expected, true), var_export($actual, true)));
        }
    }
    protected function assertEquals(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected != $actual) { throw new AssertionFailed($msg !== '' ? $msg : 'values not equal'); }
    }
    protected function assertTrue(bool $cond, string $msg = 'expected true'): void
    { if (!$cond) { throw new AssertionFailed($msg); } }
    protected function assertFalse(bool $cond, string $msg = 'expected false'): void
    { if ($cond) { throw new AssertionFailed($msg); } }
    protected function assertNull(mixed $v, string $msg = 'expected null'): void
    { if ($v !== null) { throw new AssertionFailed($msg); } }
    protected function assertNotNull(mixed $v, string $msg = 'expected not null'): void
    { if ($v === null) { throw new AssertionFailed($msg); } }
    protected function assertCount(int $n, array $arr, string $msg = ''): void
    { if (count($arr) !== $n) { throw new AssertionFailed(($msg ? $msg . ': ' : '') . 'expected count ' . $n . ', got ' . count($arr)); } }
    protected function assertContains(mixed $needle, array $haystack, string $msg = ''): void
    { if (!in_array($needle, $haystack, true)) { throw new AssertionFailed($msg !== '' ? $msg : 'value not in array'); } }
    protected function assertStringContains(string $needle, string $haystack, string $msg = ''): void
    { if (!str_contains($haystack, $needle)) { throw new AssertionFailed(($msg ? $msg . ': ' : '') . "string does not contain '{$needle}'"); } }
    protected function assertMatchesRegex(string $pattern, string $subject, string $msg = ''): void
    { if (preg_match($pattern, $subject) !== 1) { throw new AssertionFailed(($msg ? $msg . ': ' : '') . "regex {$pattern} failed"); } }
    protected function assertInstanceOf(string $class, mixed $obj, string $msg = ''): void
    { if (!$obj instanceof $class) { throw new AssertionFailed(($msg ? $msg . ': ' : '') . "not instance of {$class}"); } }
    protected function assertArrayHasKey(string $key, array $arr, string $msg = ''): void
    { if (!array_key_exists($key, $arr)) { throw new AssertionFailed(($msg ? $msg . ': ' : '') . "missing key '{$key}'"); } }

    /** اجرای callable و انتظار Exception خاص */
    protected function assertThrows(string $exceptionClass, callable $fn, string $msg = ''): void
    {
        try { $fn(); }
        catch (\Throwable $e) {
            if ($e instanceof $exceptionClass) { return; }
            throw new AssertionFailed(($msg ? $msg . ': ' : '') . 'wrong exception ' . $e::class);
        }
        throw new AssertionFailed(($msg ? $msg . ': ' : '') . "expected {$exceptionClass} was not thrown");
    }
}

// ---------- Runner ----------
final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private int $skipped = 0;
    /** @var string[] */ private array $failures = [];
    /** @var string[] */ private array $skips = [];

    public function runDir(string $dir, ?string $filter = null): int
    {
        // کشف بازگشتی در همه‌ی زیرپوشه‌ها (رفع F19: تست‌های tests/Unit بی‌صدا نادیده نمی‌مانند)
        $files = self::discover($dir, $filter);
        foreach ($files as $file) {
            require_once $file;
        }
        $base = realpath($dir) ?: $dir;
        $classes = [];
        foreach (get_declared_classes() as $c) {
            $ref = new \ReflectionClass($c);
            if ($ref->isSubclassOf(TestCase::class) && !$ref->isAbstract()
                && str_ends_with($c, 'Test') && $ref->getFileName() !== false
                && str_starts_with(realpath($ref->getFileName()) ?: '', $base)) {
                $classes[] = $c;
            }
        }
        sort($classes);
        foreach ($classes as $class) {
            $this->runClass($class);
        }
        $this->report();
        return $this->failed === 0 ? 0 : 1;
    }

    /** کشف بازگشتی فایل‌های *Test.php (RecursiveDirectoryIterator) */
    private static function discover(string $dir, ?string $filter): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if (!$f->isFile() || !str_ends_with($f->getFilename(), 'Test.php')) { continue; }
            if ($filter !== null && !str_contains($f->getFilename(), $filter)) { continue; }
            $out[] = $f->getPathname();
        }
        sort($out);
        return $out;
    }

    public function runClass(string $class): void
    {
        $instance = new $class();
        echo PHP_EOL . '== ' . $class . PHP_EOL;
        foreach (get_class_methods($class) as $method) {
            if (!str_starts_with($method, 'test')) { continue; }
            try {
                $instance->setUp();
                $instance->{$method}();
                $instance->tearDown();
                $this->passed++;
                echo '  PASS ' . $method . PHP_EOL;
            } catch (SkipTestException $e) {
                try { $instance->tearDown(); } catch (\Throwable) {}
                $this->skipped++;
                $this->skips[] = "{$class}::{$method}: " . $e->getMessage();
                echo '  SKIP ' . $method . ' — ' . $e->getMessage() . PHP_EOL;
            } catch (\Throwable $e) {
                try { $instance->tearDown(); } catch (\Throwable) {}
                $this->failed++;
                $this->failures[] = "{$class}::{$method}: " . $e->getMessage();
                echo '  FAIL ' . $method . ' — ' . $e->getMessage() . PHP_EOL;
            }
        }
    }

    private function report(): void
    {
        echo PHP_EOL . str_repeat('-', 50) . PHP_EOL;
        echo 'Tests: ' . ($this->passed + $this->failed + $this->skipped)
            . ' | Passed: ' . $this->passed
            . ' | Failed: ' . $this->failed
            . ' | Skipped: ' . $this->skipped . PHP_EOL;
        if ($this->skips !== []) {
            foreach ($this->skips as $s) { echo ' ~ ' . $s . PHP_EOL; }
        }
        if ($this->failures !== []) {
            foreach ($this->failures as $f) { echo ' ! ' . $f . PHP_EOL; }
        }
    }
}

// ---------- CLI entry ----------
if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === realpath(__FILE__)) {
    $dir = $argv[1] ?? 'tests';
    $filter = null;
    foreach (array_slice($argv, 2) as $a) {
        if (str_starts_with($a, '--filter=')) { $filter = substr($a, 9); }
    }
    exit((new TestRunner())->runDir($dir, $filter));
}
