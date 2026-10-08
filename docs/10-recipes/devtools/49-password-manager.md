# R-49 — Password Manager (CLI)

## 1. هدف (Purpose)
مدیر رمز عبور خط فرمانی با PHP خالص: ذخیره‌ی رمزها در گاوصندوق (vault) رمزنگاری‌شده با Sodium secretbox، مشتق کلید از Master Password با KDF (Argon2id)، و Export/Import فقط‌متن‌رمز (ciphertext) — همراه هشدارهای امنیتی جدی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php` و افزونه‌ی `sodium` (در PHP 8.1+ هسته‌ای است)
- scaffoldها: `scaffolds/crypto.php` (کلاس `Pure\Security\Crypto` با `deriveKey` و `secretbox`) و `scaffolds/config.php`؛ ورودی تعاملی فقط از STDIN
- `declare(strict_types=1);` در همه‌ی فایل‌ها و امنیت خط پایه: بدون توابع ممنوع (`eval/exec/shell_exec/system/passthru/proc_open/popen`)

## 3. مفهوم (Concept)
- **KDF**: `Crypto::deriveKey(masterPassword, salt)` با Argon2id (`sodium_crypto_pwhash`) کلید 32بایتی می‌سازد؛ salt تصادفی 16بایتی و جدا ذخیره می‌شود (راز نیست ولی باید ثابت بماند).
- **Encryption/Vault**: هر رکورد با `sodium_crypto_secretbox` و nonce تصادفی یکتا رمز می‌شود؛ vault فایل JSON با ساختار `service ⇒ base64(nonce+ciphertext)` است و `sodium_memzero` رمز را از حافظه پاک می‌کند.
- **Export/Import**: خروجی فقط ciphertext همراه salt است؛ بدون Master Password بازیابی ناممکن می‌ماند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| Sodium secretbox + Argon2id | مقاوم، API ساده، nonce مدیریت‌شده | نیاز به ext-sodium | ✅ انتخاب این Recipe |
| openssl AES-256-GCM | در دسترس‌تر | مدیریت nonce/tag دستی و خطاخیز | ⚠️ |
| رمزنگاری با کلید ثابت | ساده | بحرانی: لو رفتن کلید ⇒ لو رفتن همه | ❌ ممنوع |
| ذخیره‌ی plaintext | — | تخلف امنیتی | ❌ ممنوع مطلق |

## 5. طراحی (Design)
- فرمان‌ها: `init`, `set <service>`, `get <service>`, `list`, `export <file>`, `import <file>`.
- مسیر vault: `var/vault.json` با مجوز 0600 و نوشتن اتمیک (tmp + rename)؛ salt در `var/vault.json.salt`؛ `get` فقط به STDOUT می‌نویسد.
- نام service با whitelist `[A-Za-z0-9_.-]{1,64}`؛ شکست decrypt ⇒ پیام عمومی بدون جزئیات رمزنگاری.

## 6. پیاده‌سازی (Implementation)

### گام ۱: گاوصندوق — `src/Security/Vault.php`
```php
<?php
declare(strict_types=1);
namespace App\Security;
final class Vault
{
    public function __construct(private string $file) {}
    /** @return array<string, string> نقشه‌ی service => ciphertext(base64) */
    public function read(): array
    {
        if (!is_file($this->file)) return [];
        $raw = file_get_contents($this->file);
        if ($raw === false) throw new \RuntimeException('خواندن vault ناموفق');
        return json_decode($raw, true) ?: [];
    }
    public function write(array $entries): void
    {
        $tmp = $this->file . '.tmp';
        file_put_contents($tmp, json_encode($entries, JSON_THROW_ON_ERROR), LOCK_EX);
        chmod($tmp, 0600);
        rename($tmp, $this->file);
    }
    public static function seal(string $plain, string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, $key);
        sodium_memzero($plain);
        return base64_encode($nonce . $cipher);
    }
    public static function open(string $blob, string $key): string
    {
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('blob نامعتبر');
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        if ($plain === false) throw new \RuntimeException('رمز عبور اصلی نادرست است');
        return $plain;
    }
}
```

### گام ۲: فرمان CLI — `bin/devtools/passman.php`
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../../scaffolds/crypto.php';
require __DIR__ . '/../../src/Security/Vault.php';
use App\Security\Vault;
use Pure\Security\Crypto;
$vaultFile = __DIR__ . '/../../var/vault.json';
$saltFile  = $vaultFile . '.salt';
$vault = new Vault($vaultFile);
fwrite(STDERR, 'Master Password: ');
$master = trim((string) fgets(STDIN));
if ($master === '') { fwrite(STDERR, "رمز اصلی نمی‌تواند خالی باشد\n"); exit(1); }
$salt = is_file($saltFile) ? (string) hex2bin(trim((string) file_get_contents($saltFile))) : random_bytes(16);
if (!is_file($saltFile)) { file_put_contents($saltFile, bin2hex($salt)); chmod($saltFile, 0600); }
$key = Crypto::deriveKey($master, $salt); // Argon2id → کلید 32بایتی
sodium_memzero($master);
$entries = $vault->read(); $svc = $argv[2] ?? '';
switch ($argv[1] ?? 'list') {
    case 'init':
        $vault->write([]); echo "vault initialized\n"; break;
    case 'set':
        if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $svc) !== 1) { fwrite(STDERR, "نام نامعتبر\n"); exit(1); }
        $secret = trim((string) fgets(STDIN));
        $entries[$svc] = Vault::seal($secret, $key);
        sodium_memzero($secret);
        $vault->write($entries);
        echo "saved: $svc\n";
        break;
    case 'get':
        $blob = $entries[$svc] ?? null; if ($blob === null) { fwrite(STDERR, "یافت نشد\n"); exit(1); }
        echo Vault::open($blob, $key), "\n";
        break;
    case 'list':
        foreach (array_keys($entries) as $k) echo $k, "\n";
        break;
    case 'export':
        $target = $argv[2] ?? ($vaultFile . '.export');
        file_put_contents($target, json_encode(['salt' => bin2hex($salt), 'entries' => $entries], JSON_THROW_ON_ERROR), LOCK_EX); chmod($target, 0600);
        echo "exported: $target (فقط ciphertext)\n";
        break;
    case 'import':
        $bundle = is_file($svc) ? json_decode((string) file_get_contents($svc), true) : null;
        if (!is_array($bundle) || !is_array($bundle['entries'] ?? null)) { fwrite(STDERR, "فایل نامعتبر\n"); exit(1); }
        foreach ($bundle['entries'] as $k => $v) {
            if (is_string($k) && is_string($v) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $k) === 1) $entries[$k] ??= $v;
        }
        $vault->write($entries);
        echo "imported\n";
        break;
    default:
        fwrite(STDERR, "فرمان نامعتبر\n"); exit(1);
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/devtools/passman.php set github   # رمز اصلی و secret را در prompt وارد کنید
bin/php bin/devtools/passman.php list
bin/php bin/devtools/passman.php get github
```
خروجی انتظاری:
```
saved: github
github
ghp_xxxxxxxxxxxx
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- **هشدار جدی**: فراموشی Master Password ⇒ بازیابی ناممکن است (رفتار درست؛ نسخه‌ی پشتیبانِ رمز اصلی فقط خارج از ماشین نگه داشته شود).
- **هشدار**: رمز فقط از STDIN گرفته شود؛ آرگومان خط فرمان و متغیر محیطی ممنوع (`ps` و `/proc` لو می‌دهند)؛ prompt ترمینال رمز را نمایش می‌دهد — جلسه‌ی اشتراکی ممنوع.
- Import فقط با bundle شامل salt معنادار است (salt متفاوت ⇒ بازگشایی‌ناپذیر)؛ این ابزار جای keystore سیستمی (Keychain) را نمی‌گیرد و multi-user نیست.
- `pdo_sqlite` غایب است و این Recipe از DB استفاده نمی‌کند؛ همه‌چیز با `bin/php` اجرا می‌شود و پردازش‌ها ephemeral هستند.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Argon2id، secretbox با nonce یکتا، chmod 0600، بدون plaintext روی دیسک)
- [ ] sodium_memzero برای پاک‌سازی رمز در حافظه فراخوانی شده است

## 10. منابع و ارجاعات (References)
- php.net — `sodium_crypto_secretbox`: https://www.php.net/manual/en/function.sodium-crypto-secretbox.php
- php.net — `sodium_crypto_pwhash`: https://www.php.net/manual/en/function.sodium-crypto-pwhash.php
- php.net — `sodium_memzero`: https://www.php.net/manual/en/function.sodium-memzero.php
