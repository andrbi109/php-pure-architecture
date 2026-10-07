# D-33 — Disaster Recovery

## 1. هدف (Purpose)
آماده‌سازی نقشه بازیابی برای سناریوهای بحران: از انتشار معیوب تا ازدست‌رفتن سرور یا ریجن. خروجی این سند: جدول سناریو→اقدام با RTO/RPO مفهومی، یک Runbook گام‌به‌گام و الزام مانور دوره‌ای.

## 2. پیش‌نیازها (Prerequisites)
- چرخه بکاپ فعال رمزنگاری‌شده با Retention (سند D-31) و Restore آزموده (سند D-32).
- Blue-Green یا نسخه‌گذاری symlink فعال (سندهای D-27/D-28) برای بازگشت سریع.
- اسکریپت‌های مخزن: `tests/smoke-test.php`، `scaffolds/health-check.php`، `scripts/verify-php-env.php`.
- فهرست تماس تیم و دسترسی‌های اضطراری (VPN، مدیر DB، دارنده کلید بکاپ).

## 3. مفهوم (Concept)
دو سنجه محوری:
- **RTO (Recovery Time Objective)**: بیشینه زمان قابل‌قبول برای بازگشت سرویس.
- **RPO (Recovery Point Objective)**: بیشینه حجم داده قابل‌قبول ازدست‌رفتن (فاصله زمانی از آخرین بکاپ).

درجات واکنش: L1 بازگشت نرم (Rollback کد)، L2 بازگردانی اجزا (DB یا فایل)، L3 بازسازی کامل نود/ریجن. هر سناریو به یک درجه و یک Runbook مشخص گره می‌خورد؛ در بحران، تصمیم‌گیری ابداعی ممنوع است — فقط Runbook.

## 4. تحلیل گزینه‌ها (Trade-offs)
| استراتژی DR | RTO هدف | RPO هدف | هزینه | مناسب |
|---|---|---|---|---|
| بکاپ روزانه + Restore دستی (این سند) | ≤۴ ساعت | ≤۲۴ ساعت | کم | شروع استاندارد |
| بکاپ + binlog (PITR) | ≤۲ ساعت | ≤۱۵ دقیقه | متوسط | داده حساس |
| داغِ دو‌نودی (Active/Standby) | ≤۱۵ دقیقه | ≈۰ | زیاد | SLA سخت |
| برون‌سپاری به مدیریت‌شده | متغیر | متغیر | اشتراکی | بدون تیم عملیات |

مقایسه با جایگزین: Active/Standby بهترین RTO/RPO را دارد اما هم‌زمانی داده و هزینه دو نود را می‌کشد؛ برای پروژه‌های وابستگی‌صفر، ترکیب بکاپ رمزنگاری‌شده + مانور ماهانه، بیشترین اطمینان به‌ازای هر واحد هزینه را می‌دهد.

## 5. طراحی (Design)
نقشه سناریو → اقدام (لایه تصمیم):

| # | سناریو | نشانه | اقدام فوری | RTO | RPO |
|---|---|---|---|---|---|
| S1 | انتشار معیوب | Smoke FAIL / خطا پس از Deploy | Rollback سوییچ (D-27 §6.3 یا D-28) | ۵ دقیقه | ۰ |
| S2 | سقوط pool PHP | 5xx گسترده، healthz قطع | سوییچ Blue-Green به رنگ سالم | ۱۵ دقیقه | ۰ |
| S3 | خرابی دیتابیس | خطای اتصال DB | Restore از آخرین بکاپ (D-32) در DB ایزوله | ۱ ساعت | ≤۲۴ ساعت |
| S4 | نود/ریجن ازدست‌رفته | سرور پاسخ نمی‌دهد | Provision مجدد + Restore کامل + تغییر DNS | ۴ ساعت | ≤۲۴ ساعت |
| S5 | نفوذ/Compromise | هشدار امنیتی، فایل مشکوک | ایزوله، چرخش کلیدها، نسخه سالم، D-25 | ۴ ساعت | ≤۲۴ ساعت |
| S6 | حذف تصادفی داده | گزارش کاربر | Restore در Staging → استخراج جدول → درج هدفمند | ۸ ساعت | ≤۲۴ ساعت |

