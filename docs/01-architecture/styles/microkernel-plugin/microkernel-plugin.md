# A-10 — Microkernel / Plugin

## 1. هدف (Purpose)
جداسازی «هسته‌ی حداقلی» از «رفتارهای قابل‌نصب»: Microkernel فقط چرخه‌ی عمر plugin (کشف، اعتبارسنجی قرارداد، ثبت، فراخوانی امن) را می‌شناسد و هر قابلیت کسب‌وکار به‌صورت Plugin جدا اضافه می‌شود. نمونه‌ی این سند: هسته‌ی پرداخت فروشگاه کوچک (سناریوی سفارش‌ها) با دو plugin واقعی — ZarinpalFake و BankTransfer — که از پوشه‌ی plugins/ کشف، بارگذاری و ثبت می‌شوند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (Interface، Closure، `instanceof`، catch چندگانه با Throwable).
- `scaffolds/container.php` — تزریق وابستگی‌های plugin در Composition Root؛ و `scaffolds/logger.php` برای ردیابی بارگذاری.
- آشنایی با `scaffolds/autoloader.php` (در این سند بارگذاری با require مستقیم انجام می‌شود).
- اجرای همه‌ی نمونه‌ها فقط با `bin/php`.

## 3. مفهوم (Concept)
- **Microkernel (Core):** حداقلِ ممکن — اسکن پوشه‌ی pluginها، کنترل قرارداد و نسخه، رجیستری و فراخوانی ایزوله.
- **Plugin:** واحد رفتارِ قابل‌نصب؛ کلاسی که `PluginInterface` را پیاده می‌کند و خودش را معرفی می‌کند.
- **Contract:** تنها قرارداد بین Core و Plugin؛ plugin هیچ دانشی از داخل هسته ندارد.
- **بارگذاری پویا و Registration:** اسکن `plugins/*.php` با `glob`، اجرا با `require` و فراخوانی `register()`؛ pluginها خوداعلان‌اند و افزودن درگاه یعنی رهاکردن فایل.
- **مدیریت سازگاری نسخه:** هر plugin نسخه‌ی API مورد نیاز را اعلام می‌کند؛ ناسازگار → رد با پیام واضح.
- **ایزوله‌سازی خطا:** استثنای هر plugin گرفته می‌شود تا هسته و روش‌های دیگر از کار نیفتند.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Microkernel / Plugin | افزودن روش پرداخت بدون تغییر هسته؛ نصب با رهاکردن فایل | غیرمستقیم‌شدن جریان؛ دیباگ دشوارتر | نقاط اتصال پایدار + تنوع رفتار |
| Modular Monolith | مرز ماژول با ترکیب صریح و تست آسان | افزودن رفتار نیازمند ویرایش bootstrap | تفکیک دامنه‌ها بدون «نصب در زمان اجرا» |
| if/switch در هسته | ساده و مستقیم | هر روش جدید یعنی ویرایش هسته | تعداد روش‌ها کم و ثابت |
| Composer Package | توزیع و مدیریت وابستگی استاندارد | در محیط بدون Composer سنگین است | توزیع عمومی بین پروژه‌ها |

مقایسه‌ی صریح با جایگزین نزدیک: نزدیک‌ترین گزینه Modular Monolith است؛ تفاوت کلیدی در «زمان نصب رفتار» است. در Modular Monolith ماژول‌ها در Composition Root به هم بسته می‌شوند و افزودن درگاه پرداخت یعنی ویرایش bootstrap؛ در Microkernel کافی است فایل plugin را در `plugins/` بگذارید و هسته آن را کشف و ثبت می‌کند. اگر «نصب بدون ویرایش هسته» ارزش واقعی دارد، Microkernel را برگزینید؛ اگر تعداد گزینه‌ها محدود و معلوم است، Modular Monolith ساده‌تر و شفاف‌تر است.

