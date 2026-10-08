# INDEX — فهرست تمام اسناد مخزن

این فایل به‌صورت مکانیکی از محتوای واقعی مخزن تولید شده است. شمارش‌های رسمی در `RULES.json` هستند.

## فایل‌های ریشه

- [README.md](README.md)
- [SKILL.md](SKILL.md)
- [AGENTS.md](AGENTS.md)
- [RULES.json](RULES.json)
- [MCP.md](MCP.md)
- [manifest.json](manifest.json) — متادیتای نصب مهارت
- [INDEX.md](INDEX.md)
- [CHANGELOG.md](CHANGELOG.md)
- [ARCHITECTURE-MATRIX.md](ARCHITECTURE-MATRIX.md)
- [COMPONENTS-MATRIX.md](COMPONENTS-MATRIX.md)
- [SECURITY-CHECKLIST.md](SECURITY-CHECKLIST.md)
- [PERFORMANCE-CHECKLIST.md](PERFORMANCE-CHECKLIST.md)

## نمای کلی و محیط توسعه (2 سند — 0-1 … 0-2)

- [0-2 — راه‌اندازی محیط توسعه PHP در Sandbox (بدون Root)](docs/00-overview/environment-setup.md)
- [0-1 — خلاصه‌ی تحقیق (Research Summary): PHP خالص در Sandbox](docs/00-overview/research-summary.md)

## کاتالوگ معماری‌ها — ۱۶ سبک معماری + ۱ سند کاتالوگ (README) = ۱۷ سند در docs/01-architecture/styles (A-01 … A-16)

- [کاتالوگ معماری‌ها (Architecture Styles Catalog)](docs/01-architecture/styles/README.md)
- [A-03 — معماری ADR (Action-Domain-Responder)](docs/01-architecture/styles/adr/adr.md)
- [A-15 — Branch by Abstraction](docs/01-architecture/styles/branch-by-abstraction/branch-by-abstraction.md)
- [A-04 — معماری Clean / Hexagonal (Ports & Adapters)](docs/01-architecture/styles/clean-hexagonal/clean-hexagonal.md)
- [A-06 — معماری CQRS](docs/01-architecture/styles/cqrs-event-sourcing/cqrs.md)
- [A-07 — معماری Event Sourcing](docs/01-architecture/styles/cqrs-event-sourcing/event-sourcing.md)
- [A-08 — DDD](docs/01-architecture/styles/ddd/ddd.md)
- [A-12 — معماری Event-Driven (سبک)](docs/01-architecture/styles/event-driven/event-driven.md)
- [A-16 — Front Controller](docs/01-architecture/styles/front-controller/front-controller.md)
- [A-01 — معماری لایه‌ای (Layered Architecture)](docs/01-architecture/styles/layered/layered.md)
- [A-10 — Microkernel / Plugin](docs/01-architecture/styles/microkernel-plugin/microkernel-plugin.md)
- [A-13 — معماری Microservices سبک در PHP خالص](docs/01-architecture/styles/microservices-light/microservices-light.md)
- [A-09 — Modular Monolith](docs/01-architecture/styles/modular-monolith/modular-monolith.md)
- [A-02 — معماری MVC در PHP خالص](docs/01-architecture/styles/mvc/mvc.md)
- [A-11 — Pipeline / Middleware](docs/01-architecture/styles/pipeline-middleware/pipeline-middleware.md)
- [A-14 — Strangler Fig (مهاجرت تدریجی از Legacy)](docs/01-architecture/styles/strangler-fig/strangler-fig.md)
- [A-05 — معماری Vertical Slice](docs/01-architecture/styles/vertical-slice/vertical-slice.md)

## ویژگی‌های PHP 8.x (3 سند — L-01 … L-03)

- [L-02 — ویژگی‌های PHP 8.x در خدمت معماری](docs/02-language-features/features-for-architecture.md)
- [L-03 — PHP 8.4 در معماری: Property Hooks و Asymmetric Visibility](docs/02-language-features/php84-deep-dive.md)
- [L-01 — کاتالوگ ویژگی‌های PHP 8.0 تا 8.4](docs/02-language-features/php8x-feature-catalog.md)

## ساختار پروژه (3 سند — PS-01 … PS-03)

- [PS-02 — Autoload دستی و Namespaceها](docs/03-project-structure/autoloading-and-namespaces.md)
- [PS-03 — مدیریت Config](docs/03-project-structure/config-management.md)
- [PS-01 — ساختار استاندارد پروژه](docs/03-project-structure/standard-layout.md)

## کامپوننت‌های هسته (66 سند — C-01 … C-66)