## 6. پیاده‌سازی (Implementation)
### 6.1 Runbook عمومی (فایل عملیاتی نگه‌داری شود)
```bash
# R1 — اعلام: وضعیت را ثبت کنید (زمان، نشانه، سناریو S1..S6)
date -u +"INCIDENT %Y-%m-%dT%H%M%SZ"
curl -s -o /dev/null -w 'healthz=%{http_code}\n' https://app.example.com/healthz

# R2 — کاهش دامنه: کدام لایه؟ (وب / PHP / DB)
curl -fsS https://app.example.com/healthz || true
mariadb -h 127.0.0.1 -u root -p"$DB_ROOT_PASS" -e "SELECT 1" || true

# R3 — اقدام مطابق جدول: S1/S2 سوییچ، S3..S6 Restore
ln -sfn /var/www/production/releases/<PREV> /var/www/production/.sw \
  && mv -T /var/www/production/.sw /var/www/production/current       # S1
bash blue-green/switch.sh blue                                        # S2
./scripts/restore.sh staging /var/backups/app/daily/app-<stamp>.enc   # S3..S6

# R4 — تأیید سلامت و بستن حادثه
bin/php tests/smoke-test.php && curl -fsS https://app.example.com/healthz
date -u +"RESOLVED %Y-%m-%dT%H%M%SZ"    # RTO واقعی = RESOLVED - INCIDENT
```

### 6.2 مانور دوره‌ای (الزامی، فصلی)
```bash
# شبیه‌سازی S3: Restore در Staging و ثبت زمان
time ./scripts/restore.sh staging /var/backups/app/daily/app-latest.enc
# معیار قبولی: RESTORE OK با FAIL=0 و مدت زیر RTO جدول
```

## 7. مثال استفاده (Usage)
```bash
# شبیه‌سازی S1: انتشار معیوب و بازگشت
bash ci/deploy.sh production dist/app-bad.tar.gz && bash blue-green/switch.sh green
curl -fsS https://app.example.com/healthz || bash blue-green/switch.sh blue
# خروجی انتظاری: پس از سوییچ بازگشتی، healthz با 200 و Smoke با FAIL=0
```
خروجی انتظاری: هر Runbook با پیام سلامت (`{"status":"ok"}` و `PASS=n FAIL=0`) بسته شود؛ زمان شروع/پایان حادثه ثبت و RTO محاسبه شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- RTO/RPO این سند «هدف» است نه «ضمانت»؛ فقط مانور واقعی آن را اثبات می‌کند.
- اگر کلید بکاپ با سرور از بین برود (سناریو S4/S5)، Restore غیرممکن است — کلید جدا نگه‌داری شود.
- تغییر DNS حین S4 تا انتشار TTL ممکن است دقیقه‌ها تأخیر داشته باشد؛ TTL را از قبل کوتاه نگه دارید.
- برای سناریو S5، پس از پاک‌سازی، گیت Hardening (D-25) و چرخش همه اسرار الزامی است.
- Runbook بدون مسئول نام‌دار بی‌اثر است؛ هر گام یک «مالک» دارد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (ایزوله‌سازی حادثه نفوذ و چرخش اسرار در Runbook)
- [ ] RTO/RPO هر سناریو مستند و با مانور سنجیده شده
- [ ] مانور Restore فصلی تقویم‌گذاری و ثبت‌شده است

## 10. منابع و ارجاعات (References)
- php.net — CLI و کد خروج: https://www.php.net/manual/en/features.commandline.php
- nginx.org — کنترل سرو و reload حین حادثه: https://nginx.org/en/docs/control.html
