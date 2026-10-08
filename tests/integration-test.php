<?php

declare(strict_types=1);

/**
 * tests/integration-test.php — درگاه ۷: انتگراسیون مسیر write با دیتابیس واقعی
 * (فاز ۲ نقشه‌ی نقد v1.1.0 — پین‌شدن رفع N1، N2، N3)
 *
 * پیش‌زمینه (نقد reviews/critique-v1.1.0.md §۵): شش درگاه قبلی همه در سطح unit و سند
 * بودند؛ هیچ درگاهی چرخه‌ی کامل write (INSERT → SELECT → hydrate enum → UPDATE → DELETE)
 * را روی دیتابیس واقعی اجرا نمی‌کرد و دقیقاً در همان مسیرِ اجرانشده سه باگ N1/N2/N3
 * پنهان مانده بود. قانون: «هر مسیری که در هیچ درگاهی اجرا نمی‌شود، تأییدنشده است.»
 *
 * اجرا: bin/php tests/integration-test.php          (فقط اگر socket آماده باشد)
 *       bash tests/integration-test.sh               (استارت idempotent + اجرای درگاه — توصیه‌شده)
 *
 * قرارداد خروجی:
 *  - PASS=۰ FAIL=۰ SKIP → MariaDB در دسترس نیست؛ exit 0 ولی هیچ ادعای سبزی ثبت نمی‌شود
 *    (COMPLIANCE باید «اجرا نشد» را شفاف بنویسد — صداقت در سطح قابلیت، نه فقط سطح تست).
 *  - هر شکست واقعی → FAIL + exit 1.
 * نکته: این درگاه روی PDOFactory و EntityRepository «وندرشده‌ی اسکلت» اجرا می‌شود
 * (نه scaffolds) تا هم‌خوانی دو وسیله‌ی تحویل هم به‌صورت اجرایی تست شود (رفع N2).
 * و بررسی socket با file_exists انجام می‌شود نه is_file — Unix socket فایل معمولی
 * نیست و is_file همیشه false می‌دهد (رفع N1 — همین یک کلمه بود که مسیر MariaDB را کور کرده بود).
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function itest(string $name, callable $fn): void
{
    global $pass, $fail;
    try {
        $detail = $fn();
        $pass++;
        echo "  PASS  {$name}" . ($detail !== null && $detail !== '' ? " — {$detail}" : '') . "\n";
    } catch (\Throwable $e) {
        $fail++;
        echo "  FAIL  {$name} — " . $e::class . ': ' . $e->getMessage() . "\n";
    }
}
function iexpect(bool $cond, string $msg): void
{
    if (!$cond) { throw new RuntimeException($msg); }
}

echo "[integration] PHP " . PHP_VERSION . " (" . PHP_SAPI . ") — درگاه ۷: مسیر write با DB واقعی\n";

// ---------- ۱) MariaDB نصب و آماده است؟ (نه → SKIP صادقانه، بدون شروع فرایند از PHP) ----------
$mariadbCli = $root . '/opt/mariadb/bin/mariadb';
$sock = $root . '/opt/mariadb/mysql.sock';
// شروع/توقف فرایند mariadbd از PHP انجام نمی‌شود (توابع process در RULES.json ممنوع‌اند و
// باید بمانند) — orchestration وظیفه‌ی bash است: tests/integration-test.sh همین کار را می‌کند.
if (!is_file($mariadbCli)) {
    echo "  SKIP  MariaDB نصب نیست — مسیر write با DB واقعی اجرا نشد (ادعایی ثبت نمی‌شود).\n";
    echo "        نصب و استارت: bash scripts/setup-mariadb.sh && bash scripts/mariadb-start.sh\n";
    echo "        سپس: bash tests/integration-test.sh\n";
    echo "[integration] نتیجه: PASS={$pass} FAIL={$fail} SKIP=1 (exit 0 — COMPLIANCE باید SKIP را شفاف بنویسد)\n";
    exit(0);
}
if (!file_exists($sock)) { // رفع N1: file_exists نه is_file — socket فایل معمولی نیست
    echo "  SKIP  MariaDB نصب است ولی socket در نشست جاری آماده نیست (پردازش‌ها ephemeral هستند).\n";
    echo "        استارت: bash scripts/mariadb-start.sh   سپس: bash tests/integration-test.sh\n";
    echo "[integration] نتیجه: PASS={$pass} FAIL={$fail} SKIP=1 (exit 0 — COMPLIANCE باید SKIP را شفاف بنویسد)\n";
    exit(0);
}

// ---------- ۲) اتصال از طریق PDOFactory «وندرشده‌ی اسکلت» (رفع N2) ----------
require $root . '/examples/skeleton-project/src/autoload.php';
$mariadbUser = get_current_user();

itest('N2: Pure\Db\PDOFactory وندرشده‌ی اسکلت بارگذاری و mariadbViaSocket اتصال می‌سازد', function () use ($sock, $mariadbUser) {
    iexpect(class_exists(\Pure\Db\PDOFactory::class), 'PDOFactory در زیرمجموعه‌ی vendored اسکلت نیست (N2)');
    $pdo = \Pure\Db\PDOFactory::mariadbViaSocket([
        'socket' => $sock,
        'database' => 'skeleton',
        'username' => $mariadbUser,
    ]);
    iexpect($pdo instanceof PDO, 'اتصال PDO ساخته نشد');
    $v = $pdo->query('SELECT VERSION() AS v')->fetch();
    return 'MariaDB ' . (string) ($v['v'] ?? '?');
});

function skelPdo(): PDO
{
    global $sock, $mariadbUser;
    static $pdo = null;
    return $pdo ??= \Pure\Db\PDOFactory::mariadbViaSocket(['socket' => $sock, 'database' => 'skeleton', 'username' => $mariadbUser]);
}

function skelRepo(): App\Repositories\UserRepository
{
    static $repo = null;
    if ($repo === null) {
        $repo = new App\Repositories\UserRepository(skelPdo());
        $repo->createTable('mysql'); // DDL با گویش هدف (رفع F21)
        skelPdo()->prepare("DELETE FROM users WHERE email LIKE '%@itest-skel.invalid'")->execute();
    }
    return $repo;
}

// ---------- ۳) چرخه‌ی کامل write: save → find → enum hydrate → update → findActive → delete (رفع N3) ----------
itest('N3: save() INSERT واقعی با mapping snake_case (قبلاً: Unknown column createdAt)', function () {
    $id = skelRepo()->save(new App\Models\User(name: 'کاربر انتگراسیون', email: 'insert@itest-skel.invalid', status: App\Models\UserStatus::Active));
    iexpect($id > 0, "save() باید id واقعی برگرداند — got {$id}");
    return "insert id={$id}";
});

itest('hydrate: find() با enum casting و DateTimeImmutable از ردیف واقعی', function () {
    $repo = skelRepo();
    $id = $repo->save(new App\Models\User(name: 'هیدریت', email: 'hydrate@itest-skel.invalid', status: App\Models\UserStatus::Active));
    $found = $repo->find($id);
    iexpect($found !== null, "find({$id}) null برگرداند");
    iexpect($found instanceof App\Models\User, 'Entity اشتباه hydrate شد');
    iexpect($found->status === App\Models\UserStatus::Active, 'enum از ردیف واقعی hydrate نشد');
    iexpect($found->createdAt instanceof DateTimeImmutable, 'created_at به DateTimeImmutable cast نشد');
    iexpect($found->name === 'هیدریت', 'نام از ردیف واقعی درست خوانده نشد');
    return "find({$id}) → status=Active ✓";
});

itest('N3: مسیر update — save() روی id>0 باید از mapping واحد (dehydrate) بگذرد', function () {
    $repo = skelRepo();
    $id = $repo->save(new App\Models\User(name: 'نسخه‌ی اول', email: 'update@itest-skel.invalid', status: App\Models\UserStatus::Pending));
    $first = $repo->find($id);
    iexpect($first !== null && $first->status === App\Models\UserStatus::Pending, 'رکورد اولیه Pending نیست');
    $repo->save(new App\Models\User(
        id: $id,
        name: 'نسخه‌ی دوم',
        email: 'update@itest-skel.invalid',
        status: App\Models\UserStatus::Active,
        createdAt: $first->createdAt,
    ));
    $second = $repo->find($id);
    iexpect($second !== null && $second->name === 'نسخه‌ی دوم', 'update اعمال نشد');
    iexpect($second->status === App\Models\UserStatus::Active, 'status در update تغییر نکرد');
    return "update id={$id} ✓";
});

itest('findActive(): فیلتر status روی داده‌ی واقعی', function () {
    $repo = skelRepo();
    $idA = $repo->save(new App\Models\User(name: 'فعال', email: 'active@itest-skel.invalid', status: App\Models\UserStatus::Active));
    $idB = $repo->save(new App\Models\User(name: 'غیرفعال', email: 'inactive@itest-skel.invalid', status: App\Models\UserStatus::Pending));
    $ids = array_map(fn ($u) => $u->id, $repo->findActive(100));
    iexpect(in_array($idA, $ids, true), 'کاربر Active در findActive نیست');
    iexpect(!in_array($idB, $ids, true), 'کاربر Pending نباید در findActive باشد');
    return "findActive شامل id={$idA} و نه id={$idB}";
});

itest('delete(): چرخه‌ی کامل تا پاک‌سازی', function () {
    $repo = skelRepo();
    $id = $repo->save(new App\Models\User(name: 'موقت', email: 'delete@itest-skel.invalid', status: App\Models\UserStatus::Active));
    iexpect($repo->delete($id) === 1, 'delete rowCount باید 1 باشد');
    iexpect($repo->find($id) === null, 'رکورد بعد از delete هنوز هست');
    return "delete({$id}) ✓";
});

// ---------- ۳٫۵) سناریوی wiring (رفع M1 — فاز ۲ نقد v1.2.0): کد واقعی اتصال اسکلت ----------
// تا v1.2.0 مؤلفه‌ها سبز بودند ولی «وایرینگ واقعی» اسکلت (buildUserRepository با مسیر socket
// درست) در هیچ درگاهی اجرا نمی‌شد — نتیجه: در clone تازه با MariaDB روشن، اسکلت هنوز
// «دیتابیس در دسترس» می‌گفت چون مسیر socket یک «..» کم داشت و پل آن فقط یک symlink
// کامیت‌نشده در workspace نویسنده بود (یافته‌ی M1). این سناریو دقیقاً همان تابع واقعی
// اسکلت را بارگذاری و اجرا می‌کند؛ هر مسیر/socket غلطی دیگر در CI می‌میرد.
itest('M1 wiring: buildUserRepository() واقعی اسکلت (db-connection.php) با socket ریشه‌ی مخزن متصل می‌شود', function () use ($root) {
    iexpect(is_file($root . '/examples/skeleton-project/src/db-connection.php'), 'db-connection.php در اسکلت نیست (M1)');
    require_once $root . '/examples/skeleton-project/src/db-connection.php';
    iexpect(function_exists('buildUserRepository'), 'buildUserRepository تعریف نشده (M1)');
    iexpect(function_exists('resolveMariadbSocket') && resolveMariadbSocket() !== null, 'socket کشف نشد — کاندیدهای مسیر اشتباه‌اند (M1)');
    $repo = buildUserRepository();
    iexpect($repo instanceof App\Repositories\UserRepository, 'wiring اسکلت repository نساخت — مسیر/کشف socket را بررسی کن (M1)');
    $id = $repo->save(new App\Models\User(name: 'وایرینگ M1', email: 'wiring@itest-skel.invalid', status: App\Models\UserStatus::Active));
    iexpect($repo->find($id) !== null, 'چرخه‌ی save/find روی wiring واقعی ناموفق بود');
    iexpect($repo->delete($id) === 1, 'پاک‌سازی سناریوی wiring ناموفق بود');
    return "buildUserRepository() → save/find/delete id={$id} ✓";
});

// ---------- ۴) پاک‌سازی نهایی (جدول می‌ماند، داده‌ی تست پاک می‌شود) ----------
try { skelPdo()->prepare("DELETE FROM users WHERE email LIKE '%@itest-skel.invalid'")->execute(); } catch (\Throwable) {}

echo "\n[integration] نتیجه: PASS={$pass} FAIL={$fail}\n";
echo "[integration] مسیر write با DB واقعی: " . ($fail === 0 ? 'اجرا شد و end-to-end تأیید شد' : 'شکست — N1/N2/N3 را بررسی کن') . "\n";
exit($fail === 0 ? 0 : 1);
