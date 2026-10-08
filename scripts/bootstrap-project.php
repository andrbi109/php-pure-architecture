<?php

declare(strict_types=1);

/**
 * scripts/bootstrap-project.php — داربست پروژه بر اساس معماری انتخابی (گام ۳)
 * استفاده:
 *   bin/php scripts/bootstrap-project.php --target=/path/to/new-project --arch=layered --name="MyApp" [--dry-run]
 * هیچ‌گاه Composer یا وابستگی خارجی اضافه نمی‌کند.
 */

$root = dirname(__DIR__);
$target = '';
$arch = 'mvc';
$name = 'App';
$dryRun = false;

foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--target=')) { $target = substr($a, 9); }
    elseif (str_starts_with($a, '--arch=')) { $arch = substr($a, 7); }
    elseif (str_starts_with($a, '--name=')) { $name = substr($a, 7); }
    elseif ($a === '--dry-run') { $dryRun = true; }
    elseif ($a === '-h' || $a === '--help') { usage(); exit(0); }
}

function usage(): void
{
    echo "استفاده: bin/php scripts/bootstrap-project.php --target=<dir> [--arch=mvc|layered|adr|clean-hexagonal|vertical-slice|modular-monolith] [--name=App] [--dry-run]\n";
}

if ($target === '') { usage(); exit(1); }
$target = rtrim($target, '/');
if (is_dir($target) && (glob($target . '/*') !== [])) {
    fwrite(STDERR, "[bootstrap] خطا: مقصد غیرخالی است: {$target}\n");
    exit(1);
}

echo "[bootstrap] معماری: {$arch} | مقصد: {$target}" . ($dryRun ? " (dry-run)" : '') . "\n";

/** ساخت پوشه‌ها بر اساس معماری (ARCHITECTURE-MATRIX.md) */
$dirs = [
    'base' => ['public', 'config', 'scripts', 'tests', 'data', 'var/log', 'storage'],
];
$archDirs = [
    'layered' => ['src/Presentation', 'src/Application', 'src/Domain', 'src/Infrastructure'],
    'mvc' => ['src/Controller', 'src/Model', 'src/View'],
    'adr' => ['src/Action', 'src/Domain', 'src/Responder'],
    'clean-hexagonal' => ['src/Domain', 'src/Application', 'src/Infrastructure/Persistence', 'src/Infrastructure/Http', 'src/Ports'],
    'vertical-slice' => ['src/Features', 'src/Shared'],
    'modular-monolith' => ['src/Modules', 'src/Shared'],
];
// رفع F2: پوشه‌های معماری باید از مقادیر $archDirs بیایند (لیست هستند — array_keys
// اندیس عددی می‌دهد) و کلیدهای `$dirs[$d] = []` در merge مقادیر از بین می‌رفتند.
$mkDirs = [...$dirs['base'], ...($archDirs[$arch] ?? [])];
foreach ($mkDirs as $d) {
    $path = $target . '/' . $d;
    echo $dryRun ? "  [mkdir] {$d}\n" : (($mk = @mkdir($path, 0775, true)) || is_dir($path) ? "  [mkdir] {$d}\n" : "  [mkdir-FAIL] {$d}\n");
}

