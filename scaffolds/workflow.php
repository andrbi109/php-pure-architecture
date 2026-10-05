<?php
declare(strict_types=1);

/**
 * گردش‌کار با جبران‌سازی (Saga) — اجرای گام‌ها به‌ترتیب و rollback در خطا
 * استفاده:
 *   $wf = (new Workflow())
 *       ->step('reserve', fn(&$ctx) => ..., retries: 2)
 *       ->step('charge',  fn(&$ctx) => ..., condition: fn($ctx) => $ctx['reserved'])
 *       ->compensate(fn($ctx) => releaseReservation($ctx));
 *   $r = $wf->run(['orderId' => 10]);  // ['ok'=>bool, 'done'=>[name...], 'failed'=>?string]
 * اگر condition($ctx) برابر false باشد گام پرش می‌شود؛ در خطای گام (پس از
 * اتمام تلاش‌های مجدد با مکث کوتاه) جبران‌سازها از آخر به اول اجرا می‌شوند.
 */

namespace Pure\State;

final class Workflow
{
    /** @var list<array{name:string, fn:callable, condition:?callable, retries:int}> */
    private array $steps = [];

    /** @var list<callable> جبران‌سازها به‌ترتیب ثبت */
    private array $compensations = [];

    /** افزودن گام با اختیار شرط پرش و تعداد تلاش مجدد */
    public function step(string $name, callable $fn, ?callable $condition = null, int $retries = 0): self
    {
        $this->steps[] = ['name' => $name, 'fn' => $fn, 'condition' => $condition, 'retries' => max(0, $retries)];
        return $this;
    }

    /** افزودن جبران‌ساز (به‌ترتیب ثبت، اجرا از آخر به اول) */
    public function compensate(callable $fn): self
    {
        $this->compensations[] = $fn;
        return $this;
    }

    /** اجرای همه‌ی گام‌ها روی زمینه‌ی مشترک و جبران‌سازی در خطا */
    public function run(array $ctx = []): array
    {
        $done = [];
        $failed = null;
        $current = null;
        try {
            foreach ($this->steps as $step) {
                $current = $step['name'];
                if ($step['condition'] !== null && !($step['condition'])($ctx)) {
                    continue; // پرش گام به دلیل شرط
                }
                $this->runStep($step, $ctx);
                $done[] = $step['name'];
            }
        } catch (\Throwable) {
            $failed = $current;
            for ($i = count($this->compensations) - 1; $i >= 0; $i--) {
                try {
                    ($this->compensations[$i])($ctx);
                } catch (\Throwable) {
                    // خطای جبران‌ساز نباید جریان را متوقف کند
                }
            }
        }
        return ['ok' => $failed === null, 'done' => $done, 'failed' => $failed];
    }

    /** اجرای یک گام با تلاش مجدد و مکث کوتاه بین تلاش‌ها */
    private function runStep(array $step, array &$ctx): void
    {
        $attempts = $step['retries'] + 1;
        for ($i = 1; $i <= $attempts; $i++) {
            try {
                ($step['fn'])($ctx);
                return;
            } catch (\Throwable $e) {
                if ($i === $attempts) {
                    throw $e; // پایان تلاش‌ها؛ خطا به بالا پرتاب می‌شود
                }
                usleep(50_000); // ۵۰ میلی‌ثانیه پیش از تلاش بعدی
            }
        }
    }
}