- [C-12 — PDO Connection Factory](docs/04-core-components/data/12-pdo-connection-factory.md)
- [C-13 — Transaction Manager](docs/04-core-components/data/13-transaction-manager.md)
- [C-14 — Query Builder سبک](docs/04-core-components/data/14-query-builder.md)
- [C-15 — Repository پایه](docs/04-core-components/data/15-repository-pattern.md)
- [C-16 — Migration Runner](docs/04-core-components/data/16-migration-runner.md)
- [C-17 — Seeder](docs/04-core-components/data/17-seeder.md)
- [C-18 — Entity Hydrator](docs/04-core-components/data/18-entity-hydrator.md)
- [C-19 — Unit of Work سبک](docs/04-core-components/data/19-unit-of-work.md)
- [C-20 — Cache Layer](docs/04-core-components/data/20-cache-layer.md)
- [C-21 — File Storage Manager](docs/04-core-components/data/21-file-storage.md)
- [C-22 — File Upload Handler](docs/04-core-components/data/22-file-upload-handler.md)
- [C-23 — Session Manager](docs/04-core-components/data/23-session-manager.md)
- [C-01 — Front Controller و Bootstrap](docs/04-core-components/http/01-front-controller.md)
- [C-02 — Request Object](docs/04-core-components/http/02-request-object.md)
- [C-03 — Response Object](docs/04-core-components/http/03-response-object.md)
- [C-04 — Router](docs/04-core-components/http/04-router.md)
- [C-05 — Middleware Pipeline](docs/04-core-components/http/05-middleware-pipeline.md)
- [C-06 — HTTP Client سبک](docs/04-core-components/http/06-http-client.md)
- [C-07 — Content Negotiation](docs/04-core-components/http/07-content-negotiation.md)
- [C-08 — HTTP Caching](docs/04-core-components/http/08-http-caching.md)
- [C-09 — CORS Handler](docs/04-core-components/http/09-cors-handler.md)
- [C-10 — SSE (Server-Sent Events)](docs/04-core-components/http/10-sse.md)
- [C-11 — WebSocket سبک / جایگزین Polling](docs/04-core-components/http/11-websocket-light.md)
- [C-44 — Logger سبک](docs/04-core-components/infra/44-logger.md)
- [C-45 — Error Handler](docs/04-core-components/infra/45-error-handler.md)
- [C-46 — Mailer سبک](docs/04-core-components/infra/46-mailer.md)
- [C-47 — Notification](docs/04-core-components/infra/47-notifications.md)
- [C-48 — Queue سبک (File-based)](docs/04-core-components/infra/48-queue.md)
- [C-49 — Scheduler / Cron Runner](docs/04-core-components/infra/49-scheduler.md)
- [C-50 — Rate Limiter](docs/04-core-components/infra/50-rate-limiter.md)
- [C-51 — Lock / Mutex](docs/04-core-components/infra/51-lock-mutex.md)
- [C-52 — Feature Flags](docs/04-core-components/infra/52-feature-flags.md)
- [C-53 — Audit Log](docs/04-core-components/infra/53-audit-log.md)
- [C-54 — Health Check](docs/04-core-components/infra/54-health-check.md)
- [C-55 — Maintenance Mode](docs/04-core-components/infra/55-maintenance-mode.md)
- [C-56 — Debug Toolbar سبک](docs/04-core-components/infra/56-debug-toolbar.md)
- [C-57 — Profiler سبک](docs/04-core-components/infra/57-profiler.md)
- [C-58 — Backup / Restore سبک](docs/04-core-components/infra/58-backup-restore.md)
- [C-59 — Console / CLI Runner](docs/04-core-components/infra/59-cli-console.md)
- [C-60 — Captcha سبک](docs/04-core-components/infra/60-captcha-gd.md)
- [C-61 — Encryption Helper](docs/04-core-components/infra/61-encryption-helper.md)
- [C-62 — Webhook Handler / Sender](docs/04-core-components/infra/62-webhooks.md)
- [C-63 — Search سبک](docs/04-core-components/infra/63-search.md)
- [C-64 — CSV / Export / Import](docs/04-core-components/infra/64-csv.md)
- [C-65 — Image Processing سبک با GD](docs/04-core-components/infra/65-image-processing.md)
- [C-66 — PDF سبک](docs/04-core-components/infra/66-pdf-light.md)
- [C-24 — Container / Service Locator دستی](docs/04-core-components/logic/24-di-container.md)
- [C-25 — Event Dispatcher](docs/04-core-components/logic/25-event-dispatcher.md)
- [C-26 — Command Bus سبک](docs/04-core-components/logic/26-command-bus.md)
- [C-27 — Query Handler سبک](docs/04-core-components/logic/27-query-handler.md)
- [C-28 — Config Manager](docs/04-core-components/logic/28-config-manager.md)
- [C-29 — Validator](docs/04-core-components/logic/29-validator.md)
- [C-30 — Serializer سبک](docs/04-core-components/logic/30-serializer.md)
- [C-31 — State Machine سبک](docs/04-core-components/logic/31-state-machine.md)
- [C-32 — Workflow Engine سبک](docs/04-core-components/logic/32-workflow-engine.md)
- [C-33 — View / Template Engine سبک](docs/04-core-components/presentation/33-view-template-engine.md)
- [C-34 — Form Builder سبک](docs/04-core-components/presentation/34-form-builder.md)
- [C-35 — Pagination](docs/04-core-components/presentation/35-pagination.md)
- [C-36 — URL Generator](docs/04-core-components/presentation/36-url-generator.md)
- [C-37 — Asset Manager سبک](docs/04-core-components/presentation/37-asset-manager.md)
- [C-38 — Flash Messages](docs/04-core-components/presentation/38-flash-messages.md)
- [C-39 — Breadcrumbs](docs/04-core-components/presentation/39-breadcrumbs.md)
- [C-40 — Internationalization (i18n)](docs/04-core-components/presentation/40-i18n.md)
- [C-41 — Date/Time Helper](docs/04-core-components/presentation/41-datetime-helper.md)
- [C-42 — String / Array Utilities](docs/04-core-components/presentation/42-string-array-utils.md)
- [C-43 — UUID / ULID Generator](docs/04-core-components/presentation/43-uuid-ulid.md)

