# COMPONENTS-MATRIX — وضعیت پوشش کامپوننت‌های هسته

سطرها = ۶۶ کامپوننت هسته (بخش ج REQUIRED TOPICS). عمق بر اساس حجم سند؛ مثال اجرایی = وجود بخش Usage در سند.

| شماره | کامپوننت | سند | scaffold مرتبط | عمق | مثال اجرایی |
|---|---|---|---|---|---|
| C-01 | C-01 — Front Controller و Bootstrap | [docs/04-core-components/http/01-front-controller.md](docs/04-core-components/http/01-front-controller.md) | autoloader.php + error-handler.php | متوسط | بله |
| C-02 | C-02 — Request Object | [docs/04-core-components/http/02-request-object.md](docs/04-core-components/http/02-request-object.md) | request.php | عمیق | بله |
| C-03 | C-03 — Response Object | [docs/04-core-components/http/03-response-object.md](docs/04-core-components/http/03-response-object.md) | response.php | عمیق | بله |
| C-04 | C-04 — Router | [docs/04-core-components/http/04-router.md](docs/04-core-components/http/04-router.md) | router.php | عمیق | بله |
| C-05 | C-05 — Middleware Pipeline | [docs/04-core-components/http/05-middleware-pipeline.md](docs/04-core-components/http/05-middleware-pipeline.md) | pipeline.php | عمیق | بله |
| C-06 | C-06 — HTTP Client سبک | [docs/04-core-components/http/06-http-client.md](docs/04-core-components/http/06-http-client.md) | http-client.php | عمیق | بله |
| C-07 | C-07 — Content Negotiation | [docs/04-core-components/http/07-content-negotiation.md](docs/04-core-components/http/07-content-negotiation.md) | — (کد سند) | عمیق | بله |
| C-08 | C-08 — HTTP Caching | [docs/04-core-components/http/08-http-caching.md](docs/04-core-components/http/08-http-caching.md) | — (کد سند) | عمیق | بله |
| C-09 | C-09 — CORS Handler | [docs/04-core-components/http/09-cors-handler.md](docs/04-core-components/http/09-cors-handler.md) | — (کد سند) | عمیق | بله |
| C-10 | C-10 — SSE (Server-Sent Events) | [docs/04-core-components/http/10-sse.md](docs/04-core-components/http/10-sse.md) | — (کد سند) | عمیق | بله |
| C-11 | C-11 — WebSocket سبک / جایگزین Polling | [docs/04-core-components/http/11-websocket-light.md](docs/04-core-components/http/11-websocket-light.md) | — (کد سند) | عمیق | بله |
| C-12 | C-12 — PDO Connection Factory | [docs/04-core-components/data/12-pdo-connection-factory.md](docs/04-core-components/data/12-pdo-connection-factory.md) | pdo-factory.php | عمیق | بله |
| C-13 | C-13 — Transaction Manager | [docs/04-core-components/data/13-transaction-manager.md](docs/04-core-components/data/13-transaction-manager.md) | transaction-manager.php | عمیق | بله |
| C-14 | C-14 — Query Builder سبک | [docs/04-core-components/data/14-query-builder.md](docs/04-core-components/data/14-query-builder.md) | query-builder.php | عمیق | بله |
| C-15 | C-15 — Repository پایه | [docs/04-core-components/data/15-repository-pattern.md](docs/04-core-components/data/15-repository-pattern.md) | repository.php | عمیق | بله |
| C-16 | C-16 — Migration Runner | [docs/04-core-components/data/16-migration-runner.md](docs/04-core-components/data/16-migration-runner.md) | migrator.php | متوسط | بله |
| C-17 | C-17 — Seeder | [docs/04-core-components/data/17-seeder.md](docs/04-core-components/data/17-seeder.md) | migrator.php + سند | عمیق | بله |
| C-18 | C-18 — Entity Hydrator | [docs/04-core-components/data/18-entity-hydrator.md](docs/04-core-components/data/18-entity-hydrator.md) | hydrator.php | عمیق | بله |
| C-19 | C-19 — Unit of Work سبک | [docs/04-core-components/data/19-unit-of-work.md](docs/04-core-components/data/19-unit-of-work.md) | سند (کد کامل) | عمیق | بله |
| C-20 | C-20 — Cache Layer | [docs/04-core-components/data/20-cache-layer.md](docs/04-core-components/data/20-cache-layer.md) | cache.php | عمیق | بله |
| C-21 | C-21 — File Storage Manager | [docs/04-core-components/data/21-file-storage.md](docs/04-core-components/data/21-file-storage.md) | file-storage.php | عمیق | بله |
| C-22 | C-22 — File Upload Handler | [docs/04-core-components/data/22-file-upload-handler.md](docs/04-core-components/data/22-file-upload-handler.md) | file-storage.php + سند | عمیق | بله |
| C-23 | C-23 — Session Manager | [docs/04-core-components/data/23-session-manager.md](docs/04-core-components/data/23-session-manager.md) | session.php | عمیق | بله |
| C-24 | C-24 — Container / Service Locator دستی | [docs/04-core-components/logic/24-di-container.md](docs/04-core-components/logic/24-di-container.md) | container.php | متوسط | بله |
| C-25 | C-25 — Event Dispatcher | [docs/04-core-components/logic/25-event-dispatcher.md](docs/04-core-components/logic/25-event-dispatcher.md) | event-dispatcher.php | متوسط | بله |
| C-26 | C-26 — Command Bus سبک | [docs/04-core-components/logic/26-command-bus.md](docs/04-core-components/logic/26-command-bus.md) | command-bus.php | متوسط | بله |
| C-27 | C-27 — Query Handler سبک | [docs/04-core-components/logic/27-query-handler.md](docs/04-core-components/logic/27-query-handler.md) | query-bus.php | متوسط | بله |
| C-28 | C-28 — Config Manager | [docs/04-core-components/logic/28-config-manager.md](docs/04-core-components/logic/28-config-manager.md) | config.php | متوسط | بله |
| C-29 | C-29 — Validator | [docs/04-core-components/logic/29-validator.md](docs/04-core-components/logic/29-validator.md) | validator.php | متوسط | بله |
| C-30 | C-30 — Serializer سبک | [docs/04-core-components/logic/30-serializer.md](docs/04-core-components/logic/30-serializer.md) | سند (کد کامل) | عمیق | بله |
| C-31 | C-31 — State Machine سبک | [docs/04-core-components/logic/31-state-machine.md](docs/04-core-components/logic/31-state-machine.md) | state-machine.php | عمیق | بله |
| C-32 | C-32 — Workflow Engine سبک | [docs/04-core-components/logic/32-workflow-engine.md](docs/04-core-components/logic/32-workflow-engine.md) | workflow.php | عمیق | بله |
| C-33 | C-33 — View / Template Engine سبک | [docs/04-core-components/presentation/33-view-template-engine.md](docs/04-core-components/presentation/33-view-template-engine.md) | view.php | عمیق | بله |
| C-34 | C-34 — Form Builder سبک | [docs/04-core-components/presentation/34-form-builder.md](docs/04-core-components/presentation/34-form-builder.md) | سند (کد کامل) | عمیق | بله |
| C-35 | C-35 — Pagination | [docs/04-core-components/presentation/35-pagination.md](docs/04-core-components/presentation/35-pagination.md) | pagination.php | عمیق | بله |
| C-36 | C-36 — URL Generator | [docs/04-core-components/presentation/36-url-generator.md](docs/04-core-components/presentation/36-url-generator.md) | router.php (reverse) | عمیق | بله |
| C-37 | C-37 — Asset Manager سبک | [docs/04-core-components/presentation/37-asset-manager.md](docs/04-core-components/presentation/37-asset-manager.md) | سند (کد کامل) | عمیق | بله |
| C-38 | C-38 — Flash Messages | [docs/04-core-components/presentation/38-flash-messages.md](docs/04-core-components/presentation/38-flash-messages.md) | session.php (flash) | عمیق | بله |
| C-39 | C-39 — Breadcrumbs | [docs/04-core-components/presentation/39-breadcrumbs.md](docs/04-core-components/presentation/39-breadcrumbs.md) | سند (کد کامل) | عمیق | بله |
| C-40 | C-40 — Internationalization (i18n) | [docs/04-core-components/presentation/40-i18n.md](docs/04-core-components/presentation/40-i18n.md) | سند (کد کامل) | عمیق | بله |
| C-41 | C-41 — Date/Time Helper | [docs/04-core-components/presentation/41-datetime-helper.md](docs/04-core-components/presentation/41-datetime-helper.md) | سند (کد کامل) | عمیق | بله |
| C-42 | C-42 — String / Array Utilities | [docs/04-core-components/presentation/42-string-array-utils.md](docs/04-core-components/presentation/42-string-array-utils.md) | سند (کد کامل) | عمیق | بله |
| C-43 | C-43 — UUID / ULID Generator | [docs/04-core-components/presentation/43-uuid-ulid.md](docs/04-core-components/presentation/43-uuid-ulid.md) | ulid.php | عمیق | بله |
| C-44 | C-44 — Logger سبک | [docs/04-core-components/infra/44-logger.md](docs/04-core-components/infra/44-logger.md) | logger.php | عمیق | بله |
| C-45 | C-45 — Error Handler | [docs/04-core-components/infra/45-error-handler.md](docs/04-core-components/infra/45-error-handler.md) | error-handler.php | عمیق | بله |
| C-46 | C-46 — Mailer سبک | [docs/04-core-components/infra/46-mailer.md](docs/04-core-components/infra/46-mailer.md) | mailer.php | عمیق | بله |
| C-47 | C-47 — Notification | [docs/04-core-components/infra/47-notifications.md](docs/04-core-components/infra/47-notifications.md) | mailer.php + queue.php | عمیق | بله |
| C-48 | C-48 — Queue سبک (File-based) | [docs/04-core-components/infra/48-queue.md](docs/04-core-components/infra/48-queue.md) | queue.php | عمیق | بله |
| C-49 | C-49 — Scheduler / Cron Runner | [docs/04-core-components/infra/49-scheduler.md](docs/04-core-components/infra/49-scheduler.md) | سند (کد کامل) + mutex.php | عمیق | بله |
| C-50 | C-50 — Rate Limiter | [docs/04-core-components/infra/50-rate-limiter.md](docs/04-core-components/infra/50-rate-limiter.md) | rate-limiter.php | عمیق | بله |
| C-51 | C-51 — Lock / Mutex | [docs/04-core-components/infra/51-lock-mutex.md](docs/04-core-components/infra/51-lock-mutex.md) | mutex.php | عمیق | بله |
| C-52 | C-52 — Feature Flags | [docs/04-core-components/infra/52-feature-flags.md](docs/04-core-components/infra/52-feature-flags.md) | feature-flags.php | عمیق | بله |
| C-53 | C-53 — Audit Log | [docs/04-core-components/infra/53-audit-log.md](docs/04-core-components/infra/53-audit-log.md) | سند (کد کامل) | عمیق | بله |
| C-54 | C-54 — Health Check | [docs/04-core-components/infra/54-health-check.md](docs/04-core-components/infra/54-health-check.md) | health-check.php | عمیق | بله |
| C-55 | C-55 — Maintenance Mode | [docs/04-core-components/infra/55-maintenance-mode.md](docs/04-core-components/infra/55-maintenance-mode.md) | سند (کد کامل) | عمیق | بله |
| C-56 | C-56 — Debug Toolbar سبک | [docs/04-core-components/infra/56-debug-toolbar.md](docs/04-core-components/infra/56-debug-toolbar.md) | سند (کد کامل) | عمیق | بله |
| C-57 | C-57 — Profiler سبک | [docs/04-core-components/infra/57-profiler.md](docs/04-core-components/infra/57-profiler.md) | سند (کد کامل) | عمیق | بله |
| C-58 | C-58 — Backup / Restore سبک | [docs/04-core-components/infra/58-backup-restore.md](docs/04-core-components/infra/58-backup-restore.md) | سند (کد کامل) | عمیق | بله |
| C-59 | C-59 — Console / CLI Runner | [docs/04-core-components/infra/59-cli-console.md](docs/04-core-components/infra/59-cli-console.md) | cli-runner.php | عمیق | بله |
| C-60 | C-60 — Captcha سبک | [docs/04-core-components/infra/60-captcha-gd.md](docs/04-core-components/infra/60-captcha-gd.md) | سند (کد کامل) | عمیق | بله |
| C-61 | C-61 — Encryption Helper | [docs/04-core-components/infra/61-encryption-helper.md](docs/04-core-components/infra/61-encryption-helper.md) | crypto.php | عمیق | بله |
| C-62 | C-62 — Webhook Handler / Sender | [docs/04-core-components/infra/62-webhooks.md](docs/04-core-components/infra/62-webhooks.md) | سند (کد کامل) + http-client.php | عمیق | بله |
| C-63 | C-63 — Search سبک | [docs/04-core-components/infra/63-search.md](docs/04-core-components/infra/63-search.md) | سند (کد کامل) | عمیق | بله |
| C-64 | C-64 — CSV / Export / Import | [docs/04-core-components/infra/64-csv.md](docs/04-core-components/infra/64-csv.md) | csv.php | عمیق | بله |
| C-65 | C-65 — Image Processing سبک با GD | [docs/04-core-components/infra/65-image-processing.md](docs/04-core-components/infra/65-image-processing.md) | سند (کد کامل) | عمیق | بله |
| C-66 | C-66 — PDF سبک | [docs/04-core-components/infra/66-pdf-light.md](docs/04-core-components/infra/66-pdf-light.md) | سند (کد کامل) | متوسط | بله |

**جمع: 66 سند کامپوننت.**
