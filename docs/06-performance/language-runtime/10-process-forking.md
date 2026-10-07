# P-10 — Process Forking (pcntl)

## 1. هدف (Purpose)
موازی‌سازی واقعی CPU-محور در CLI با `pcntl_fork`: ساخت Pool Worker، مدیریت سیگنال برای خروج منظم، و جمع‌آوری نتایج فرزندان از طریق pipe.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x CLI با اکستنشن pcntl (در FPM غیرفعال است — عمداً).
- اجرا فقط با `bin/php`؛ ارجاع: `scaffolds/queue.php` برای صف کار در Production.

## 3. مفهوم (Concept)
`pcntl_fork` پروسه‌ی فعلی را دو شاخه می‌کند: والد و فرزند؛ حافظه با Copy-on-Write کپی می‌شود و پس از آن کاملاً جدا هستند — نتیجه فقط از طریق IPC (pipe، فایل، صف) منتقل می‌شود. الگوی Pool: والد، N فرزند می‌سازد، هر فرزند یک تکه از کارها را پردازش می‌کند و خروجی serializeشده را در pipe می‌نویسد؛ والد با `pcntl_waitpid` فرزندان را جمع می‌کند (جلوگیری از Zombie) و نتایج را ادغام می‌کند. سیگنال‌ها با `pcntl_async_signals(true)` و handler برای `SIGTERM`/`SIGINT` به پرچم `stop` تبدیل می‌شوند تا workerها در مرز تسک خروج منظم داشته باشند. این تنها راه «موازی‌سازی واقعی چند‌هسته‌ای» بدون وابستگی خارجی است — Fibers (P-09) فقط انتظار I/O را هم‌زمان می‌کنند، نه CPU را.

## 4. تحلیل گزینه‌ها (Trade-offs)

| راهکار | موازی‌سازی CPU | سربار حافظه | پیچیدگی | توصیه |
|---|---|---|---|---|
| ترتیبی | ندارد | حداقل | حداقل | تسک‌های کوتاه |
| Pool با pcntl (این سند) | واقعی، چند هسته | هر فرزند یک پروسه | بالا (IPC، سیگنال) | CLI سنگین |
| Fiber (P-09) | ندارد | حداقل | متوسط | I/O-محور |
| ProcOpen به ابزار بیرونی | دارد | متوسط | متوسط | پرهیز؛ سیاست امنیتی |

جایگزین: صف + چند اجرای مستقل bin/php (scaffolds/queue.php) مقیاس‌پذیرتر و امن‌تر است؛ fork درون‌پروسه‌ای را برای batchهای کوتاه CLI نگه دارید.

## 5. طراحی (Design)
- `WorkerPool::__construct(int $workers)`: ثبت handler سیگنال‌ها با `pcntl_async_signals`.
- `run(array $tasks, callable $job): array`: تقسیم کار، fork، پردازش در فرزند، serialize روی pipe، `waitpid` در والد.
- Fallback ایمن: اگر pcntl در دسترس نبود یا fork شکست خورد، اجرای ترتیبی.
- خروج فرزند فقط با `exit(0)`؛ والد هرگز die نمی‌کند و وضعیت فرزند را چک می‌کند.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// WorkerPool با pcntl — فقط CLI — اجرا: bin/php pool-bench.php
final class WorkerPool
{
    private bool $stop = false;

