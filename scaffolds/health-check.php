<?php
declare(strict_types=1);

/**
 * بررسی سلامت سرویس — اجرای checkها و پاسخ JSON آماده برای لودبالانسر/کوبرنتیز
 * استفاده:
 *   $h = new HealthCheck();
 *   $h->addCheck('db', fn(): array => ['ok' => true, 'detail' => 'connected']);
 *   $h->addCheck('disk', fn(): array => ['ok' => disk_free_space('/') > 1e9]);
 *   echo $h->toJson();   // {"status":"healthy|degraded","checks":{...},"ts":"..."}
 *   $h->httpSend();      // هدر JSON + کد 200 (healthy) یا 503 (degraded)
 * هر check با try/catch ایزوله می‌شود؛ استثنا یعنی ok=false با متن خطا.
 */

namespace Pure\Infra;

use Throwable;

final class HealthCheck
{
    /** @var array<string, callable> checkهای ثبت‌شده */
    private array $checks = [];

    /** ثبت بررسی با امضای fn(): array{ok:bool, detail?:string} */
    public function addCheck(string $name, callable $fn): void
    {
        $this->checks[$name] = $fn;
    }

    /** اجرای همه‌ی بررسی‌ها با ایزوله‌سازی خطا */
    public function run(): array
    {
        $results = [];
        $healthy = true;
        foreach ($this->checks as $name => $fn) {
            try {
                $result = $fn();
                $ok = is_array($result) && ($result['ok'] ?? false) === true;
                $detail = is_array($result) ? (string) ($result['detail'] ?? '') : 'invalid check result';
            } catch (Throwable $e) {
                $ok = false;
                $detail = 'exception: ' . $e->getMessage();
            }
            $healthy = $healthy && $ok;
            $results[$name] = ['ok' => $ok, 'detail' => $detail];
        }
        return [
            'status' => $healthy ? 'healthy' : 'degraded',
            'checks' => $results,
            'ts' => date('c'),
        ];
    }

    /** خروجی JSON (برای لاگ یا CLI) */
    public function toJson(): string
    {
        $json = json_encode($this->run(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        return $json === false ? '{"status":"degraded","checks":{},"ts":null}' : $json;
    }

    /** ارسال پاسخ HTTP با Content-Type JSON و کد 200/503 */
    public function httpSend(): void
    {
        $data = $this->run();
        http_response_code($data['status'] === 'healthy' ? 200 : 503);
        header('Content-Type: application/json; charset=UTF-8');
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        echo $json === false ? '{}' : $json;
    }
}