## امنیت (52 سند — S-01 … S-52)

- [S-22 — SQL Injection](docs/05-security/attacks/22-sql-injection.md)
- [S-23 — XSS](docs/05-security/attacks/23-xss.md)
- [S-24 — CSRF](docs/05-security/attacks/24-csrf.md)
- [S-25 — SSRF](docs/05-security/attacks/25-ssrf.md)
- [S-26 — Path Traversal](docs/05-security/attacks/26-path-traversal.md)
- [S-27 — Command Injection](docs/05-security/attacks/27-command-injection.md)
- [S-28 — Header Injection](docs/05-security/attacks/28-header-injection.md)
- [S-29 — Insecure Deserialization](docs/05-security/attacks/29-insecure-deserialization.md)
- [S-30 — File Upload Vulnerabilities](docs/05-security/attacks/30-file-upload-vulnerabilities.md)
- [S-31 — Clickjacking](docs/05-security/attacks/31-clickjacking.md)
- [S-32 — MIME Sniffing](docs/05-security/attacks/32-mime-sniffing.md)
- [S-33 — Open Redirect](docs/05-security/attacks/33-open-redirect.md)
- [S-34 — Timing Attacks](docs/05-security/attacks/34-timing-attacks.md)
- [S-35 — User Enumeration](docs/05-security/attacks/35-user-enumeration.md)
- [S-36 — Mass Assignment](docs/05-security/attacks/36-mass-assignment.md)
- [S-37 — IDOR](docs/05-security/attacks/37-idor.md)
- [S-38 — Business Logic Flaws](docs/05-security/attacks/38-business-logic.md)
- [S-01 — احراز هویت Session-based](docs/05-security/authentication/01-session-auth.md)
- [S-02 — احراز هویت Token-based](docs/05-security/authentication/02-token-auth.md)
- [S-03 — JWT دستی](docs/05-security/authentication/03-jwt.md)
- [S-04 — API Key](docs/05-security/authentication/04-api-key.md)
- [S-05 — Basic Auth](docs/05-security/authentication/05-basic-auth.md)
- [S-06 — احراز دو مرحله‌ای (2FA) با TOTP](docs/05-security/authentication/06-totp-2fa.md)
- [S-07 — Password Reset Flow](docs/05-security/authentication/07-password-reset.md)
- [S-08 — Email Verification Flow](docs/05-security/authentication/08-email-verification.md)
- [S-09 — Account Lockout](docs/05-security/authentication/09-account-lockout.md)
- [S-10 — OAuth2 سبک (Client و Server حداقلی)](docs/05-security/authentication/10-oauth2.md)
- [S-11 — RBAC (Role-Based Access Control)](docs/05-security/authorization/11-rbac.md)
- [S-12 — ABAC سبک (Attribute-Based Access Control)](docs/05-security/authorization/12-abac.md)
- [S-13 — ACL (Access Control List)](docs/05-security/authorization/13-acl.md)
- [S-14 — Policy Pattern](docs/05-security/authorization/14-policy-pattern.md)
- [S-15 — Multi-tenancy Isolation](docs/05-security/authorization/15-multi-tenancy.md)
- [S-16 — Password Hashing](docs/05-security/cryptography/16-password-hashing.md)
- [S-17 — Symmetric Encryption](docs/05-security/cryptography/17-symmetric-encryption.md)
- [S-18 — Asymmetric Encryption](docs/05-security/cryptography/18-asymmetric-encryption.md)
- [S-19 — Hashing و HMAC](docs/05-security/cryptography/19-hashing-hmac.md)
- [S-20 — Key Derivation](docs/05-security/cryptography/20-key-derivation.md)
- [S-21 — Randomness](docs/05-security/cryptography/21-randomness.md)
- [S-45 — PHP Configuration Hardening](docs/05-security/hardening/45-php-config-hardening.md)
- [S-46 — Web Server Hardening](docs/05-security/hardening/46-web-server-hardening.md)
- [S-47 — Error Handling Security](docs/05-security/hardening/47-error-handling-security.md)
- [S-48 — Logging Security Events](docs/05-security/hardening/48-logging-security-events.md)
- [S-41 — Security Headers](docs/05-security/headers-csp/41-security-headers.md)
- [CSP (S-42) — Content Security Policy](docs/05-security/headers-csp/42-csp.md)
- [S-49 — Threat Modeling سبک (STRIDE)](docs/05-security/process/49-threat-modeling.md)
- [S-50 — Security Review Checklist](docs/05-security/process/50-security-review-checklist.md)
- [S-51 — Dependency Hygiene](docs/05-security/process/51-dependency-hygiene.md)
- [S-52 — Secure Defaults](docs/05-security/process/52-secure-defaults.md)
- [S-43 — Secret Management](docs/05-security/secrets/43-secret-management.md)
- [S-44 — Key Rotation](docs/05-security/secrets/44-key-rotation.md)
- [S-39 — Session Security](docs/05-security/session-cookie/39-session-security.md)
- [S-40 — Cookie Security](docs/05-security/session-cookie/40-cookie-security.md)

