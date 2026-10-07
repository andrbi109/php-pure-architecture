# D-35 — Docker Compose

## 1. هدف (Purpose)
هم‌نشینی کامل هدف دیپلوی در یک فایل Compose: PHP-FPM (ایمیج سند D-34)، Nginx و MariaDB با healthcheck و شبکه داخلی. **صراحت مهم: کد پروژه هیچ وابستگی به Docker ندارد** — Docker فقط یک «هدف دیپلوی» است و همه اسکریپت‌ها بدون آن با `bin/php` اجرا می‌شوند.

## 2. پیش‌نیازها (Prerequisites)
- Docker Engine + Docker Compose v2 (فقط روی میزبان دیپلوی).
- ایمیج PHP از سند D-34 (`docker/Dockerfile`) و پیکربندی Nginx زیر.
- فایل `.env` کنار compose با `DB_PASS`، `DB_ROOT_PASS` (هرگز در Git).

## 3. مفهوم (Concept)
سه سرویس، یک شبکه داخلی؛ فقط Nginx پورت عمومی دارد:
- **php**: ایمیج پروژه؛ `/var/www/app` + volume مشترک `php-public` تا Nginx فایل‌های static را مستقیم سرو کند.
- **nginx**: تصویر رسمی با پیکربندی mount شده؛ fastcgi به نام سرویس `php:9000`.
- **db**: MariaDB با volume داده و healthcheck آماده‌سازی؛ کد با متغیرهای محیطی `DB_*` وصل می‌شود.

چون اپ وابستگی صفر دارد، هیچ image build اضافه، هیچ init container و هیچ مهاجرت خودکار در Compose نیست — مهاجرت با اسکریپت مخزن جدا اجرا می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه شبکه PHP↔Nginx | مزیت | ریسک | انتخاب |
|---|---|---|---|
| fastcgi_pass به نام سرویس (این سند) | ساده، بدون TCP host | وابستگی DNS Compose | پیش‌فرض |
| Unix socket با volume مشترک | سریع‌تر | مجوز و مسیر مشترک | بار بالا |
| پورت host (9001:9000) | دیباگ آسان | افشای PHP-FPM | فقط توسعه |

مقایسه با جایگزین: deploy بدون کانتینر (سندهای D-27/D-28) کنترل بیشتر و ریسک کمتری برای مهاجرت دیتابیس دارد؛ Compose هم‌نمی‌سازی محیط و دیپلوی تک‌نودی را می‌دهد اما پیچیدگی هم‌زمانی volume را اضافه می‌کند — انتخاب بر اساس زیرساخت، نه مد.

## 5. طراحی (Design)
- فایل‌ها: `docker/docker-compose.yml`، `docker/nginx-app.conf`، `.env` (بیرون Git).
- volume نام‌دار `php-public`: با اولین اجرا از ایمیج پر می‌شود و Nginx فقط `:ro` می‌خواند.
- secrets: کلید بکاپ از فایل محلی (`backup_key`) فقط به سرویس php.
- healthcheck هر سه سرویس؛ `depends_on` با شرط سلامت DB.

## 6. پیاده‌سازی (Implementation)
### 6.1 docker/docker-compose.yml
```yaml
services:
  php:
    build: { context: .., dockerfile: docker/Dockerfile }
    image: app-php:prod
    restart: unless-stopped
    environment:
      APP_ENV: production
      DB_HOST: db
      DB_NAME: appdb
      DB_USER: app
      DB_PASS: ${DB_PASS:?set in .env}
      BACKUP_KEY_FILE: /run/secrets/backup_key
    secrets: [backup_key]
    volumes:
      - php-public:/var/www/app/public
      - php-logs:/var/log/php
    depends_on:
      db: { condition: service_healthy }
    healthcheck:
      test: ["CMD-SHELL", "php scaffolds/health-check.php >/dev/null || exit 1"]
      interval: 30s
      timeout: 5s
      retries: 3

  nginx:
    image: nginx:1.27-alpine
    restart: unless-stopped
    ports: ["8080:80"]
    volumes:
      - ./nginx-app.conf:/etc/nginx/conf.d/default.conf:ro
      - php-public:/var/www/app/public:ro
    depends_on: [php]

  db:
    image: mariadb:11.4
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: appdb
      MARIADB_USER: app
      MARIADB_PASSWORD: ${DB_PASS:?set in .env}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASS:?set in .env}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      timeout: 5s
      retries: 5

volumes:
  php-public: {}
  php-logs: {}
  db-data: {}

secrets:
  backup_key: { file: ./backup.key }
```

### 6.2 docker/nginx-app.conf
```nginx
server {
    listen 80;
    root /var/www/app/public;
    index index.php;
    server_tokens off;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    location / { try_files $uri /index.php?$query_string; }
    location ~ \.php$ {
        fastcgi_pass php:9000;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /var/www/app/public$fastcgi_script_name;
        fastcgi_read_timeout 30s;
    }
}
```

## 7. مثال استفاده (Usage)
```bash
cp .env.example .env && echo "DB_PASS=... ; DB_ROOT_PASS=..." >> .env
docker compose -f docker/docker-compose.yml up -d --build
docker compose -f docker/docker-compose.yml ps            # هر سه: healthy/running
curl -fsS http://localhost:8080/healthz                    # پاسخ 200 با status ok
docker compose -f docker/docker-compose.yml exec php php tests/smoke-test.php
# خروجی انتظاری: [smoke] نتیجه: PASS=n FAIL=0
```
خروجی انتظاری: سه سرویس healthy؛ `healthz` از میزبان پاسخ ۲۰۰؛ Smoke داخل کانتینر با کد خروج ۰.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `.env` و `backup.key` هرگز commit نشوند؛ فقط در میزبان دیپلوی.
- volume `php-public` فقط در نخستین ساخت از ایمیج پر می‌شود؛ تغییر کد نیازمند `up -d --build` است.
- این سناریو تک‌نودی است؛ مقیاس‌پذیری واقعی در لایه لود‌بالانسر (سند P-34) معنا دارد.
- مهاجرت دیتابیس خودکار در `up` نیست — آگاهانه؛ با اسکریپت مخزن و کنترل اپراتور اجرا کنید.
- بازهم: کد پروژه به Docker وابسته نیست — حذف Compose، هیچ اسکریپتی را نمی‌شکند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php (و php داخل کانتینر)
- [ ] امن (فقط nginx پورت دارد، اسرار با secrets/.env)
- [ ] healthcheck هر سه سرویس تعریف و فعال است
- [ ] کد پروژه هیچ وابستگی به Docker ندارد

## 10. منابع و ارجاعات (References)
- php.net — CLI و متغیرهای محیطی: https://www.php.net/manual/en/features.commandline.php
- nginx.org — ngx_http_fastcgi_module و try_files: https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html
- nginx.org — راهنمای نصب و پیکربندی: https://nginx.org/en/docs/
