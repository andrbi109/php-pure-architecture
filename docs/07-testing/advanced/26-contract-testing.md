# T-26 — Contract Testing

## 1. هدف (Purpose)
تضمین اینکه هر پیاده‌سازی از یک interface، دقیقاً همان رفتار قراردادی را دارد. روش: یک مجموعه‌ی تست مشترک (Contract Suite) که یک‌بار نوشته می‌شود و برای همه‌ی پیاده‌سازی‌ها اجرا می‌گردد؛ افزودن پیاده‌سازی جدید فقط یعنی ارائه‌ی آن به سوئیت — بدون کپی‌کردن حتی یک تست.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` با `scripts/test-runner.php` (T-01، ADR-0009).
- تسلط بر interface و abstract class در PHP 8.x.
- اصل وابستگی معکوس: قرارداد باید مستقل از هر پیاده‌سازی تعریف شود.

## 3. مفهوم (Concept)
قرارداد = مجموعه‌ی «وعده‌های رفتاری» یک interface: معنای هر متد و رفتارهای مرزی (کلید غایب، بازنویسی، حذف تکراری). به‌جای تکرار تست برای هر کلاس، یک `TestCase` انتزاعی می‌نویسیم که فقط متد کارخانه‌ای `createStore()` را از زیرکلاس می‌خواهد؛ هر پیاده‌سازی (حافظه، فایل، …) همان سوئیت را با خودش اجرا می‌کند و انحراف رفتاری فوراً FAIL می‌شود. تست قرارداد جای تست یکپارچگی را نمی‌گیرد: یکپارچگی تعامل دو ماژول واقعی را می‌سنجد؛ قرارداد پایبندی به وعده‌ها را — و همین جایگزینی ایمن پیاده‌سازی‌ها (LSP قابل اندازه‌گیری) را ممکن می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)
| رویکرد | هزینه‌ی نگهداشت | یکنواختی پوشش | ریسک |
|---|---|---|---|
| کپی تست برای هر پیاده‌سازی | بالا؛ نسخه‌ها Drift می‌کنند | ناهمگون | رفتارهای مرزی فراموش می‌شوند |
| سوئیت قرارداد مشترک (این سند) | پایین؛ تک‌منبع حقیقت | کامل و یکسان | ویژگی اختصاصی هر کلاس جدا تست می‌شود |
| فقط integration با پیاده‌سازی واقعی | متوسط | غیرمستقیم | کشف خطا دیر و پرهزینه |
مقایسه با جایگزین: integration test فقط یک ترکیب واقعی را می‌آزماید و به زیرساخت وابسته است؛ contract test در سطح خالص و سریع اجرا می‌شود و برای «هر» پیاده‌سازی قابل‌جایگزین تکرار می‌شود — ترکیب هر دو پوشش صحیح می‌دهد.

## 5. طراحی (Design)
- interface کوچک و صریح با phpdocِ قراردادی: `set/get/has/delete` و معنای دقیق هر حالت مرزی.
- کلاس انتزاعی `CacheStoreContractTest` با متد انتزاعی `createStore()` و چهار تست مشترک؛ چون runner کلاس‌های انتزاعی را اجرا نمی‌کند و کشفش غیربازگشتی است، قرارداد و پیاده‌سازی‌ها در یک فایل می‌مانند.
- هر پیاده‌سازی کلاس تست نهایی با پسوند `Test` دارد (الزام کشف‌کننده) و فقط `createStore()` را پیاده می‌کند؛ منابع موقت با `tearDown()` پاک‌سازی می‌شوند.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/CacheStoreContractTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

interface CacheStore
{
    public function set(string $key, string $value): void;
    public function get(string $key, string $default = ''): string; // کلید غایب => $default
    public function has(string $key): bool;
    public function delete(string $key): void; // حذف کلید غایب: بی‌اثر و بی‌خطا
}

final class InMemoryStore implements CacheStore
{
    private array $data = [];
    public function set(string $key, string $value): void { $this->data[$key] = $value; }
    public function get(string $key, string $default = ''): string { return $this->data[$key] ?? $default; }
    public function has(string $key): bool { return array_key_exists($key, $this->data); }
    public function delete(string $key): void { unset($this->data[$key]); }
}

final class FileStore implements CacheStore
{
    public function __construct(private readonly string $dir) {}
    private function path(string $key): string { return $this->dir . '/' . sha1($key) . '.txt'; }
    public function set(string $key, string $value): void
    { if (!is_dir($this->dir)) { @mkdir($this->dir, 0770, true); } file_put_contents($this->path($key), $value, LOCK_EX); }
    public function get(string $key, string $default = ''): string
    { return is_file($this->path($key)) ? (string) file_get_contents($this->path($key)) : $default; }
    public function has(string $key): bool { return is_file($this->path($key)); }
    public function delete(string $key): void { @unlink($this->path($key)); }
}

abstract class CacheStoreContractTest extends TestCase
{
    protected CacheStore $store;
    abstract protected function createStore(): CacheStore;
    protected function setUp(): void { $this->store = $this->createStore(); }

    public function test_set_then_get_roundtrip(): void
    {
        $this->store->set('user:1:name', 'زهرا');
        $this->assertTrue($this->store->has('user:1:name'));
        $this->assertSame('زهرا', $this->store->get('user:1:name'));
    }
    public function test_missing_key_returns_default(): void
    {
        $this->assertSame('fallback', $this->store->get('nope', 'fallback'));
    }
    public function test_overwrite_replaces_value(): void
    {
        $this->store->set('k', 'v1'); $this->store->set('k', 'v2');
        $this->assertSame('v2', $this->store->get('k'));
    }
    public function test_delete_is_idempotent(): void
    {
        $this->store->set('k', 'v');
        $this->store->delete('k'); $this->store->delete('k'); // بار دوم: بدون خطا
        $this->assertFalse($this->store->has('k'));
    }
}

final class InMemoryStoreTest extends CacheStoreContractTest
{
    protected function createStore(): CacheStore { return new InMemoryStore(); }
}

final class FileStoreTest extends CacheStoreContractTest
{
    private string $dir;
    protected function createStore(): CacheStore
    {
        $this->dir = sys_get_temp_dir() . '/contract-' . getmypid();
        return new FileStore($this->dir);
    }
    protected function tearDown(): void
    { foreach (glob($this->dir . '/*.txt') ?: [] as $f) { @unlink($f); } @rmdir($this->dir); }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=ContractTest
```
خروجی انتظاری:
```
== InMemoryStoreTest   (۴ PASS)
== FileStoreTest       (۴ PASS)
Tests: 8 | Passed: 8 | Failed: 0
```
سناریوی کشف خطا: اگر `FileStore::get()` به‌جای default استثنا بدهد، فقط چهار تستِ `FileStoreTest` FAIL می‌شوند؛ سوئیت مشترک تغییری نمی‌کند و محل نقض قرارداد دقیقاً محدودسازی می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- قرارداد کارایی، قفل‌گذاری هم‌روند و TTL را تضمین نمی‌کند؛ این‌ها در تست یکپارچگی/کارایی (T-33) پوشش داده شوند.
- رفتار اختصاصی هر پیاده‌سازی (مثلاً TTL در FileStore) در کلاس نهایی همان پیاده‌سازی تست شود، نه در قرارداد.
- فراموش‌کردن `tearDown()` منابع فایل باعث آلودگی اجراهای بعدی می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پوشه‌ی موقت با getmypid ایزوله و پاک‌سازی‌شده)
- [ ] اختصاصی: هر پیاده‌سازی جدید، سوئیت مشترک را بدون ویرایشِ آن پاس کند

## 10. منابع و ارجاعات (References)
- php.net — Interfaces: https://www.php.net/manual/language.oop5.interfaces.php
- php.net — Abstract classes: https://www.php.net/manual/language.oop5.abstract.php
