# PS-01 — ساختار استاندارد پروژه

## 1. هدف (Purpose)
این سند چیدمان کامل پوشه‌های یک پروژه‌ی PHP 8.x خالص را تعریف می‌کند: «فقط public/ به وب سرو می‌شود» و کد، پیکربندی و داده در خارج از webroot می‌مانند. هدف، یک ساختار یکنواخت است که ایجنت‌ها و انسان‌ها در هر پروژه‌ای فوراً مسیر هر چیزی را بدانند و امنیت لایه‌ی فیزیکی (جدایی webroot از src) به‌صورت پیش‌فرض برقرار باشد. مرجع متنی همین ساختار در `templates/project-structure.txt` نگهداری می‌شود و اسکلت آماده در `examples/skeleton-project` قابل کپی است.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 به‌صورت `bin/php` (سند 0-2)؛ سرور توسعه: `bin/php -S`.
- خواندن `SECURITY-CHECKLIST.md` و سند PS-02 (autoloader) پس از این سند.
- آشنایی با Front Controller (الگوی شماره‌ی ۱ در `ARCHITECTURE-MATRIX.md`).

## 3. مفهوم (Concept)
هسته‌ی طراحی یک قانون است: مرز فیزیکی (Webroot فقط `public/`) + مرز منطقی (namespaceها) + مرز داده (پوشه‌های غیرعمومی). وب‌سرور یا باید از ریشه‌ی `public` سرو کند یا برای مسیرهای حساس صریحاً `deny` بدهد؛ هر دو لایه در §5 آمده‌اند. همه‌ی ورودی‌های HTTP از `public/index.php` (Front Controller) عبور می‌کنند تا هیچ فایل PHP دیگری مستقیماً قابل فراخوانی نباشد.

پوشه‌های `data/`، `storage/` و `var/` عمداً خارج از webroot هستند: دیتابیس SQLite، فایل‌های صف/کش، آپلودهای کاربر و لاگ‌ها نباید با URL قابل دانلود باشند؛ سرو محتوای آپلودی فقط با استریم کنترل‌شده از طریق PHP انجام می‌شود. همین قاعده برای `.env` شدیدتر است: در ریشه‌ی پروژه، خارج از webroot، با `chmod 600` و خارج از گیت.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم این مخزن |
|---|---|---|---|
| webroot = ریشه‌ی پروژه | ساده، بدون config | src و .env قابل دانلود با URL | ممنوع — deny کامل |
| webroot = public/ | مرز فیزیکی + آزادی چیدمان | نیاز به تنظیم وب‌سرور | انتخاب پیش‌فرض |
| همه‌چیز در src/ و deny با وب‌سرور | ساده برای dev | پیکربندی فراموش‌شده = فاش شدن | deny به‌عنوان لایه‌ی دوم، نه اول |
| آپلود در public/uploads | سرو سریع استاتیک | اجرای فایل آپلودی، مسیر traversal | storage/ خارج از webroot |

مقایسه با جایگزین: فریم‌ورک‌ها همان «public/ + Front Controller» را enforce می‌کنند؛ ما همان قاعده را بدون فریم‌ورک با config صریح nginx/Apache اعمال می‌کنیم (§5).

## 5. طراحی (Design)
درخت استاندارد (مطابق `templates/project-structure.txt`):

```
<project-root>/
├── public/               ← webroot تنها؛ تنها نقطه‌ی دسترس‌پذیر از وب
│   ├── index.php         ← Front Controller: تنها نقطه‌ی ورود HTTP
│   └── assets/           ← css/js/تصاویر عمومی (سرو مستقیم وب‌سرور)
├── src/
│   ├── autoload.php      ← ثبت spl_autoload_register (سند PS-02)
│   ├── App/              ← کد پروژه با namespace App\ (Controller/Domain/Infrastructure)
│   └── Pure/             ← scaffoldهای کپی‌شده با namespace Pure\
├── config/               ← پیکربندی آرایه‌ای: config.php، dev.php، prod.php (سند PS-03)
├── scripts/              ← ابزار CLI: serve.sh، test-runner.php، مهاجرت
├── tests/                ← Unit/ و Integration/ و Feature/ (سند T-01)
├── data/                 ← دیتابیس SQLite، صف، کش — خارج از webroot؛ gitignore
├── storage/              ← فایل‌های آپلودی کاربر — خارج از webroot؛ سرو با استریم PHP
├── var/log/              ← لاگ اپلیکیشن — خارج از webroot؛ gitignore
└── .env                  ← Secretها — ریشه، chmod 600، هرگز commit (سند S-43)
```

دلیل هر پوشه: `public/` مرز فیزیکی وب؛ `src/` کد با autoloader دستی؛ `config/` جدا از کد تا deploy بتواند override کند؛ `scripts/` تنها محل اجرای CLI؛ `tests/` آینه‌ی ساختار src؛ `data|storage|var` سه انواع داده‌ی runtime با lifecycle متفاوت (بازتولیدشدنی / کاربر-محور / ثبت‌شده).

پیکربندی nginx — webroot صریح + deny دفاعی:

