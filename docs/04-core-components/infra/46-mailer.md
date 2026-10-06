# C-46 — Mailer سبک

## 1. هدف (Purpose)
ارسال ایمیل بدون هیچ کتابخانه‌ی خارجی با دو مسیر: تابع بومی `mail()` و کلاینت SMTP خام روی `stream_socket_client`. ایمیل‌ها MIME معتبر (multipart/alternative با متن ساده‌ی خودکار از HTML) و هدرهای امن ضد Header Injection دارند. پیاده‌سازی مرجع: `scaffolds/mailer.php` (کلاس `Pure\Mail\Mailer`).

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/mailer.php` در `src/Pure/Mail/` (سند A-04)؛ در Production واقعی MTA برای `mail()` یا دسترسی SMTP لازم است.
- sandbox: سرویس ایمیل واقعی ندارد؛ تست فقط مسیر اعتبارسنجی هدرها با `bin/php` انجام می‌شود.

## 3. مفهوم (Concept)
- **Header Injection**: اگر مقدار هدر (To، Subject و...) حاوی `\r\n` باشد، مهاجم می‌تواند هدر دلخواه (BCC انبوه، From جعلی) تزریق کند؛ دفاع: `assertNoHeaderInjection` (استثنا روی هر CRLF) و `sanitize` (حذف `\r\n\0`) پیش از ساخت هدرها.
- **MIME ساخت**: HTML و متن ساده‌ی مشتق‌شده از آن (`htmlToText`) در دو بخش base64 با boundary تصادفی `random_bytes(16)` — base64 مشکل خطوط بلند و یونیکد را حل می‌کند.
- **SMTP خام**: دنباله‌ی `EHLO → (AUTH LOGIN) → MAIL FROM → RCPT TO → DATA → QUIT` با بررسی کد پاسخ هر مرحله و DOT-stuffing؛ ارسال‌های محصول از صف (سند C-47) انجام می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | mail() | SMTP خام (stream_socket_client) |
|---|---|---|
| پیکربندی | تکیه بر sendmail سرور | host/port/user/pass صریح |
| کنترل پروتکل | هیچ (سیاه‌جعبه) | کامل؛ کد پاسخ هر مرحله |
| خطاپذیری | فقط true/false | پیام خطای دقیق از سرور |
| کاربرد پیشنهادی | CLI/اسکریپت ساده | Production و صف‌بندی |

مقایسه با جایگزین: PHPMailer/Symfony Mailer غنی‌ترند (TLS، پیوست و...) اما وابستگی خارجی‌اند و رد می‌شوند (ADR-0001)؛ TLS و پیوست در همین ساختار با چند ده خط قابل افزودن است.

## 5. طراحی (Design)
```
Mailer
 ├─ send(to, subject, html, opts) → assertNoHeaderInjection(to, subject) → sanitize(from/reply-to)
 │    → boundary = random_bytes(16) → multipart/alternative [text(base64) + html(base64)] → mail(...)
 ├─ smtpSend(cfg, to, subject, html) → همان اعتبارسنجی → EHLO → AUTH → MAIL/RCPT/DATA/QUIT
 └─ helpers: expect(code)، command(line)، buildMessage، sanitize، htmlToText
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Mail;

use InvalidArgumentException, RuntimeException;

