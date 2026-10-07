# D-18 — Health Check

## 1. هدف (Purpose)
فراهم کردن Endpoint سبک سلامت سرویس با بررسی DB/Cache/Disk و خروجی JSON استاندارد برای مصرف Load Balancer و Alerting خودکار؛ در صورت ناسالم بودن وابستگی حیاتی، پاسخ `503` صادر شود تا ترافیک از Instance خارج شود.

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/health-check.php` با کلاس `Pure\Infra\HealthCheck`
- مسیرهای runtime: `data/app.sqlite`، `storage/cache`، `storage`
- nginx با مسیر اختصاصی برای Endpoint (سند D-24)
- Load Balancer با Health Probe (سند 34-load-balancer.md)

## 3. مفهوم (Concept)
دو سطح بررسی:
- **Liveness** (سبک): «پروسه زنده است؟» — بدون لمس وابستگی؛ مناسب probe پرتکرار
- **Readiness** (عمیق): DB با `SELECT 1`، Cache با نوشتن/خواندن کلید تست، Disk با فضای آزاد و قابلیت نوشتن
خروجی JSON پایدار: `status` (ok/degraded/down) و جزئیات هر مؤلفه با `status` و `duration_ms`. کد HTTP فقط 200 یا 503 — LB فقط این دو را می‌فهمد. قاعده سبکی: هر بررسی زیر 100ms؛ Timeout صریح برای اتصال DB؛ probeها در لاگ access ثبت نمی‌شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | دقت تشخیص | هزینه هر Probe | خطر |
|---|---|---|---|
| TCP ping به DB | کم | بسیار کم | مثبت کاذب (سرویس بالا، اپ خراب) |
| SELECT 1 روی DB | متوسط | کم | قفل کوتاه ممکن در پیک ترافیک |
| بررسی کامل DB+Cache+Disk (این سند) | بالا | متوسط | فشار Endpoint روی DB (کاهش با probe interval) |
| Endpoint ایستا | هیچ | صفر | هیچ خرابی را نمی‌بیند |

مقایسه با جایگزین: ابزارهای بیرونی (UptimeRobot، blackbox exporter) تاریخچه و هشدار آماده می‌دهند ولی برای تصمیم routing، LB به Endpoint داخل خود اپ نیاز دارد؛ همین Endpoint برای هر دو مصرف می‌شود و Alerting بیرونی نیز آن را poll می‌کند.

## 5. طراحی (Design)
- قواعد جمع‌بندی: هر `down` → status=down؛ هر `degraded` → status=degraded؛ در غیر این صورت ok
- کد HTTP: ok و degraded → 200 (degraded با هشدار در لاگ)؛ down → 503
- پیکربندی LB: interval=10s، timeout=2s، unhealthy پس از 3 شکست پیاپی، healthy پس از 2 موفقیت
- Disk: هشدار وقتی فضای آزاد زیر 5%، خرابی زیر 2%

## 6. پیاده‌سازی (Implementation)
`public/health.php`:

```php
<?php
declare(strict_types=1);
// public/health.php — Endpoint سلامت (JSON) برای LB و Alerting
require __DIR__ . '/../src/autoload.php';

function ms(float $t0): float { return round((microtime(true) - $t0) * 1000, 1); }

$checks = [
    'db' => static function (): array {
        $t0 = microtime(true);
        try {
            $pdo = new PDO('sqlite:' . __DIR__ . '/../data/app.sqlite', null, null,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2.0]);
            $ok = $pdo->query('SELECT 1')->fetchColumn() === 1;
            return ['status' => $ok ? 'ok' : 'down', 'detail' => 'SELECT 1', 'ms' => ms($t0)];
        } catch (Throwable) { // PHP 8 — بدون متغیر استثنا
            return ['status' => 'down', 'detail' => 'db_error', 'ms' => ms($t0)];
        }
    },
    'cache' => static function (): array {
        $t0 = microtime(true);
        $f  = __DIR__ . '/../storage/cache/.health-' . getmypid();
        $ok = @file_put_contents($f, 'ok') !== false && @file_get_contents($f) === 'ok';
        @unlink($f);
        return ['status' => $ok ? 'ok' : 'down', 'detail' => 'write+read', 'ms' => ms($t0)];
    },
    'disk' => static function (): array {
        $t0  = microtime(true);
        $tot = (float) disk_total_space(__DIR__ . '/../storage');
        $pct = $tot > 0 ? (float) disk_free_space(__DIR__ . '/../storage') / $tot : 0.0;
        $s   = $pct > 0.05 ? 'ok' : ($pct > 0.02 ? 'degraded' : 'down');
        return ['status' => $s, 'detail' => sprintf('free_pct=%.1f', $pct * 100), 'ms' => ms($t0)];
    },
];

$overall = 'ok';
$results = [];
foreach ($checks as $name => $fn) {
    $r = $results[$name] = $fn();
    if ($r['status'] === 'down') { $overall = 'down'; }
    elseif ($r['status'] === 'degraded' && $overall !== 'down') { $overall = 'degraded'; }
}

http_response_code($overall === 'down' ? 503 : 200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['status' => $overall, 'checks' => $results, 'ts' => date('c')],
    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
```

پیکربندی nginx برای LB:

```nginx
location = /health.php {
    include fastcgi_params;
    fastcgi_pass unix:/run/php/php-fpm.sock;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    access_log off;                    # حجیم‌شدن لاگ با Probeها ممنوع (سند D-20)
    add_header Cache-Control "no-store";
}
```

قاعده LB (مفهومی):

```text
probe /health.php — interval 10s، timeout 2s، unhealthy پس از 3 شکست، healthy پس از 2 موفقیت
```

## 7. مثال استفاده (Usage)

```bash
curl -s http://127.0.0.1:8080/health.php
# خروجی انتظاری:
# {
#     "status": "ok",
#     "checks": {
#         "db":    {"status": "ok", "detail": "SELECT 1",      "ms": 1.2},
#         "cache": {"status": "ok", "detail": "write+read",    "ms": 0.4},
#         "disk":  {"status": "ok", "detail": "free_pct=62.3", "ms": 0.1}
#     },
#     "ts": "2024-06-01T09:15:00+00:00"
# }
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/health.php
# 200   (یا 503 در حالت down)
```

Alerting نمونه (با Scheduler سند D-17): Job با `every_minutes=5` همین Endpoint را صدا می‌زند؛ سه شکست پیاپی → ثبت هشدار در `storage/logs/alerts.log` و ارسال Webhook با HTTP Client خالص (سند D-19).

## 8. محدودیت‌ها و هشدارها (Limitations)
- Endpoint را Cache یا Rate limit سخت نکنید؛ LB باید آزاد به آن دسترسی داشته باشد
- Timeout هر Checker باید کوچک‌تر از Timeout LB باشد (2s < LB timeout)
- Endpoint نباید اطلاعات حساس برگرداند (مسیر فایل، نسخه PHP، DSN، پیام خام استثنا)
- در حالت down همیشه JSON معتبر برگردد؛ خود Endpoint هرگز Crash نکند

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون افشای جزئیات داخلی؛ Cache-Control: no-store)
- [ ] کد HTTP درست (200/503) برای مصرف Load Balancer

## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.json-encode.php
- php.net/manual/en/function.disk-free-space.php
- nginx.org/en/docs/http/ngx_http_upstream_module.html
- مخزن: scaffolds/health-check.php، سندهای D-17 و D-19