## عملکرد (39 سند — P-01 … P-39)

- [P-37 — Asset Optimization](docs/06-performance/assets/37-asset-optimization.md)
- [P-38 — Critical CSS](docs/06-performance/assets/38-critical-css.md)
- [P-39 — Image Optimization](docs/06-performance/assets/39-image-optimization.md)
- [P-17 — Cache Strategy](docs/06-performance/caching/17-cache-strategy.md)
- [P-18 — File Cache](docs/06-performance/caching/18-file-cache.md)
- [P-19 — APCu](docs/06-performance/caching/19-apcu.md)
- [P-20 — HTTP Caching](docs/06-performance/caching/20-http-caching-perf.md)
- [P-21 — Fragment Caching](docs/06-performance/caching/21-fragment-caching.md)
- [P-22 — Read Model Caching](docs/06-performance/caching/22-read-model-caching.md)
- [P-11 — PDO Performance](docs/06-performance/database/11-pdo-performance.md)
- [P-12 — Query Optimization](docs/06-performance/database/12-query-optimization.md)
- [P-13 — Connection Management](docs/06-performance/database/13-connection-management.md)
- [P-14 — Transaction Performance](docs/06-performance/database/14-transaction-performance.md)
- [P-15 — Chunking و Streaming](docs/06-performance/database/15-chunking-streaming.md)
- [P-16 — SQLite Performance](docs/06-performance/database/16-sqlite-performance.md)
- [P-23 — Response Compression](docs/06-performance/http-network/23-response-compression.md)
- [P-24 — Output Buffering](docs/06-performance/http-network/24-output-buffering.md)
- [P-25 — Static File Serving](docs/06-performance/http-network/25-static-file-serving.md)
- [P-26 — Connection Keep-Alive](docs/06-performance/http-network/26-keep-alive.md)
- [P-27 — HTTP Client Performance](docs/06-performance/http-network/27-http-client-performance.md)
- [P-01 — OPcache](docs/06-performance/language-runtime/01-opcache.md)
- [P-02 — JIT](docs/06-performance/language-runtime/02-jit.md)
- [P-03 — Autoload Optimization](docs/06-performance/language-runtime/03-autoload-optimization.md)
- [P-04 — Preloading](docs/06-performance/language-runtime/04-preloading.md)
- [P-05 — Memory Management](docs/06-performance/language-runtime/05-memory-management.md)
- [P-06 — Generators و Iterators](docs/06-performance/language-runtime/06-generators-iterators.md)
- [P-07 — String Operations](docs/06-performance/language-runtime/07-string-operations.md)
- [P-08 — Array Operations](docs/06-performance/language-runtime/08-array-operations.md)
- [P-09 — Fibers برای Concurrency](docs/06-performance/language-runtime/09-fibers-concurrency.md)
- [P-10 — Process Forking (pcntl)](docs/06-performance/language-runtime/10-process-forking.md)
- [P-28 — Profiling دستی](docs/06-performance/measurement/28-manual-profiling.md)
- [P-29 — Benchmark](docs/06-performance/measurement/29-benchmark.md)
- [P-30 — Memory Profiling](docs/06-performance/measurement/30-memory-profiling.md)
- [P-31 — Load Testing](docs/06-performance/measurement/31-load-testing.md)
- [P-32 — Xdebug (فقط در Development)](docs/06-performance/measurement/32-xdebug-dev.md)
- [P-33 — Scaling Strategy](docs/06-performance/scaling/33-scaling-strategy.md)
- [P-34 — Load Balancer Compatibility](docs/06-performance/scaling/34-load-balancer.md)
- [P-35 — Async و Queue](docs/06-performance/scaling/35-async-queue.md)
- [P-36 — Database Scaling](docs/06-performance/scaling/36-database-scaling.md)

## تست (35 سند — T-01 … T-35)

