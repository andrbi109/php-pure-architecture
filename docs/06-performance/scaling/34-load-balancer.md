# P-34 — Load Balancer Compatibility

## 1. هدف (Purpose)
آماده‌سازی اپ PHP برای کار پشت Load Balancer: انتخاب الگوی چسبندگی (**Sticky Session**) در برابر **Shared Session**، سلامت‌سنجی نودها (**Health Check**)، و پیکربندی مرجع nginx upstream تا افزودن نود دوم، رفتار اپ را تغییر ندهد.

## 2. پیش‌نیازها (Prerequisites)
- nginx روی پشته‌ی FPM (environment-setup گام ۶) — پیکربندی conceptual در همین سند
- سند P-33 (Stateless + Session در DB)؛ C-54 (Health Check endpoint)

## 3. مفهوم (Concept)
- **Sticky Session**: LB کاربر را همیشه به همان نود می‌فرستد (کوکی LB یا `ip_hash`). بدون تغییر کد کار می‌کند اما: ناپایداری در نود = از دست رفتن sessionهای نودها، توزیع نامتوازن (NAT سازمانی همه از یک IP)، و مانع مقیاس پویا.
- **Shared Session**: هر نود state را از ذخیره‌ی مشترک می‌خواند (P-33: DB با PDO)؛ هر درخواست به هر نود پاسخ کامل می‌دهد — الگوی مرجع این مخزن. Sticky فقط وقتی انتخاب شود که Shared ممکن نباشد.
- **Health Check**: nginx به‌صورت passive با `max_fails`/`fail_timeout` نود خراب را دور می‌زند؛ endpoint سبک `/health` (بدون session، بدون DB سنگین — فقط لiveness) پاسخ 200 در چند میلی‌ثانیه می‌دهد. endpoint باید شامل داده‌ی حساس نباشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | Sticky (ip_hash / cookie) | Shared Session (DB) |
|---|---|---|
| تغییر کد | صفر | هندلر session (P-33) |
| از دست رفتن state در سقوط نود | بله — sessionهای آن نود | خیر — همه‌جا در دسترس |
| توازن بار | ضعیف با NAT | کامل round-robin |
| مقیاس پویا (افزودن/حذف نود) | پرش session | شفاف |
| هزینه‌ی هر درخواست | صفر اضافه | + یک read/write DB |
| وابستگی جدید | هیچ | MariaDB موجود |

مقایسه با جایگزین: HAProxy/Pingora به‌جای nginx upstream همان مفاهیم را دارند؛ nginx چون در گام ۶ environment-setup از قبل در دسترس است مرجع است. Redis برای shared session سریع‌تر از DB است ولی سرویس اضافه (نقض ADR-0001) — در مقیاس بالا گزینه‌ی ارتقاست نه پیش‌فرض.

## 5. طراحی (Design)
- nginx upstream با دو سرور (8081/8082 → دو pool فایل FPM یا دو کانتینر)، `least_conn` و passive health (`max_fails=3 fail_timeout=10s`).
- endpoint `GET /health` با کلاس PHP سبک: فقط echo سبز + headerهای no-store؛ بدون touch به session و DB.
- route مخصوص: `/health` نباید از middlewareهای session/csrf بگذرد (early return در Front Controller).

## 6. پیاده‌سازی (Implementation)
پیکربندی nginx upstream (conceptual — `conf.d/upstream.conf`):
```nginx
upstream app_nodes {
    least_conn;                       # کم‌بارترین نود — توازن بهتر از round-robin
    server 127.0.0.1:8081 max_fails=3 fail_timeout=10s;  # نود A (passive health)
    server 127.0.0.1:8082 max_fails=3 fail_timeout=10s;  # نود B
    # sticky در صورت نیاز صرفاً با قید مجاز: hash $cookie_lbsid consistent;
    keepalive 32;                     # اتصال باز به upstream — حذف TCP handshake
}
server {
    listen 8080;
    location / {
        proxy_pass http://app_nodes;
        proxy_set_header Host $host;
        proxy_http_version 1.1;
        proxy_set_header Connection "";   # لازم برای keepalive
    }
    location = /health { return 200 "ok\n"; access_log off; }  # health مستقیم — بدون PHP
}
```
endpoint PHP برای health عمیق‌تر (در Front Controller، قبل از session):
```php
<?php
declare(strict_types=1);
namespace Pure\Http;

/** پاسخ سلامت سبک — بدون session/DB؛ فقط لiveness نود */
final class HealthResponder
{
    public function respond(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store'); // LB نباید پاسخ را cache کند
        echo 'ok';                          // بدنه‌ی ثابت — بدون اطلاعات داخلی
        exit(0);                            // early return: middlewareهای سنگین اجرا نمی‌شوند
    }
}
```

## 7. مثال استفاده (Usage)
```bash
# شبیه‌سازی دو نود: دو php -S با مسیرهای سراچ... — توجه: php -S فقط برای تمرین health؛ load واقعی با FPM (P-31)
bin/php -S 127.0.0.1:8081 -t public/ &  bin/php -S 127.0.0.1:8082 -t public/ & sleep 1
# nginx را با پیکربندی بالا restart conceptual کنید، سپس:
curl -s http://127.0.0.1:8080/health          # خروجی انتظاری: ok
curl -s http://127.0.0.1:8080/ | head -c 80   # پاسخ از نود A یا B — شفاف برای کاربر
```
خروجی انتظاری (نسبی):
```
ok
<!doctype html>...   (بدون اهمیت اینکه کدام نود پاسخ داده)
```
جدول رفتار انتظاری:
| سناریو | رفتار LB | نتیجه |
|---|---|---|
| نود A سالم | least_conn | ترافیک متوازن |
| نود A down (fail بعد از ۳ خطا) | passive fail_timeout=10s | همه به B — بدون 502 دیدنی |
| نود A برگشت | خروج از حالت fail پس از 10s | بازگشت تدریجی |
| session کاربر | shared (P-33) | هر نود پاسخ کامل |

## 8. محدودیت‌ها و هشدارها (Limitations)
- passive health فقط پس از خطای واقعی واکنش دارد؛ active health (کاوش دوره‌ای) در nginx open source وجود ندارد — در نیاز حیاتی از probe خارجی (C-54 scheduler) استفاده کنید.
- sticky با `ip_hash` در حضور NAT/موبایل‌ها توزیع را خراب می‌کند؛ کوکی LB بهتر است ولی config لایه‌ی 7 می‌خواهد.
- `keepalive` به upstream فقط با `proxy_http_version 1.1` و header خالی Connection کار می‌کند.
- در sandbox فقط یک nginx و دو پورت تمرینی دارید؛ اعداد load از این پیکربندی مطلقاً معتبر نیستند (P-31).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] endpoint سلامت فاقد داده‌ی حساس و بدون session/DB

## 10. منابع و ارجاعات (References)
- php.net — header: https://www.php.net/manual/en/function.header.php
- php.net — built-in server (فقط تمرین، هرگز load): https://www.php.net/manual/en/features.commandline.webserver.php
- پیکربندی upstream: conceptual مطابق environment-setup گام ۶ در همین مخزن (مرجع بیرونی فقط php.net)
