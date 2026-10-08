<?php

declare(strict_types=1);

/**
 * fiber-parallel.php — دو «تماس شبکه‌ای» موازی با Fiber؛ sleep به‌جای شبکه‌ی واقعی
 * اجرا: bin/php examples/snippets/fiber-parallel.php
 */
// URLهای fake درون-sandbox؛ تأخیر با usleep شبیه‌سازی می‌شود تا snippet آفلاین اجرا شود
$simulated = [
    ['https://api.local/users', 300],
    ['https://api.local/orders', 500],
];
// --- اجرای موازی با Fiber ---
// هر Fiber تا اولین suspend می‌رود («منتظر I/O») و زمان‌بند اصلی بعداً resume می‌کند؛
// نتیجه با مرجع (&$results) ثبت می‌شود تا به رفتار resume در بیلدهای مختلف وابسته نباشد.
$t0 = hrtime(true);
$pending = [];
$results = [];
foreach ($simulated as $i => [$url, $latencyMs]) {
    $fiber = new Fiber(function () use ($url, &$results, $i): void {
        Fiber::suspend();                  // آزادسازی کنترل: منتظر پاسخ «شبکه»
        $results[$i] = "200 OK از {$url}"; // پس از resume: پاسخ «رسیده»
    });
    $fiber->start();                       // اجرا تا اولین suspend
    $pending[] = ['fiber' => $fiber, 'deadline' => hrtime(true) + $latencyMs * 1_000_000];
}
while ($pending !== []) {
    // نزدیک‌ترین deadline را پیدا کن و فقط به‌اندازه‌ی همان صبر کن (event-loop کوچک)
    usort($pending, static fn (array $a, array $b): int => $a['deadline'] <=> $b['deadline']);
    $waitNs = max(0, $pending[0]['deadline'] - hrtime(true));
    if ($waitNs > 0) {
        usleep((int) ($waitNs / 1000));    // نانوثانیه → میکروثانیه
    }
    array_shift($pending)['fiber']->resume();
}
$parallelMs = (hrtime(true) - $t0) / 1e6;
// --- اجرای ترتیبی برای مقایسه (بدون Fiber): جمعِ تأخیرها پشت سر هم ---
$t1 = hrtime(true);
foreach ($simulated as [, $latencyMs]) {
    usleep($latencyMs * 1000);
}
$sequentialMs = (hrtime(true) - $t1) / 1e6;

// ---------------- گزارش ----------------
foreach ($results as $answer) {
    echo $answer, PHP_EOL;
}
fprintf(STDOUT, "موازی (Fiber):  %.0f ms\n", $parallelMs);
fprintf(STDOUT, "ترتیبی:         %.0f ms\n", $sequentialMs);
fprintf(STDOUT, "صرفه‌جویی:      %.0f ms (~%.0f%%)\n", $sequentialMs - $parallelMs,
    ($sequentialMs - $parallelMs) / max($sequentialMs, 1) * 100);

// خروجی نمونه (زمان‌ها کمی بسته به ماشین متغیرند):
// 200 OK از https://api.local/users
// 200 OK از https://api.local/orders
// موازی (Fiber):  500 ms
// ترتیبی:         800 ms
// صرفه‌جویی:      300 ms (~38%)