- [T-18 — Time Control](docs/07-testing/advanced/18-time-control.md)
- [T-19 — Randomness Control](docs/07-testing/advanced/19-randomness-control.md)
- [T-20 — Filesystem Test](docs/07-testing/advanced/20-filesystem-test.md)
- [T-21 — HTTP Client Test](docs/07-testing/advanced/21-http-client-test.md)
- [T-22 — Concurrency Test](docs/07-testing/advanced/22-concurrency-test.md)
- [T-23 — Snapshot / Golden Test](docs/07-testing/advanced/23-snapshot-test.md)
- [T-24 — Property-Based Testing سبک](docs/07-testing/advanced/24-property-based.md)
- [T-25 — Mutation Testing مفهومی](docs/07-testing/advanced/25-mutation-testing.md)
- [T-26 — Contract Testing](docs/07-testing/advanced/26-contract-testing.md)
- [T-27 — Fuzz Testing سبک](docs/07-testing/advanced/27-fuzz-testing.md)
- [T-12 — Stub](docs/07-testing/doubles/12-stub.md)
- [T-13 — Fake](docs/07-testing/doubles/13-fake.md)
- [T-14 — Mock](docs/07-testing/doubles/14-mock.md)
- [T-15 — Dummy](docs/07-testing/doubles/15-dummy.md)
- [T-16 — Test Data Builder](docs/07-testing/doubles/16-test-data-builder.md)
- [T-17 — Factory](docs/07-testing/doubles/17-factory.md)
- [T-01 — Mini Test Runner](docs/07-testing/infrastructure/01-mini-test-runner.md)
- [T-02 — Assertion Library دستی](docs/07-testing/infrastructure/02-assertion-library.md)
- [T-03 — Test Lifecycle](docs/07-testing/infrastructure/03-test-lifecycle.md)
- [T-04 — Error Reporting در تست](docs/07-testing/infrastructure/04-error-reporting.md)
- [T-28 — Coverage دستی](docs/07-testing/quality/28-coverage.md)
- [T-29 — Test Organization](docs/07-testing/quality/29-test-organization.md)
- [T-30 — TDD Workflow](docs/07-testing/quality/30-tdd-workflow.md)
- [T-31 — CI Integration](docs/07-testing/quality/31-ci-integration.md)
- [T-32 — Security Test](docs/07-testing/special/32-security-testing.md)
- [T-33 — Performance Test](docs/07-testing/special/33-performance-testing.md)
- [T-34 — Regression Test](docs/07-testing/special/34-regression-test.md)
- [T-35 — Smoke Test و Security Audit](docs/07-testing/special/35-smoke-and-audit.md)
- [T-05 — Unit Test](docs/07-testing/types/05-unit-test.md)
- [T-06 — Integration Test](docs/07-testing/types/06-integration-test.md)
- [T-07 — Functional / Feature Test](docs/07-testing/types/07-functional-test.md)
- [T-08 — HTTP Test](docs/07-testing/types/08-http-test.md)
- [T-09 — E2E Test سبک](docs/07-testing/types/09-e2e-test.md)
- [T-10 — Database Test با SQLite](docs/07-testing/types/10-database-test.md)
- [T-11 — Test Isolation](docs/07-testing/types/11-test-isolation.md)

## دیپلوی (35 سند — D-01 … D-35)

