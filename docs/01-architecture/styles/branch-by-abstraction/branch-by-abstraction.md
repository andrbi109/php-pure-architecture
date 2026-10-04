# A-15 — Branch by Abstraction

## 1. هدف (Purpose)

تعویض تدریجی **یک پیاده‌سازی** درون کدبیس، بدون شاخه‌ی موازی طولانی در گیت و بدون توقف سیستم:

1. یک **لایه‌ی انتزاعی (Interface)** روی پیاده‌سازی فعلی می‌کشیم.
2. پیاده‌سازی جدید را **پشت همان انتزاع** می‌نویسیم.
3. انتخاب را به **Factory دستی** با کلید پیکربندی می‌سپاریم، محیط‌به‌محیط جابه‌جا می‌کنیم و سرانجام پیاده‌سازی قدیم را **برای همیشه حذف** می‌کنیم.

مثال این سند: تعویض Storage از File به PDO در پشت `StorageInterface`، بدون آنکه مصرف‌کنندگان کد تغییر کنند.

## 2. پیش‌نیازها (Prerequisites)

- PHP 8.x با `declare(strict_types=1)`؛ اجرای همه‌چیز با `bin/php`.
- `scaffolds/config.php` — نگه‌داری کلید درایور (`driver: file|pdo`)؛ `scaffolds/pdo-factory.php` — ساخت اتصال PDO به MariaDB فضای کاربر (پورت 13306). آشنایی با A-14 (Strangler Fig) به‌عنوان جایگزین نزدیک؛ مقایسه در بخش Trade-offs.

## 3. مفهوم (Concept)

- مشکل پایه: وقتی مصرف‌کنندگان مستقیم `new FileStorage()` می‌نویسند، تعویض پیاده‌سازی یعنی ویرایش ده‌ها نقطه. راه‌حل، کشیدن انتزاع و **هم‌سویی همه‌ی مصرف‌کنندگان روی قرارداد** است.
- «Branch» این الگو شاخه‌ی گیت نیست؛ **شاخه‌ی منطقی در کد پشت انتزاع** است: هر دو پیاده‌سازی هم‌زمان در کدبیس هستند و فقط Factory تصمیم می‌گیرد. سوئیچ کوچک و برگشت‌پذیر است (تغییر یک کلید پیکربندی، نه یک deploy دو-رو) و پایان کار، حذف است: بعد از پایداری، پیاده‌سازی قدیم و شاخه‌ی مربوط در Factory پاک می‌شوند تا انتزاع موقتی، دائمی نشود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| شاخه‌ی موازی گیت (Long-lived Branch) | کد قدیم دست‌نخورده می‌ماند | رگبار Merge؛ دو دنیا واگرا می‌شوند | تقریباً هرگز در تیم‌های کوچک |
| Branch by Abstraction (این سند) | سوئیچ کوچک و برگشت‌پذیر؛ تست‌پذیری هر دو نسخه | یک Interface و Factory اضافه می‌سازد | تعویض یک مؤلفه‌ی درون‌کدبیس |
| Strangler Fig (A-14) | کنترل ترافیک واقعی با درصد و پرچم | سنگین‌تر؛ برای کل سیستم طراحی شده | مهاجرت مسیرهای ترافیک واقعی |

**مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Strangler Fig (سطح «یک مؤلفه»):**

| محور | Branch by Abstraction (این سند) | Strangler Fig (A-14) |
|---|---|---|
| سطح مهاجرت | یک مؤلفه/وابستگی در کدبیس | کل سیستم یا ماژول با ترافیک واقعی |
| نقش شبکه و درصد ترافیک | ندارد؛ انتخاب در کد با Factory | دارد؛ Routing ترکیبی + Feature Flag |
| ابزار اصلی | Interface + Factory دستی + Config | Adapter + RoutingRule + FeatureFlags |
| بازگشت به عقب | تغییر یک کلید config | خاموش‌کردن پرچم در حین کار |
| پایان کار | حذف پیاده‌سازی قدیم از کدبیس | خاموشی کامل سیستم Legacy |

## 5. طراحی (Design)

```
       قبل (کوپلینگ مستقیم)                    بعد (پشت انتزاع)
┌──────────────┐                        ┌──────────────┐
│ OrderService │─new─► FileStorage      │ OrderService │──► StorageInterface
│ ReportModule │─new─► FileStorage      │ ReportModule │   (تنها قرارداد مجاز)
└──────────────┘                        └──────┬───────┘
                                  ┌────────────────────────────┐
                                  │ StorageFactory (تنها انتخاب‌گر) │
                                  │  driver=file → FileStorage │
                                  │  driver=pdo  → PdoStorage  │
                                  └────────────────────────────┘
```

مراحل جابه‌جایی و حذف نهایی:

1. کشیدن `StorageInterface` و Implements-کردن `FileStorage` — بدون تغییر رفتار.
2. تغییر تایپ‌ها در مصرف‌کنندگان به `StorageInterface` — هیچ منطقی عوض نمی‌شود.
3. نوشتن `PdoStorage` پشت همان قرارداد؛ یک مجموعه‌ی تست قراردادی برای هر دو نسخه.
4. انتخاب با `StorageFactory` و کلید `driver`؛ جابه‌جایی محیط‌به‌محیط (dev → production).
5. **حذف نهایی**: پاک‌کردن `FileStorage`، شاخه‌ی `'file'` در Factory و کلید `driver` از پیکربندی.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

/** ۱) لایه‌ی انتزاعی — تنها قراردادی که مصرف‌کنندگان مجاز به دیدن آن هستند */
interface StorageInterface
{
    public function put(string $key, string $content): void;
    public function get(string $key): ?string;
    public function delete(string $key): void;
}

