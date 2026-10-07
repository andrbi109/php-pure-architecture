# PERFORMANCE-CHECKLIST — چک‌لیست عملکردی قبل از Production

جزئیات هر مورد در `docs/06-performance/` (P-01 تا P-39). یادآوری sandbox: اعداد مطلق بی‌معنا هستند؛ فقط **مقایسه‌ی نسبی** قبل/بعد از بهینه‌سازی معتبر است و benchmark همیشه warmup دارد.

## ۱. Runtime و OPcache
- [ ] OPcache فعال (`opcache.enable=1`، `memory_consumption>=128`، `max_accelerated_files` بالاتر از تعداد فایل‌ها)
- [ ] Production: `opcache.validate_timestamps=0` (پس از هر deploy reload)
- [ ] Autoloader با classmap/map ثابت — بدون `file_exists` در مسیر داغ (P-03)
- [ ] اگر PHP-FPM: Preloading بررسی شده (P-04)

## ۲. حافظه و داده
- [ ] داده‌های بزرگ با Generator/Streaming پردازش می‌شوند (فایل، CSV، Cursor) (P-06)
- [ ] آرایه‌های بزرگ: `isset` روی map به‌جای `in_array`؛ `array_column` به‌جای حلقه‌ی دستی (P-08)
- [ ] concat در حلقه‌های بزرگ حذف یا با `implode`/buffer جایگزین شده (P-07)
- [ ] `memory_get_peak_usage` در تست ثبت و زیر حد معقول است (P-30)

## ۳. دیتابیس
- [ ] N+1 حذف شده (JOIN یا IN به‌جای حلقه‌ی کوئری) (P-12)
- [ ] Indexها برای WHERE/ORDER BY واقعی؛ EXPLAIN بررسی شده (P-12)
- [ ] `SELECT *` حذف؛ فقط ستون‌های لازم
- [ ] Pagination بهینه: Keyset به‌جای OFFSET بزرگ (P-15)
- [ ] Insert/Update دسته‌ای در یک Transaction (P-14)
- [ ] اتصال: Lazy، یک اتصال در هر Request، Timeout تنظیم (P-13)
- [ ] SQLite: `PRAGMA journal_mode=WAL`، `synchronous=NORMAL` (P-16)

## ۴. کش
- [ ] لایه‌ی کش برای Query/گزارش سنگین با TTL معقول (P-17)
- [ ] Cache Stampede: Lock یا jitter برای بازسازی همزمان (P-17)
- [ ] HTTP Caching: ETag/Last-Modified و 304 برای محتوای تغییر‌ناپذیر (P-20)
- [ ] Static assets: نسخه‌بندی با hash + `Cache-Control` بلندمدت (P-37)

## ۵. HTTP و پاسخ
- [ ] Responseهای بزرگ: Streaming/Chunked به‌جای ساخت کامل در حافظه (P-24)
- [ ] Compression: gzip در nginx (ترجیح) یا `ob_gzhandler` (P-23)
- [ ] فایل‌های استاتیک توسط nginx سرو می‌شوند، نه PHP (P-25)
- [ ] `X-Accel-Redirect`/`X-Sendfile` برای فایل‌های بزرگ (P-25)
- [ ] HTTP Client: timeout، retry با backoff، و در صورت نیاز موازی‌سازی (`curl_multi`/Fibers) (P-27)

## ۶. اندازه‌گیری
- [ ] Profiler سبک با `hrtime()` روی مسیرهای داغ فعال (P-28)
- [ ] Benchmark مقایسه‌ای قبل/بعد برای هر بهینه‌سازی ثبت شده (P-29)
- [ ] Threshold assertions در تست عملکردی برای جلوگیری از Regression (T-33)
- [ ] Load test با wrk/hey روی endpointهای حیاتی (در محیط production-like با nginx+FPM، نه `php -S`) (P-31)

## ۷. معماری و مقیاس
- [ ] اپ Stateless؛ Session در محل مشترک (DB/فایل اشتراکی) برای چند Worker (P-33)
- [ ] کارهای سنگین به Queue/Worker منتقل شده (P-35)
- [ ] `php -S` فقط توسعه؛ production همیشه nginx + PHP-FPM (P-31، سند محیط گام ۶)
- [ ] Read/Write split در صورت نیاز (اتصال جدا برای Replica) (P-36)

## ۸. فرانت‌اند
- [ ] Critical CSS inline؛ CSS/JS غیرمسدودکننده (P-38)
- [ ] تصاویر بهینه (resize/fallback/WebP با GD) (P-39)
- [ ] `Keep-Alive`/HTTP/2 روی nginx فعال (P-26)

## ۹. درِ نهایی
- [ ] مقایسه‌ی قبل/بعد با عدد (نسبی) ثبت شده
- [ ] هیچ بهینه‌سازی بدون اندازه‌گیری قبلی انجام نشده (Measure First)
- [ ] Performance Council تأیید کرده است
