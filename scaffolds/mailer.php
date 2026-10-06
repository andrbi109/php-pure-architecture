<?php
declare(strict_types=1);

/**
 * ارسال ایمیل — با mail() و SMTP خام، با هدرهای امن ضد تزریق CRLF
 *   $m->send('user@example.com', 'سلام', '<p>متن</p>', ['from' => 'noreply@app.test']);
 *   $m->smtpSend(['host'=>'smtp.app.test','port'=>25,'from'=>'noreply@app.test'], $to, $subject, $html);
 * متن ساده‌ی خودکار از HTML ساخته می‌شود (multipart/alternative)؛ DATA با DOT-stuffing.
 */

namespace Pure\Mail;

use InvalidArgumentException;
use RuntimeException;
final class Mailer
{
    /** ارسال با mail()؛ هدرها پاک‌سازی و بدنه multipart می‌شود */
    public function send(string $to, string $subject, string $htmlBody, array $opts = []): bool
    {
        self::assertNoHeaderInjection($to);
        self::assertNoHeaderInjection($subject);
        $from = self::sanitize((string) ($opts['from'] ?? 'no-reply@localhost'));
        $replyTo = self::sanitize((string) ($opts['reply-to'] ?? $from));
        $boundary = '=_pure_' . bin2hex(random_bytes(16));
        $plain = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode(self::htmlToText($htmlBody)));
        $rich = "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody));
        $headers = implode("\r\n", [
            'From: ' . $from,
            'Reply-To: ' . $replyTo,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'X-Mailer: Pure-PHP-Mailer',
        ]);
        $body = '--' . $boundary . "\r\n" . $plain . '--' . $boundary . "\r\n" . $rich . '--' . $boundary . "--\r\n";
        return mail($to, $subject, $body, $headers);
    }

    /** سخت‌گیری: مقدار هدر هرگز نباید CRLF داشته باشد */
    public static function assertNoHeaderInjection(string $v): void
    {
        if (preg_match('/[\r\n]/', $v) === 1) {
            throw new InvalidArgumentException('header injection detected');
        }
    }

    /** ارسال با SMTP خام: EHLO، STARTTLS (اختیاری، پیش‌فرض با احرازکنندگی)، AUTH، MAIL، RCPT، DATA، QUIT */
    public function smtpSend(array $config, string $to, string $subject, string $html): bool
    {
        self::assertNoHeaderInjection($to);
        self::assertNoHeaderInjection($subject);
        $host = (string) ($config['host'] ?? '');
        $port = (int) ($config['port'] ?? 25);
        $from = self::sanitize((string) ($config['from'] ?? ''));
        $user = (string) ($config['username'] ?? '');
        // رفع F13: ارسال credential با AUTH LOGIN base64 روی کانال متن‌گونه ممنوع است؛
        // اگر username/password هست، STARTTLS پیش‌فرض الزامی است (خاموش‌کردن: 'starttls' => false با مسئولیت خودتان).
        $useTls = (bool) ($config['starttls'] ?? ($user !== ''));
        $socket = stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 10.0);
        if ($socket === false) {
            throw new RuntimeException('smtp connect failed: ' . $errstr);
        }
        try {
            $this->expect($socket, [220]);
            $this->command($socket, 'EHLO localhost', [250]);
            if ($useTls) {
                // STARTTLS فقط اگر سرور اعلام کرده باشد (پاسخ EHLO شامل STARTTLS)
                if (str_contains($this->command($socket, 'EHLO localhost', [250]), 'STARTTLS') === false) {
                    throw new RuntimeException('smtp STARTTLS not supported by server but credentials must be protected');
                }
                $this->command($socket, 'STARTTLS', [220]);
                if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new RuntimeException('smtp STARTTLS handshake failed');
                }
                $this->command($socket, 'EHLO localhost', [250]); // EHLO دوباره داخل کانال امن
            }
            if ($user !== '') {
                $this->command($socket, 'AUTH LOGIN', [334]);
                $this->command($socket, base64_encode($user), [334]);
                $this->command($socket, base64_encode((string) ($config['password'] ?? '')), [235]);
            }
            $this->command($socket, 'MAIL FROM:<' . $from . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . self::sanitize($to) . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);
            $message = $this->buildMessage($from, $to, $subject, $html);
            $message = preg_replace('/^\\./m', '..', $message) ?? $message; // DOT-stuffing
            $this->command($socket, $message . "\r\n.", [250]);
            $this->command($socket, 'QUIT', [221]);
        } finally {
            fclose($socket);
        }
        return true;
    }

    /** ارسال یک خط SMTP و بررسی کد پاسخ؛ متن کامل پاسخ برمی‌گردد (برای تشخیص STARTTLS در EHLO) */
    private function command($socket, string $line, array $expectedCodes): string
    {
        fwrite($socket, $line . "\r\n");
        return $this->expect($socket, $expectedCodes);
    }

    /** خواندن پاسخ (چندخطی)، بررسی کد عددی آن و برگرداندن متن کامل پاسخ */
    private function expect($socket, array $expectedCodes): string
    {
        $response = '';
        while (($line = fgets($socket, 512)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === '-') {
                continue; // ادامه‌ی پاسخ چندخطی (مثل EHLO)
            }
            break;
        }
        $code = (int) substr(trim($response), 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException('smtp unexpected response: ' . trim($response));
        }
        return $response;
    }

    /** ساخت پیام کامل برای بخش DATA */
    private function buildMessage(string $from, string $to, string $subject, string $html): string
    {
        return 'From: ' . $from . "\r\n"
            . 'To: ' . self::sanitize($to) . "\r\n"
            . 'Subject: ' . self::sanitize($subject) . "\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html));
    }

    /** حذف CR/LF/NUL از مقدار هدر */
    private static function sanitize(string $v): string
    {
        return trim((string) preg_replace('/[\r\n\x00]+/', ' ', $v));
    }

    /** ساخت متن ساده از HTML برای بخش متن پیام */
    private static function htmlToText(string $html): string
    {
        $text = preg_replace('/<br\\s*\\/?>/i', "\n", $html) ?? $html;
        return html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    }
}