## 5. طراحی (Design)
```
┌─────────────────────── Core: PaymentKernel ───────────────────────┐
│ PluginLoader ──scans──▶ plugins/*.php ──require──▶ کلاس‌ها        │
│      │ check apiVersion() ──▶ new ──▶ register()                  │
│      ▼                                                            │
│ Registry: [zarinpal_fake => ZarinpalFakePlugin,                   │
│            bank_transfer => BankTransferPlugin]                   │
└──────────────┬────────────────────────────────────────────────────┘
               │ charge(method, amount, orderId) ← از سمت سفارش‌ها
        ┌──────▼──────┐
        │  Plugin     │──▶ ZarinpalFakePlugin / BankTransferPlugin
        └─────────────┘
```
ساختار فایل/کلاس:
- `src/Payment/PluginInterface.php` — قرارداد: name، apiVersion، register، charge.
- `src/Payment/PluginLoader.php` — اسکن plugins/ با glob، require و کشف کلاس.
- `src/Payment/PaymentKernel.php` — رجیستری + فراخوانی امن و ایزوله‌ی خطا.
- `plugins/zarinpal_fake.php` و `plugins/bank_transfer.php` — دو plugin نمونه.
تصمیمات کلیدی:
1. هسته هیچ دانشی از درگاه‌ها ندارد؛ فقط PluginInterface را می‌شناسد.
2. سازگاری نسخه با مقایسه‌ی `apiVersion()` با نسخه‌ی قرارداد هسته ("1.0") کنترل می‌شود.
3. خطای charge هر plugin با try/catch گرفته و به خروجی استاندارد `['ok' => false, ...]` تبدیل می‌شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace App\Payment;

// قرارداد Core ↔ Plugin — تنها نقطه‌ی اتصال مجاز
interface PluginInterface
{
    public function name(): string;        // شناسه‌ی یکتای plugin
    public function apiVersion(): string;  // نسخه‌ی API مورد نیاز، مثل "1.0"
    public function register(): void;      // نصب: ثبت جدول، مسیر یا پیکربندی
    /** اجرای پرداخت؛ خروجی استاندارد موفقیت/خطا */
    public function charge(int $amountToman, string $orderId): array;
}

// بارگذار پویا — پوشه‌ی plugins/ را می‌اسکند و فایل‌ها را require می‌کند
final class PluginLoader
{
    /** @var list<string> خطاهای بارگذاری برای نمایش در پنل مدیریت */
    public array $errors = [];
    public function __construct(private string $pluginDir) {}
    /** @return list<PluginInterface> همه‌ی pluginهای معتبر */
    public function load(): array
    {
        $loaded = [];
        foreach (glob($this->pluginDir . '/*.php') ?: [] as $file) {
            try {
                require $file;                                  // بارگذاری کد plugin
                $class = $this->detectClass($file);
                if ($class === null) { continue; }
                $plugin = new $class();
                if (!$plugin instanceof PluginInterface) {
                    $this->errors[] = basename($file) . ': قرارداد PluginInterface را پیاده نمی‌کند';
                    continue;
                }
                if ($plugin->apiVersion() !== '1.0') {          // مدیریت سازگاری نسخه
                    $this->errors[] = $plugin->name() . ': نسخه‌ی API ناسازگار';
                    continue;
                }
                $loaded[] = $plugin;
            } catch (\Throwable $e) {
                $this->errors[] = basename($file) . ': ' . $e->getMessage();
            }
        }
        return $loaded;
    }
    /** قرارداد نام‌گذاری: zarinpal_fake.php → App\Plugins\ZarinpalFakePlugin */
    private function detectClass(string $file): ?string
    {
        $class = 'App\Plugins\\' . str_replace('_', '', ucwords(basename($file, '.php'), '_')) . 'Plugin';
        return class_exists($class) ? $class : null;
    }
}