/** ۲) پیاده‌سازی فعلی (File) — بعد از جابه‌جایی کامل حذف خواهد شد */
final class FileStorage implements StorageInterface
{
    public function __construct(private readonly string $baseDir) {}

    private function path(string $key): string // کلید فقط کاراکترهای امن؛ ضد path traversal
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,100}$/', $key) !== 1) {
            throw new \InvalidArgumentException('کلید نامعتبر است');
        }
        return $this->baseDir . '/' . $key . '.txt';
    }

    public function put(string $key, string $content): void
    {
        if (!is_dir($this->baseDir) && !mkdir($this->baseDir, 0770, true) && !is_dir($this->baseDir)) {
            throw new \RuntimeException('ساخت پوشه‌ی ذخیره‌سازی ناموفق بود');
        }
        file_put_contents($this->path($key), $content, LOCK_EX);
    }

    public function get(string $key): ?string
    {
        $p = $this->path($key);
        return is_file($p) ? (string) file_get_contents($p) : null;
    }

    public function delete(string $key): void
    {
        $p = $this->path($key);
        if (is_file($p)) { unlink($p); }
    }
}

/** ۳) پیاده‌سازی جدید (PDO/MariaDB) — همان قرارداد؛ فقط Prepared Statement */
final class PdoStorage implements StorageInterface
{
    public function __construct(private readonly \PDO $pdo)
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS storage (k VARCHAR(100) PRIMARY KEY, v MEDIUMTEXT NOT NULL)');
    }

    public function put(string $key, string $content): void
    {
        $st = $this->pdo->prepare('INSERT INTO storage (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = :v2');
        $st->execute(['k' => $key, 'v' => $content, 'v2' => $content]);
    }

    public function get(string $key): ?string
    {
        $st = $this->pdo->prepare('SELECT v FROM storage WHERE k = :k');
        $st->execute(['k' => $key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    public function delete(string $key): void
    {
        $this->pdo->prepare('DELETE FROM storage WHERE k = :k')->execute(['k' => $key]);
    }
}
/** ۴) Factory دستی — تنها نقطه‌ی انتخاب پیاده‌سازی؛ کلید = پیکربندی */
final class StorageFactory
{
    /** @param array{driver?:string, path?:string, dsn?:string, user?:string, pass?:string} $config */
    public static function create(array $config): StorageInterface
    {
        return match ($config['driver'] ?? 'file') {
            'pdo' => new PdoStorage(new \PDO(
                $config['dsn'] ?? 'mysql:host=127.0.0.1;port=13306;dbname=app;charset=utf8mb4',
                $config['user'] ?? 'root',
                $config['pass'] ?? '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
            )),
            default => new FileStorage($config['path'] ?? sys_get_temp_dir() . '/pure-storage'),
        };
    }
}

// ── ۵) جابه‌جایی تدریجی: مصرف‌کننده فقط قرارداد و Factory را می‌بیند ───
$storage = StorageFactory::create(['driver' => $argv[1] ?? 'file']); // در وب از Config، نه argv
$storage->put('note-1', 'متن ذخیره‌شده روی ' . $storage::class);
echo $storage->get('note-1') . "\n";
$storage->delete('note-1');
echo 'پس از حذف: ' . var_export($storage->get('note-1'), true) . "\n";
```

## 7. مثال استفاده (Usage)

```bash
# مرحله‌ی قبل از جابه‌جایی: همچنان روی File
bin/php examples/storage-switch.php file
# خروجی انتظاری:
# متن ذخیره‌شده روی FileStorage
# پس از حذف: NULL
# مرحله‌ی جابه‌جایی: همین کد با PDO (نیازمند MariaDB فضای کاربر روی 127.0.0.1:13306)
scripts/mariadb-start.sh
bin/php examples/storage-switch.php pdo
# خروجی انتظاری:
# متن ذخیره‌شده روی PdoStorage
# پس از حذف: NULL
```

## 8. محدودیت‌ها و هشدارها (Limitations)

- در sandbox افزونه‌ی `pdo_sqlite` غایب است؛ برای PDO از MariaDB فضای کاربر (پورت 13306) و برای تست سبک از کلاس SQLite3 استفاده کنید.
- انتزاع، «بدلی» نیست: هر قابلیت اختصاصی (مثل لیست‌کردن فایل‌ها) یا به قرارداد اضافه می‌شود یا در دوران گذار در دسترس نیست؛ قرارداد را قبل از انتقال کامل قفل کنید.
- حالت‌های ذخیره‌شده‌ی قدیم (فایل‌ها) خودشان باید مهاجرت داده شوند؛ این الگو فقط کد را تعویض می‌کند، نه داده را. `php -S` تک‌نخی و پردازش‌ها ephemeral هستند.
- در پروژه‌های بزرگ‌تر Factory را با `scaffolds/container.php` ترکیب کنید و Factory را فقط نقطه‌ی ساخت نگه دارید.

## 9. چک‌لیست کیفیت (Checklist)

- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (اعتبارسنجی کلید با regex ضد path traversal؛ فقط Prepared Statement در PdoStorage)
- [ ] تست قرارداد مشترک روی هر دو پیاده‌سازی وجود دارد و حذف نسخه‌ی قدیم در نقشه است

## 10. منابع و ارجاعات (References)

- php.net — Interfaces و Object Interfaces: https://www.php.net/manual/en/language.oop5.interfaces.php
- php.net — PDO::prepare و Prepared Statements: https://www.php.net/manual/en/pdo.prepare.php
- php.net — Match expression: https://www.php.net/manual/en/control-structures.match.php
