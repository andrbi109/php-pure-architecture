# راهنمای ارجاعی: چک‌لیست عملکردی (نسخه‌ی کوتاه)

ورودی سریع ایجنت‌ها؛ نسخه‌ی کامل: `PERFORMANCE-CHECKLIST.md` (ریشه) و اسناد `docs/06-performance/` (P-01 تا P-39).

## قاعده‌ی طلایی sandbox
اعداد مطلق بی‌معنا هستند — فقط **مقایسه‌ی نسبی** قبل/بعد از بهینه‌سازی معتبر است؛ همیشه warmup (۱۰-۲۰ درخواست اول discard) و مدت کافی (چند ثانیه) — P-29.

## ده مورد پرتکرار
| # | آیتم | سند |
|---|---|---|
| 1 | OPcache فعال؛ در Production `validate_timestamps=0` | P-01 |
| 2 | Autoloader با classmap؛ بدون `file_exists` در مسیر داغ | P-03 |
| 3 | داده‌ی بزرگ با Generator/Streaming | P-06 |
| 4 | N+1 حذف؛ Index و EXPLAIN بررسی | P-12 |
| 5 | Pagination با Keyset به‌جای OFFSET بزرگ | P-15 |
| 6 | SQLite: WAL + synchronous=NORMAL | P-16 |
| 7 | کش برای Query/گزارش سنگین + ضد Stampede | P-17 |
| 8 | HTTP Caching: ETag/304؛ assets با نسخه‌ی hash | P-20، P-37 |
| 9 | کارهای سنگین به Queue/Worker | P-35 |
| 10 | benchmark واقعی فقط روی nginx+FPM (گام ۶ سند محیط)، نه `php -S` | P-31 |

## ابزارهای مخزن
- Profiler سبک: `hrtime(true)` (P-28، C-57) — Benchmark harness: P-29 — Load test: wrk در `opt/wrk` (گام ۷ سند محیط).
- درِ نهایی: هر بهینه‌سازی باید «قبل/بعد» عددی (نسبی) داشته باشد؛ بدون اندازه‌گیری، بهینه‌سازی ممنوع.