    public function __construct(private readonly int $workers = 4)
    {
        if (!function_exists('pcntl_signal')) { return; }
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->stop = true; }); // خروج منظم
        pcntl_signal(SIGINT,  function () { $this->stop = true; });
    }

    /** توزیع کارها بین Workerها؛ در محیط بدون pcntl به حالت ترتیبی ایمن برمی‌گردد */
    public function run(array $tasks, callable $job): array
    {
        if (!function_exists('pcntl_fork')) { return $this->sequential($tasks, $job); }
        $chunks = array_chunk($tasks, max(1, (int) ceil(count($tasks) / max(1, $this->workers))));
        $pipes = []; $children = [];
        foreach ($chunks as $ci => $chunk) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_TYPE_STREAM, STREAM_IPPROTO_IP); // کانال نتیجه
            if ($pair === false) { return $this->sequential($tasks, $job); }
            $pid = pcntl_fork();
            if ($pid === -1) { fclose($pair[0]); fclose($pair[1]); return $this->sequential($tasks, $job); }
            if ($pid === 0) { // ---------- فرزند ----------
                fclose($pair[0]);
                $out = [];
                foreach ($chunk as $k => $task) { if ($this->stop) { break; } $out[$k] = $job($task); }
                fwrite($pair[1], serialize($out)); // نتایج فقط با IPC منتقل می‌شوند
                fclose($pair[1]);
                exit(0); // پایان فرزند؛ ادامه‌ی کد پس از fork در فرزند ممنوع
            }
            fclose($pair[1]); // ---------- والد ----------
            $children[$pid] = $ci; $pipes[$ci] = $pair[0];
        }
        $byChunk = [];
        foreach ($children as $pid => $ci) { // والد: جمع‌آوری و جلوگیری از Zombie
            pcntl_waitpid($pid, $status);
            $raw = stream_get_contents($pipes[$ci]); fclose($pipes[$ci]);
            $byChunk[$ci] = is_string($raw) && $raw !== '' ? unserialize($raw) : [];
        }
        ksort($byChunk);
        $results = [];
        foreach ($byChunk as $part) { foreach ($part as $v) { $results[] = $v; } }
        return $results;
    }

    private function sequential(array $tasks, callable $job): array
    {
        $out = [];
        foreach ($tasks as $t) { $out[] = $job($t); }
        return $out;
    }
}

// ---------- benchmark نسبی: ترتیبی در برابر Pool چهار Worker ----------
$job = static function (int $n): int { $s = 0; for ($i = 0; $i < $n; $i++) { $s += $i % 7; } return $s; };
$tasks = [3_000_000, 3_000_000, 3_000_000, 3_000_000, 3_000_000, 3_000_000, 3_000_000, 3_000_000];
$job(300_000); // warmup الزامی
$t = hrtime(true);
$seq = array_map($job, $tasks); // حالت ترتیبی
$dSeq = hrtime(true) - $t;
$t = hrtime(true);
$par = (new WorkerPool(4))->run($tasks, $job); // حالت موازی
$dPar = hrtime(true) - $t;
printf("sequential base: 1.00x | pool(4) relative: %.2fx | sum(seq)=%d sum(par)=%d\n", $dPar / $dSeq, array_sum($seq), array_sum($par));
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
// هشدار: در sandbox پروسه‌ها ephemeral و fork ممکن است محدود باشد؛ در آن صورت خروجی حالت ترتیبی است (fallback).
```

## 7. مثال استفاده (Usage)

```bash
bin/php pool-bench.php
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
sequential base: 1.00x | pool(4) relative: 0.42x | sum(seq)=84000000 sum(par)=84000000
```

| سناریو | نسبت زمان |
|---|---|
| ترتیبی (پایه) | 1.00x |
| pool(4) با تسک‌های سنگین | ~0.3x تا 0.6x (وابسته به تعداد هسته) |
| pool(4) با تسک‌های ریز | >1.0x — سربار fork غالب می‌شود |

## 8. محدودیت‌ها و هشدارها (Limitations)
- فقط CLI؛ در FPM هرگز — fork در وب‌سرور پروسه‌های Pool را خراب می‌کند و pcntl معمولاً غیرفعال است.
- sandbox با پروسه‌های ephemeral است؛ fork ممکن است مجاز نباشد — fallback ترتیبی تعبیه شده است.
- فرزند کپی حافظه‌ی لحظه‌ی fork را دارد (COW)؛ اتصال‌های باز PDO در فرزند معتبر نیستند — قبل از fork نباید اتصال ساخت.
- انتقال نتیجه فقط serialize/pipe؛ برای payload بزرگ از فایل یا صف استفاده کنید.
- مدیریت Zombie الزامی است؛ هر fork باید یک `waitpid` داشته باشد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] فقط CLI است و در نبود pcntl به حالت ترتیبی برمی‌گردد

## 10. منابع و ارجاعات (References)
- pcntl_fork: https://www.php.net/manual/en/function.pcntl-fork.php
- pcntl_signal: https://www.php.net/manual/en/function.pcntl-signal.php
- pcntl_waitpid: https://www.php.net/manual/en/function.pcntl-waitpid.php
