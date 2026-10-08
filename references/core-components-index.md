# ایندکس کامپوننت‌ها (Core Components Index)

فهرست کامل ۶۶ کامپوننت مرجع مخزن، گروه‌بندی‌شده در ۵ گروه. سند کامل هر کامپوننت در `docs/04-core-components/` و کد آماده در `scaffolds/` و `examples/skeleton-project/`.

| کد | گروه | کامپوننت (نام کوتاه) | داربست / محل کد |
|---|---|---|---|
| | **HTTP — چرخه‌ی درخواست (C-01..C-11)** | | |
| C-01 | HTTP | Front Controller | `templates/front-controller-template.php` |
| C-02 | HTTP | Router | `scaffolds/router.php` |
| C-03 | HTTP | Request | `scaffolds/request.php` |
| C-04 | HTTP | Response | `scaffolds/response.php` |
| C-05 | HTTP | Middleware Pipeline | `scaffolds/pipeline.php` |
| C-06 | HTTP | Session Manager | `scaffolds/session.php` |
| C-07 | HTTP | Cookie Manager | `scaffolds/response.php` |
| C-08 | HTTP | File Upload Handler | `scaffolds/request.php` |
| C-09 | HTTP | Header / CSP Builder | `scaffolds/response.php` |
| C-10 | HTTP | HTTP Client | `scaffolds/http-client.php` |
| C-11 | HTTP | Attribute Route Matcher | `scaffolds/router.php` |
| | **داده — ذخیره و بازیابی (C-12..C-23)** | | |
| C-12 | داده | Database Factory (SQLite3/MySQLi/PDO) | `scaffolds/pdo-factory.php` |
| C-13 | داده | SQLite3 Adapter | `scaffolds/pdo-factory.php` |
| C-14 | داده | Query Builder | `scaffolds/query-builder.php` |
| C-15 | داده | Repository | `scaffolds/repository.php` |
| C-16 | داده | Entity Mapper | `scaffolds/repository.php` |
| C-17 | داده | Transaction Manager | `scaffolds/transaction-manager.php` |
| C-18 | داده | Migration Runner | `docs/04-core-components/` (C-18) |
| C-19 | داده | Config | `scaffolds/config.php` |
| C-20 | داده | Env Loader | `templates/env-config.json` |
| C-21 | داده | Cache (File/APCu) | `scaffolds/cache.php` |
| C-22 | داده | FileQueue (صف فایل‌محور) | ADR-0012 + سند C-22 |
| C-23 | داده | Serializer (JSON Codec) | سند C-23 |
| | **منطق — دامنه و برنامه‌ریزی (C-24..C-32)** | | |
| C-24 | منطق | Validator | `scaffolds/validator.php` |
| C-25 | منطق | Command DTO (readonly) | ADR-0006 + سند C-25 |
| C-26 | منطق | Query Object | ADR-0006 + سند C-26 |
| C-27 | منطق | Event Dispatcher | `scaffolds/event-dispatcher.php` |
| C-28 | منطق | Listener Registry | `scaffolds/event-dispatcher.php` |
| C-29 | منطق | DI Container | `scaffolds/container.php` |
| C-30 | منطق | State Machine (Enum) | `examples/snippets/enum-state.php` |
| C-31 | منطق | Policy / Authorization | سند C-31 |
| C-32 | منطق | UseCase / Interactor | ADR-0007 + سند C-32 |
| | **نمایش — خروجی به کاربر (C-33..C-43)** | | |
| C-33 | نمایش | Native Template Engine (PHP) | `examples/skeleton-project/src/App/views/` |
| C-34 | نمایش | Layout / Blocks | `examples/skeleton-project/src/App/views/layout.php` |
| C-35 | نمایش | Escaper (ضد XSS) | سند C-35 |
| C-36 | نمایش | Form Builder | سند C-36 |
| C-37 | نمایش | Pagination | سند C-37 |
| C-38 | نمایش | Grid / Table Renderer | سند C-38 |
| C-39 | نمایش | Flash Messages | `scaffolds/session.php` |
| C-40 | نمایش | JSON Presenter | `scaffolds/response.php` |
| C-41 | نمایش | Responder Factory | ADR-0007 + سند C-41 |
| C-42 | نمایش | Asset Helper (fingerprint) | سند C-42 |
| C-43 | نمایش | Translator (I18n) | سند C-43 |
| | **زیرساخت — پشتیبانی و عملیات (C-44..C-66)** | | |
| C-44 | زیرساخت | Logger | `scaffolds/logger.php` |
| C-45 | زیرساخت | ErrorHandler | `scaffolds/error-handler.php` |
| C-46 | زیرساخت | Autoloader (PSR-4 مانند + classmap) | `scaffolds/autoloader.php` |
| C-47 | زیرساخت | Mini Test Runner | `scaffolds/test-runner.php` |
| C-48 | زیرساخت | Crypto (sodium) | `scaffolds/crypto.php` |
| C-49 | زیرساخت | Password Hasher (Argon2id) | `scaffolds/crypto.php` |
| C-50 | زیرساخت | CSRF Guard (HMAC) | `scaffolds/csrf.php` |
| C-51 | زیرساخت | Rate Limiter | `scaffolds/rate-limiter.php` |
| C-52 | زیرساخت | Clock / TimeSource | سند C-52 |
| C-53 | زیرساخت | Id Generator (ULID/UUIDv7) | سند C-53 |
| C-54 | زیرساخت | Retry / Backoff | سند C-54 |
| C-55 | زیرساخت | Circuit Breaker | سند C-55 |
| C-56 | زیرساخت | FileStore (نوشتن اتمی) | `scaffolds/cache.php` |
| C-57 | زیرساخت | Lock Manager (flock) | ADR-0012 + سند C-57 |
| C-58 | زیرساخت | Worker (pcntl/signal) | ADR-0012 + سند C-58 |
| C-59 | زیرساخت | Process Manager (PID file) | الگوی `scripts/mariadb-start.sh` |
| C-60 | زیرساخت | Health Check Endpoint | سند C-60 |
| C-61 | زیرساخت | Metrics / Stats | سند C-61 |
| C-62 | زیرساخت | OPcache Warmer | سند C-62 |
| C-63 | زیرساخت | Env Verifier | `scripts/verify-php-env.php` |
| C-64 | زیرساخت | Feature Flags | سند C-64 |
| C-65 | زیرساخت | Mailer (SMTP خام) | سند C-65 |
| C-66 | زیرساخت | Asset Pipeline | سند C-66 |

خلاصه‌ی شمارش: HTTP ۱۱ + داده ۱۲ + منطق ۹ + نمایش ۱۱ + زیرساخت ۲۳ = **۶۶ کامپوننت**.

## ارجاع‌ها

- سند کامل هر کامپوننت: `docs/04-core-components/` (یک سند به ازای هر C-XX با قرارداد API و مثال).
- داربست‌های اجرایی: `scaffolds/` (کپی مستقیم به پروژه) و اسکلت کامل `examples/skeleton-project/`.
- تصمیم‌های معماری مرتبط: `ADR/` (خصوصاً ADR-0003، ADR-0004، ADR-0005، ADR-0012).
- انتخاب معماری و نگاشت به کامپوننت‌ها: `references/architecture-selection.md`.