```nginx
server {
    listen 8080;
    root /var/www/app/public;                       # فقط public/ سرو می‌شود
    index index.php;
    location / { try_files $uri /index.php?$query_string; }  # Front Controller
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/var/www/app/opt/php-fpm.sock;
    }
    location ~ ^/(src|config|data|storage|var|scripts|tests)/ { deny all; }  # دفاع دوم
    location ~ /\. { deny all; }                    # .env و همه‌ی dotfileها
}
```

پیکربندی Apache — vhost + `.htaccess` دفاعی:

```apache
<VirtualHost *:8080>
    DocumentRoot "/var/www/app/public"
    <Directory "/var/www/app">
        Require all denied                          # کل پروژه بسته؛ فقط public باز
    </Directory>
    <Directory "/var/www/app/public">
        Require all granted
        RewriteEngine On
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteRule ^ index.php [QSA,L]             # Front Controller
    </Directory>
</VirtualHost>

# public/.htaccess — حتی اگر vhost اشتباه تنظیم شده باشد:
RewriteEngine On
RewriteRule ^(src|config|data|storage|var|scripts|tests)/ - [F,L]
RewriteRule ^\.env$ - [F,L]
```

سرور توسعه (`php -S`) فقط یک webroot می‌پذیرد: `bin/php -S 127.0.0.1:8000 -t public` — همین `-t public` خودش مرز فیزیکی است؛ هیچ deny اضافی لازم نیست چون مسیرهای فیزیکی بیرون webroot سرو نمی‌شوند.

## 6. پیاده‌سازی (Implementation)
حداقل فایل‌های ساختار — Front Controller و نقطه‌ی تست:

```php
<?php declare(strict_types=1);
/** public/index.php — Front Controller؛ تنها نقطه‌ی ورود HTTP (سند PS-01) */
require dirname(__DIR__) . '/src/autoload.php';     // autoloader دستی (سند PS-02)
require dirname(__DIR__) . '/config/boot.php';      // پیکربندی + اعتبارسنجی (سند PS-03)
// Router/Middleware/Controller: طبق معماری انتخابی در ARCHITECTURE-MATRIX.md
header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: DENY');                    // نمونه‌ی هدر امنیتی پایه
echo 'OK';
```

```php
<?php declare(strict_types=1);
/** src/autoload.php — ثبت نگاشت App\ و Pure\ (کد کامل: سند PS-02) */
require __DIR__ . '/Pure/Autoload/Autoloader.php';
Pure\Autoload\Autoloader::register([
    'App\\'  => __DIR__ . '/App',
    'Pure\\' => __DIR__ . '/Pure',
]);
```

قواعد پیاده‌سازی: (۱) هر فایل PHP با کلاس، نام فایلش = نام کلاس (PascalCase.php). (۲) `.gitignore`: `data/`، `storage/`، `var/`، `.env` — ولی `data/.gitkeep` بماند تا ساختار مخزن حفظ شود. (۳) آپلودها هرگز مستقیم از storage/ سرو نمی‌شوند؛ سرو فقط با Response کنترل‌شده و مسیر whitelist‌شده. (۴) permissions: پوشه‌های داده `0750`، فایل‌های حساس `0600`.

## 7. مثال استفاده (Usage)
```bash
cd examples/skeleton-project          # یا پروژه‌ی تازه‌ساخته با همین چیدمان
bash scripts/serve.sh &               # bin/php -S 127.0.0.1:8000 -t public
sleep 1

curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/                  # 200 — Front Controller
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/src/autoload.php  # 404 — بیرون webroot
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/config/config.php # 404 — بیرون webroot
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/.env              # 404 — بیرون webroot
kill %1
```
خروجی انتظاری: فقط مسیر اول `200` است؛ سه مورد بعدی `404` — چون `php -S` با `-t public` فیزیکی از آن‌ها سرو نمی‌کند و nginx/Apache با §5 دو لایه‌ی deny دارند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- اجرای `bin/php -S` بدون `-t public` (یا از ریشه‌ی پروژه) کل ساختار را فاش می‌کند — مطلقاً ممنوع؛ در scripts/serve.sh قفل شده است.
- deny در وب‌سرور جایگزین مرز فیزیکی نیست؛ لایه‌ی دوم است — اگر webroot اشتباه شد deny مانع فاش شدن می‌شود ولی طراحی صحیح webroot=public است.
- `php -S` تک‌نخی و فقط برای توسعه است؛ production-like: nginx + PHP-FPM (سند 0-2 گام ۶).
- symlink خروج‌دهنده از public/ به src/ الگوی مرز را می‌شکند؛ ممنوع مگر با دلیل مستند در ADR.
- .env در git هردفعه چک شود؛ pattern آن در .gitignore پروژه الزامی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] curl روی /src، /config و /.env کد غیر 200 می‌دهد (بخش §7 سبز است)

## 10. منابع و ارجاعات (References)
- سرور توسعه‌ی CLI و PHP_CLI_SERVER_WORKERS: https://www.php.net/manual/en/features.commandline.webserver.php
- مقدمه‌ی امنیت PHP: https://www.php.net/manual/en/security.php
- نکات نصب/فایل‌سیستم (permissions): https://www.php.net/manual/en/security.filesystem.php
- header(): https://www.php.net/manual/en/function.header.php