- [D-26 — CI Pipeline](docs/08-deployment/cicd/26-ci-pipeline.md)
- [D-27 — CD Pipeline](docs/08-deployment/cicd/27-cd-pipeline.md)
- [D-05 — Config per Environment](docs/08-deployment/config/05-config-per-env.md)
- [D-06 — Secret Injection](docs/08-deployment/config/06-secret-injection.md)
- [D-07 — Environment Detection](docs/08-deployment/config/07-environment-detection.md)
- [D-13 — Migration در Deploy](docs/08-deployment/database/13-migrations-in-deploy.md)
- [D-14 — Database Backup قبل از Deploy](docs/08-deployment/database/14-backup-before-deploy.md)
- [D-34 — Dockerfile سبک (هدف دیپلوی)](docs/08-deployment/docker/34-dockerfile.md)
- [D-35 — Docker Compose](docs/08-deployment/docker/35-docker-compose.md)
- [D-01 — PHP Version و Extensions](docs/08-deployment/environment/01-php-version-extensions.md)
- [D-02 — Web Server Configuration](docs/08-deployment/environment/02-web-server-config.md)
- [D-03 — PHP-FPM Configuration](docs/08-deployment/environment/03-php-fpm-config.md)
- [D-04 — Directory Structure](docs/08-deployment/environment/04-directory-structure.md)
- [D-18 — Health Check](docs/08-deployment/monitoring/18-health-check.md)
- [D-19 — Error Tracking](docs/08-deployment/monitoring/19-error-tracking.md)
- [D-20 — Log Management](docs/08-deployment/monitoring/20-log-management.md)
- [D-21 — Metrics](docs/08-deployment/monitoring/21-metrics.md)
- [D-22 — Smoke Test پس از Deploy](docs/08-deployment/monitoring/22-post-deploy-smoke.md)
- [D-15 — PHP-FPM Reload](docs/08-deployment/process-mgmt/15-php-fpm-reload.md)
- [D-16 — Queue Worker](docs/08-deployment/process-mgmt/16-queue-worker.md)
- [D-17 — Scheduler / Cron](docs/08-deployment/process-mgmt/17-scheduler-cron.md)
- [D-08 — Autoload در Deploy](docs/08-deployment/process/08-autoload-deploy.md)
- [D-09 — Zero-Downtime Deploy](docs/08-deployment/process/09-zero-downtime.md)
- [D-10 — Release Packaging](docs/08-deployment/process/10-release-packaging.md)
- [D-11 — Deploy Script](docs/08-deployment/process/11-deploy-script.md)
- [D-12 — Rollback Strategy](docs/08-deployment/process/12-rollback-strategy.md)
- [D-31 — Backup Strategy](docs/08-deployment/recovery/31-backup-strategy.md)
- [D-32 — Restore Procedure](docs/08-deployment/recovery/32-restore-procedure.md)
- [D-33 — Disaster Recovery](docs/08-deployment/recovery/33-disaster-recovery.md)
- [D-23 — File Permissions](docs/08-deployment/security/23-file-permissions.md)
- [D-24 — HTTPS Enforcement](docs/08-deployment/security/24-https-enforcement.md)
- [D-25 — Security Hardening پس از Deploy](docs/08-deployment/security/25-post-deploy-hardening.md)
- [D-28 — Blue-Green Deployment](docs/08-deployment/strategies/28-blue-green.md)
- [D-29 — Canary Release](docs/08-deployment/strategies/29-canary.md)
- [D-30 — Feature Flag در Deploy](docs/08-deployment/strategies/30-feature-flag-release.md)

## الگوهای طراحی (2 سند — PT-01 … PT-02)

- [PT-01 — کاتالوگ الگوهای طراحی در PHP خالص](docs/09-patterns/design-patterns-catalog.md)
- [PT-02 — الگوهای یکپارچه‌سازی و انطباق](docs/09-patterns/integration-patterns.md)

## دستورالعمل‌ها (Recipes) (49 سند — R-01 … R-49)

- [R-23 — Modular Monolith با دو ماژول](docs/10-recipes/apps/23-modular-monolith-recipe.md)
- [R-24 — CLI Tool](docs/10-recipes/apps/24-cli-tool.md)
- [R-25 — Background Job Processor](docs/10-recipes/apps/25-background-jobs.md)
- [R-26 — Scheduled Tasks](docs/10-recipes/apps/26-scheduled-tasks.md)
- [R-27 — Email Queue](docs/10-recipes/apps/27-email-queue.md)
- [R-28 — Multi-Tenant Application](docs/10-recipes/apps/28-multi-tenant.md)
- [R-29 — Feature Flags](docs/10-recipes/apps/29-feature-flags.md)
- [R-30 — Maintenance Mode](docs/10-recipes/apps/30-maintenance-mode-recipe.md)
- [R-16 — Registration Flow](docs/10-recipes/auth/16-registration-flow.md)
- [R-17 — Login Flow با Rate Limiting](docs/10-recipes/auth/17-login-flow.md)
- [R-18 — Password Reset Flow](docs/10-recipes/auth/18-password-reset-flow.md)
- [R-19 — Email Verification Flow](docs/10-recipes/auth/19-email-verification-flow.md)
- [R-20 — Two-Factor Auth (TOTP)](docs/10-recipes/auth/20-totp-2fa.md)
- [R-21 — RBAC کامل](docs/10-recipes/auth/21-rbac-full.md)
- [R-22 — API Key Management](docs/10-recipes/auth/22-api-key-management.md)
- [R-09 — CSV Import](docs/10-recipes/data/09-csv-import.md)
- [R-10 — CSV Export](docs/10-recipes/data/10-csv-export.md)
- [R-11 — Backup/Restore دیتابیس](docs/10-recipes/data/11-db-backup-restore.md)
- [R-12 — File Upload Service](docs/10-recipes/data/12-file-upload-service.md)
- [R-13 — Image Processing Pipeline](docs/10-recipes/data/13-image-pipeline.md)
- [R-14 — Search سبک با SQLite FTS5](docs/10-recipes/data/14-fts5-search.md)
- [R-15 — Audit Log](docs/10-recipes/data/15-audit-log-recipe.md)
- [R-40 — Debug Toolbar](docs/10-recipes/devtools/40-debug-toolbar-recipe.md)
- [R-41 — API Documentation](docs/10-recipes/devtools/41-api-docs.md)
- [R-42 — Health Check Endpoint](docs/10-recipes/devtools/42-health-check-endpoint.md)
- [R-43 — Metrics Endpoint](docs/10-recipes/devtools/43-metrics-endpoint.md)
- [R-44 — Static Site Generator](docs/10-recipes/devtools/44-static-site-generator.md)
- [R-45 — Markdown Parser سبک](docs/10-recipes/devtools/45-markdown-parser.md)
- [R-46 — Query Builder سبک](docs/10-recipes/devtools/46-query-builder-recipe.md)
- [R-47 — Migration System](docs/10-recipes/devtools/47-migration-system.md)
- [R-48 — Seeder System](docs/10-recipes/devtools/48-seeder-system.md)
- [R-49 — Password Manager (CLI)](docs/10-recipes/devtools/49-password-manager.md)
- [R-33 — URL Shortener](docs/10-recipes/domain/33-url-shortener.md)
- [R-34 — Blog Engine](docs/10-recipes/domain/34-blog-engine.md)
- [R-35 — E-commerce حداقلی](docs/10-recipes/domain/35-ecommerce-minimal.md)
- [R-36 — Chat با Polling](docs/10-recipes/domain/36-chat-polling.md)
- [R-37 — Notification System](docs/10-recipes/domain/37-notification-system.md)
- [R-38 — Payment Gateway Abstraction](docs/10-recipes/domain/38-payment-abstraction.md)
- [R-39 — SSO حداقلی](docs/10-recipes/domain/39-sso-oauth2.md)
- [R-31 — Strangler Fig Migration](docs/10-recipes/migration/31-strangler-fig-recipe.md)
- [R-32 — Branch by Abstraction](docs/10-recipes/migration/32-branch-by-abstraction-recipe.md)
- [R-01 — REST API از صفر با ADR](docs/10-recipes/web-api/01-rest-api-adr.md)
- [R-02 — وب‌اپلیکیشن MVC خالص](docs/10-recipes/web-api/02-mvc-webapp.md)
- [R-03 — API با JWT دستی](docs/10-recipes/web-api/03-jwt-api.md)
- [R-04 — API Versioning](docs/10-recipes/web-api/04-api-versioning.md)
- [R-05 — GraphQL Endpoint حداقلی](docs/10-recipes/web-api/05-graphql-minimal.md)
- [R-06 — SSE Endpoint](docs/10-recipes/web-api/06-sse-endpoint.md)
- [R-07 — Webhook Receiver](docs/10-recipes/web-api/07-webhook-receiver.md)
- [R-08 — Webhook Sender](docs/10-recipes/web-api/08-webhook-sender.md)