// هسته‌ی پرداخت — حداقلی و کاملاً بی‌خبر از درگاه‌ها
final class PaymentKernel
{
    /** @var array<string, PluginInterface> */
    private array $registry = [];
    public function install(PluginInterface $plugin): void
    {
        $plugin->register();
        $this->registry[$plugin->name()] = $plugin;
    }
    /** فراخوانی امن: خطای هر plugin ایزوله می‌شود */
    public function charge(string $method, int $amountToman, string $orderId): array
    {
        $plugin = $this->registry[$method] ?? null;
        if ($plugin === null) {
            return ['ok' => false, 'error' => 'روش پرداخت نصب نشده: ' . $method];
        }
        try {
            return $plugin->charge($amountToman, $orderId);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'خطای plugin: ' . $e->getMessage()];
        }
    }
    /** @return list<string> نام روش‌های نصب‌شده */
    public function methods(): array { return array_keys($this->registry); }
}

namespace App\Plugins;

use App\Payment\PluginInterface;
// Plugin ۱: درگاه ساختگی زرین‌پال — فقط قرارداد را می‌شناسد
final class ZarinpalFakePlugin implements PluginInterface
{
    public function name(): string { return 'zarinpal_fake'; }
    public function apiVersion(): string { return '1.0'; }
    public function register(): void { /* مثلاً ثبت جدول تراکنش یا مسیر callback */ }
    public function charge(int $amountToman, string $orderId): array
    {
        return ['ok' => true, 'ref' => 'ZP-' . bin2hex(random_bytes(4))];
    }
}
// Plugin ۲: انتقال بانکی — همان قرارداد، رفتار متفاوت
final class BankTransferPlugin implements PluginInterface
{
    public function name(): string { return 'bank_transfer'; }
    public function apiVersion(): string { return '1.0'; }
    public function register(): void {}
    public function charge(int $amountToman, string $orderId): array
    {
        return ['ok' => true, 'ref' => 'BT-' . $orderId, 'note' => 'پس از تأیید بانک'];
    }
}
```
Use Case کامل: هسته‌ی پرداخت دو plugin را از plugins/ کشف و نصب می‌کند؛ سفارش «پسته‌ی ۵۰۰ گرمی» با zarinpal_fake شارژ می‌شود و درخواست روش ناشناخته خروجی استاندارد خطا می‌گیرد بدون آنکه هسته بشکند.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "scaffolds/autoloader.php";
$kernel = new App\Payment\PaymentKernel();
$loader = new App\Payment\PluginLoader(__DIR__ . "/plugins");
foreach ($loader->load() as $plugin) { $kernel->install($plugin); }
echo "روش‌ها: " . implode(", ", $kernel->methods()) . PHP_EOL;
print_r($kernel->charge("zarinpal_fake", 300000, "ORD-5"));
print_r($kernel->charge("unknown", 100, "ORD-6"));
'
# خروجی انتظاری:
# روش‌ها: zarinpal_fake, bank_transfer
# Array ( [ok] => 1 [ref] => ZP-a1b2c3d4 )
# Array ( [ok] => [error] => روش پرداخت نصب نشده: unknown )
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- pdo_sqlite در بیلد استاتیک sandbox غایب است → SQLite3 یا MariaDB کاربر-فضا روی پورت 13306.
- php -S تک‌نخی است؛ کشف و نصب pluginها را در هر بوت/درخواست انجام دهید.
- پردازش‌ها در هر نشست دوباره استارت می‌شوند؛ رجیستری بین درخواست‌ها در حافظه نمی‌ماند.
- اجرای همه‌چیز فقط با bin/php؛ در PluginLoader فقط require و glob به‌کار رفته و eval/exec/system/passthru/proc_open/popen ممنوع است.
- `require` از مسیر ثابت plugins/ یعنی اجرای کد دلخواه؛ محتوا و مبدأ فایل‌ها را پیش از نصب اعتبارسنجی کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون توابع اجرای فرمان؛ require فقط از مسیر ثابت plugins/)
- [ ] خطای هر plugin ایزوله است و هسته را از کار نمی‌اندازد

## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.glob.php — الگوی اسکن پوشه‌ی plugins
- php.net/manual/en/function.class-exists.php — کشف کلاس plugin پس از require
- php.net/manual/en/language.oop5.interfaces.php — قرارداد PluginInterface