/** کپی فایل‌های پایه از skeleton و scaffolds */
$copies = [
    ['examples/skeleton-project/public/index.php', 'public/index.php'],
    ['examples/skeleton-project/config/config.php', 'config/config.php'],
    ['examples/skeleton-project/src/autoload.php', 'src/autoload.php'],
    ['examples/skeleton-project/src/routes.php', 'src/routes.php'],
    ['examples/skeleton-project/src/db-connection.php', 'src/db-connection.php'], // رفع M1: اتصال DB جدا شد و باید همراه routes.php کپی شود
    ['examples/skeleton-project/src/App/Support/helpers.php', 'src/App/Support/helpers.php'],
    ['examples/skeleton-project/src/App/Models/User.php', 'src/App/Models/User.php'],
    ['examples/skeleton-project/src/App/Models/UserStatus.php', 'src/App/Models/UserStatus.php'], // رفع F21: enum فایل مستقل
    ['examples/skeleton-project/src/App/Repositories/UserRepository.php', 'src/App/Repositories/UserRepository.php'],
    ['examples/skeleton-project/src/App/Controllers/HomeController.php', 'src/App/Controllers/HomeController.php'],
    ['examples/skeleton-project/src/App/Controllers/UserController.php', 'src/App/Controllers/UserController.php'],
    ['examples/skeleton-project/src/App/views/layout.php', 'src/App/views/layout.php'],
    ['examples/skeleton-project/src/App/views/home.php', 'src/App/views/home.php'],
    ['examples/skeleton-project/src/App/views/users.php', 'src/App/views/users.php'],
    ['examples/skeleton-project/scripts/serve.sh', 'scripts/serve.sh'],
    ['examples/skeleton-project/scripts/test-runner.php', 'scripts/test-runner.php'],
    ['examples/skeleton-project/tests/SmokeTest.php', 'tests/SmokeTest.php'],
    ['examples/skeleton-project/tests/Unit/UserRepositoryTest.php', 'tests/Unit/UserRepositoryTest.php'],
    ['templates/config-template.php', 'config/config-template.php'],
];
// scaffolds به src/Pure/ (نگاشت namespace => مسیر)
$scaffoldMap = [
    'autoloader.php' => 'Pure/Autoload/Autoloader.php',
    'router.php' => 'Pure/Http/Router.php',
    'request.php' => 'Pure/Http/Request.php',
    'response.php' => 'Pure/Http/Response.php',
    'pipeline.php' => 'Pure/Http/MiddlewarePipeline.php',
    'http-client.php' => 'Pure/Http/HttpClient.php',
    'container.php' => 'Pure/Core/Container.php',
    'event-dispatcher.php' => 'Pure/Core/EventDispatcher.php',
    'config.php' => 'Pure/Core/Config.php',
    'error-handler.php' => 'Pure/Core/ErrorHandler.php',
    'pdo-factory.php' => 'Pure/Db/PDOFactory.php',
    'transaction-manager.php' => 'Pure/Db/TransactionManager.php',
    'query-builder.php' => 'Pure/Db/QueryBuilder.php',
    'repository.php' => 'Pure/Db/EntityRepository.php',
    'migrator.php' => 'Pure/Db/Migrator.php',
    'hydrator.php' => 'Pure/Db/EntityHydrator.php',
    'session.php' => 'Pure/Security/Session.php',
    'csrf.php' => 'Pure/Security/Csrf.php',
    'validator.php' => 'Pure/Validation/Validator.php',
    'crypto.php' => 'Pure/Security/Crypto.php',
    'rate-limiter.php' => 'Pure/Security/RateLimiter.php',
    'cache.php' => 'Pure/Infra/FileCache.php',
    'logger.php' => 'Pure/Logging/Logger.php',
    'command-bus.php' => 'Pure/Bus/CommandBus.php',
    'query-bus.php' => 'Pure/Bus/QueryBus.php',
    'event-store.php' => 'Pure/Bus/EventStore.php',
    'state-machine.php' => 'Pure/State/StateMachine.php',
    'view.php' => 'Pure/Web/View.php',
    'ulid.php' => 'Pure/Utils/Ulid.php',
    'mutex.php' => 'Pure/Infra/FileMutex.php',
    'queue.php' => 'Pure/Infra/FileQueue.php',
    'mailer.php' => 'Pure/Mail/Mailer.php',
    'jwt.php' => 'Pure/Auth/Jwt.php',
    'totp.php' => 'Pure/Auth/Totp.php',
    'file-storage.php' => 'Pure/Infra/FileStorage.php',
    'cli-runner.php' => 'Pure/Console/CliRunner.php',
    'health-check.php' => 'Pure/Infra/HealthCheck.php',
    'test-runner.php' => 'Pure/Testing/TestRunner.php',
];
foreach ($scaffoldMap as $src => $dst) {
    $copies[] = ['scaffolds/' . $src, 'src/' . $dst];
}

foreach ($copies as [$srcRel, $dstRel]) {
    $src = $root . '/' . $srcRel;
    $dst = $target . '/' . $dstRel;
    if (!is_file($src)) { echo "  [skip] {$srcRel} (موجود نیست)\n"; continue; }
    $dstDir = dirname($dst);
    if (!$dryRun) { @mkdir($dstDir, 0775, true); }
    echo $dryRun ? "  [copy] {$srcRel} => {$dstRel}\n"
        : (copy($src, $dst) ? "  [copy] {$srcRel} => {$dstRel}\n" : "  [copy-FAIL] {$srcRel}\n");
}

// فایل‌های پایه از اسکلت/قالب‌ها کپی می‌شوند (بدون تولید رشته‌ای — کپی منبع حقیقت است)
$namespace = preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'App';

if (!$dryRun) {
    @touch($target . '/data/.gitkeep');
    // ذخیره‌ی namespace پروژه برای کد تولیدی آینده
    file_put_contents($target . '/config/.project-name', $namespace);
}

echo "[bootstrap] تمام شد. (namespace پروژه: {$namespace}\\)\n";
// صداقت درباره‌ی مختصات واقعی (رفع F2): فایل‌ها با چیدمان پایه‌ی اسکلت کپی می‌شوند
// و --name فعلاً فقط در config/.project-name ذخیره می‌شود؛ بازنویسی namespace فایل‌های
// کپی‌شده دستی است (سند C-PS ساختار پروژه).
echo "یادداشت: --name در config/.project-name ذخیره شد؛ چیدمان پایه از اسکلت کپی شده است.\n";
echo "گام‌های بعدی:\n";
echo "  1) bin/php -S 127.0.0.1:8000 -t {$target}/public\n";
echo "  2) bin/php {$target}/scripts/test-runner.php\n";
echo "  3) اسناد معماری {$arch}: docs/01-architecture/styles/\n";