## تصمیمات معماری (ADR) (12 سند — ADR-0001 … ADR-0012)

- [ADR-0001 — سیاست صفر وابستگی مطلق (Zero Dependency Policy)](ADR/ADR-0001-zero-dependency-policy.md)
- [ADR-0002 — باینری استاتیک static-php-cli به‌جای بیلد php-src](ADR/ADR-0002-static-php-binary.md)
- [ADR-0003 — Front Controller به‌عنوان نقطه‌ی ورود پیش‌فرض پروژه‌های وب](ADR/ADR-0003-front-controller-default.md)
- [ADR-0004 — Autoloader دستی با spl_autoload_register به‌جای Composer Autoload](ADR/ADR-0004-manual-autoloader.md)
- [ADR-0005 — درایور SQLite3 به‌جای PDO SQLite و MariaDB کاربر-فضا برای رابطه‌ای واقعی](ADR/ADR-0005-sqlite3-over-pdo-sqlite.md)
- [ADR-0006 — declare(strict_types=1) اجباری و readonly برای DTO/Command/Query](ADR/ADR-0006-strict-types-and-readonly-dto.md)
- [ADR-0007 — الگوی ADR برای APIها و MVC خالص برای صفحات](ADR/ADR-0007-adr-pattern-for-web.md)
- [ADR-0008 — خط پایه امنیتی و شورای امنیتی با وتوی مطلق](ADR/ADR-0008-security-baseline.md)
- [ADR-0009 — Mini Test Runner خودکفا به‌جای PHPUnit](ADR/ADR-0009-mini-test-runner.md)
- [ADR-0010 — php -S فقط برای توسعه؛ nginx + PHP-FPM برای production-like و benchmark](ADR/ADR-0010-dev-server-and-real-server.md)
- [ADR-0011 — تونل خروجی cloudflared برای اشتراک زنده و agent-browser برای بازبینی ایجنت](ADR/ADR-0011-cloudflared-live-preview.md)
- [ADR-0012 — صف فایل‌محور (FileQueue) به‌عنوان پیش‌فرض jobs بدون Redis](ADR/ADR-0012-file-based-queue.md)

## راهنماهای ارجاعی کوتاه (7 سند — —)

- [راهنمای سریع انتخاب معماری (Architecture Selection — Quick Guide)](references/architecture-selection.md)
- [ایندکس کامپوننت‌ها (Core Components Index)](references/core-components-index.md)
- [راهنمای ارجاعی دیپلوی](references/deployment-guide.md)
- [خلاصه‌ی راه‌اندازی محیط (Environment Setup — Quick Reference)](references/environment-setup.md)
- [راهنمای ارجاعی: چک‌لیست عملکردی (نسخه‌ی کوتاه)](references/performance-checklist.md)
- [راهنمای ارجاعی: چک‌لیست امنیتی (نسخه‌ی کوتاه)](references/security-checklist.md)
- [راهنمای ارجاعی استراتژی تست](references/testing-strategy.md)