final class Mailer
{
    /** ارسال با mail()؛ هدرها اعتبارسنجی و بدنه multipart/alternative می‌شود */
    public function send(string $to, string $subject, string $htmlBody, array $opts = []): bool
    {
        self::assertNoHeaderInjection($to); self::assertNoHeaderInjection($subject);
        $from    = self::sanitize((string) ($opts['from'] ?? 'no-reply@localhost'));
        $replyTo = self::sanitize((string) ($opts['reply-to'] ?? $from));
        $boundary = '=_pure_' . bin2hex(random_bytes(16)); // boundary تصادفی
        $plain = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode(self::htmlToText($htmlBody)));
        $rich = "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody));
        $headers = 'From: ' . $from . "\r\nReply-To: " . $replyTo . "\r\nMIME-Version: 1.0\r\n"
            . 'Content-Type: multipart/alternative; boundary="' . $boundary . '"'
            . "\r\nX-Mailer: Pure-PHP-Mailer";
        $body = '--' . $boundary . "\r\n" . $plain . '--' . $boundary . "\r\n" . $rich . '--' . $boundary . "--\r\n";
        return mail($to, $subject, $body, $headers);
    }
    /** سخت‌گیری: مقدار هدر هرگز نباید CRLF داشته باشد (ضد Header Injection) */
    public static function assertNoHeaderInjection(string $v): void
    {
        if (preg_match('/[\r\n]/', $v) === 1) { throw new InvalidArgumentException('header injection detected'); }
    }
    /** ارسال با SMTP خام: EHLO، AUTH، MAIL، RCPT، DATA، QUIT */
    public function smtpSend(array $config, string $to, string $subject, string $html): bool
    {
        self::assertNoHeaderInjection($to); self::assertNoHeaderInjection($subject);
        $socket = stream_socket_client('tcp://' . (string) ($config['host'] ?? '') . ':' . (int) ($config['port'] ?? 25),
            $errno, $errstr, 10.0);
        if ($socket === false) { throw new RuntimeException('smtp connect failed: ' . $errstr); }
        $from = self::sanitize((string) ($config['from'] ?? ''));
        try {
            $this->expect($socket, [220]);
            $this->command($socket, 'EHLO localhost', [250]);
            $user = (string) ($config['username'] ?? '');
            if ($user !== '') { // احراز هویت اختیاری با AUTH LOGIN
                $this->command($socket, 'AUTH LOGIN', [334]);
                $this->command($socket, base64_encode($user), [334]);
                $this->command($socket, base64_encode((string) ($config['password'] ?? '')), [235]);
            }
            $this->command($socket, 'MAIL FROM:<' . $from . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . self::sanitize($to) . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);
            // DOT-stuffing: خط شروع‌شونده با نقطه باید .. شود
            $message = $this->buildMessage($from, $to, $subject, $html);
            $this->command($socket, (string) preg_replace('/^\./m', '..', $message) . "\r\n.", [250]);
            $this->command($socket, 'QUIT', [221]);
        } finally { fclose($socket); }
        return true;
    }
    /** ارسال یک خط و بررسی کد پاسخ */
    private function command($socket, string $line, array $expectedCodes): void
    { fwrite($socket, $line . "\r\n"); $this->expect($socket, $expectedCodes); }

    /** خواندن پاسخ (چندخطی) و بررسی کد عددی */    private function expect($socket, array $expectedCodes): void
    {
        $response = '';
        while (($line = fgets($socket, 512)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === '-') { continue; } // پاسخ چندخطی EHLO
            break;
        }
        $code = (int) substr(trim($response), 0, 3);
        if (!in_array($code, $expectedCodes, true)) { throw new RuntimeException('smtp unexpected response: ' . trim($response)); }
    }
    /** ساخت پیام کامل بخش DATA (Subject پاک‌سازی‌شده، بدنه base64) */
    private function buildMessage(string $from, string $to, string $subject, string $html): string
    {
        return 'From: ' . $from . "\r\n" . 'To: ' . self::sanitize($to) . "\r\n"
            . 'Subject: ' . self::sanitize($subject) . "\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html));
    }
    /** حذف CR/LF/NUL از مقدار هدر */
    private static function sanitize(string $v): string
    { return trim((string) preg_replace('/[\r\n\x00]+/', ' ', $v)); }
    /** ساخت متن ساده از HTML برای بخش متن پیام */    private static function htmlToText(string $html): string
    {
        return html_entity_decode(strip_tags((string) preg_replace('/<br\s*\/?>/i', "\n", $html)), ENT_QUOTES, 'UTF-8');
    }
}
```

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r '
require "scaffolds/mailer.php"; $m = new Pure\Mail\Mailer();
try { $m->send("user@example.com", "خوش آمدید", "<p>حساب شما ساخته شد.</p>", ["from" => "noreply@app.test"]); echo "OK\n"; }
catch (Throwable $e) { echo $e->getMessage(), "\n"; }
try { $m->send("victim@example.com", "سلام\r\nBcc: x@spam.test", "<p>t</p>"); } // تزریق هدر
catch (InvalidArgumentException) { echo "blocked\n"; }'
OK
blocked
```
مسیر SMTP: `$m->smtpSend(["host"=>"smtp.app.test","port"=>25,"from"=>"noreply@app.test"], ...)` → `true` یا `RuntimeException: smtp unexpected response: 550 ...`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox هیچ MTA و SMTP واقعی در دسترس نیست؛ TLS/STARTTLS و پیوست هم پیاده نشده‌اند (نقطه‌ی توسعه: `ssl://` و multipart/mixed).
- رمز SMTP هرگز در کد/لاگ نیست (از env — سند S-43) و ارسال به صف سپرده می‌شود (سند C-47)؛ `mail()` خطای دقیق نمی‌دهد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هر هدر ورودی با assertNoHeaderInjection بررسی و پیش از دستور SMTP پاک‌سازی می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.mail.php
- https://www.php.net/manual/en/function.stream-socket-client.php
- https://www.php.net/manual/en/function.strip-tags.php