## scaffolds/ (کد آماده‌ی PHP خالص)

- `scaffolds/autoloader.php` — 82 سطر
- `scaffolds/cache.php` — 73 سطر
- `scaffolds/cli-runner.php` — 107 سطر
- `scaffolds/command-bus.php` — 72 سطر
- `scaffolds/config.php` — 106 سطر
- `scaffolds/container.php` — 115 سطر
- `scaffolds/crypto.php` — 84 سطر
- `scaffolds/csrf.php` — 71 سطر
- `scaffolds/csv.php` — 89 سطر
- `scaffolds/error-handler.php` — 92 سطر
- `scaffolds/event-dispatcher.php` — 90 سطر
- `scaffolds/event-store.php` — 91 سطر
- `scaffolds/feature-flags.php` — 69 سطر
- `scaffolds/file-storage.php` — 110 سطر
- `scaffolds/health-check.php` — 70 سطر
- `scaffolds/http-client.php` — 142 سطر
- `scaffolds/hydrator.php` — 90 سطر
- `scaffolds/jwt.php` — 106 سطر
- `scaffolds/logger.php` — 68 سطر
- `scaffolds/mailer.php` — 130 سطر
- `scaffolds/migrator.php` — 130 سطر
- `scaffolds/mutex.php` — 88 سطر
- `scaffolds/pagination.php` — 108 سطر
- `scaffolds/pdo-factory.php` — 128 سطر
- `scaffolds/pipeline.php` — 78 سطر
- `scaffolds/query-builder.php` — 184 سطر
- `scaffolds/query-bus.php` — 60 سطر
- `scaffolds/queue.php` — 106 سطر
- `scaffolds/rate-limiter.php` — 108 سطر
- `scaffolds/repository.php` — 130 سطر
- `scaffolds/request.php` — 133 سطر
- `scaffolds/response.php` — 124 سطر
- `scaffolds/router.php` — 140 سطر
- `scaffolds/session.php` — 85 سطر
- `scaffolds/state-machine.php` — 70 سطر
- `scaffolds/test-runner.php` — 138 سطر
- `scaffolds/totp.php` — 128 سطر
- `scaffolds/transaction-manager.php` — 69 سطر
- `scaffolds/ulid.php` — 62 سطر
- `scaffolds/validator.php` — 104 سطر
- `scaffolds/view.php` — 83 سطر
- `scaffolds/workflow.php` — 84 سطر

## scripts/ (اسکریپت‌های محیط و ابزار)

- `scripts/bootstrap-project.php`
- `scripts/mariadb-start.sh`
- `scripts/mariadb-stop.sh`
- `scripts/scan-dependencies.php`
- `scripts/screenshot.sh`
- `scripts/serve.sh`
- `scripts/setup-mariadb.sh`
- `scripts/setup-php-env.sh`
- `scripts/test-runner.php`
- `scripts/tunnel.sh`
- `scripts/verify-php-env.php`
- `scripts/web-start.sh`
- `scripts/web-stop.sh`

## templates/ و tests/

- `templates/autoloader-template.php`
- `templates/config-template.php`
- `templates/env-config.json`
- `templates/front-controller-template.php`
- `templates/project-structure.txt`
- `tests/dependency-scan.php`
- `tests/docs-api-check.php`
- `tests/security-audit.php`
- `tests/smoke-test.php`
- `tests/consistency-test.php`

## reviews/ — آرتیفکت نقد و راستی‌آزمایی (v1.3.0)

- [نقد کامل نسخه 1.0.0 (critique)](reviews/critique-v1.0.0.md)
- [شواهد اجرایی probeها (probe log)](reviews/probe-log-v1.0.0.md)
- [نقشه‌ی رفع یافته‌ها F1–F27 (v1.1.0)](reviews/fixes-applied-v1.1.0.md)
- [نقد عمیق نسخه 1.1.0 — N1 تا N9 + راستی‌آزمایی رفع F1–F27](reviews/critique-v1.1.0.md)
- [نقشه‌ی رفع N1–N9 و فازهای نقشه‌ی راه (v1.2.0)](reviews/fixes-applied-v1.2.0.md)
- [نقد عمیق نسخه 1.2.0 — M1 تا M6 و کاوش مرزهای درگاه‌ها](reviews/critique-v1.2.0.md)
- [نقشه‌ی رفع M1–M6 و sweep M2-class (v1.3.0)](reviews/fixes-applied-v1.3.0.md)
- [شواهد اجرایی probeها و درگاه‌ها (v1.3.0)](reviews/probe-log-v1.3.0.md)

**جمع کل اسناد docs/ و ADR/ و references/: 322**
