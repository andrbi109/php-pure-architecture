# R-36 — Chat با Polling
## 1. هدف (Purpose)
پیاده‌سازی چت ساده با ذخیره پیام‌ها در دیتابیس، endpoint ارسال، و دو مکانیزم دریافت — Short Polling و Long Polling — با یادآوری صریح محدودیت تک‌نخی بودن `php -S`.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `pdo-factory.php`، `response.php`، `session.php`، `rate-limiter.php`
- MariaDB (پورت 13306) یا SQLite3؛ `pdo_sqlite` در sandbox غایب است
## 3. مفهوم (Concept)
Short Polling: کلاینت هر ۲ ثانیه `GET /chat/messages?since=<id>` می‌زند و پیام‌های جدید می‌گیرد؛ ساده اما پرترافیک. Long Polling: سرور تا ۲۵ ثانیه در حلقه sleep+کوئری منتظر می‌ماند؛ تعداد درخواست کم می‌شود اما هر درخواست یک worker را اشغال می‌کند — که در `php -S` تک‌نخی یعنی کل سرور. Cursor دریافت، بزرگ‌ترین id دیده‌شده است.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| Short Polling | ساده و stateless | تأخیر + بار شبکه |
| Long Polling | تأخیر کم با HTTP معمولی | اشغال worker و timeout |
| WebSocket | Real-time واقعی | در php -S تک‌نخی ممکن نیست |
## 5. طراحی (Design)
- جدول `chat_messages(id, room, sender, body, created_at)`؛ id افزایشی = cursor
- `GET /chat/messages?room=X&since=ID&long=1` با حلقه sleep(1) تا سقف ۲۵ ثانیه
- `POST /chat/send` با اعتبارسنجی طول پیام و Rate Limit؛ رندر کلاینت با `textContent`
## 6. پیاده‌سازی (Implementation)

### گام ۱: سرویس چت
```php
<?php
declare(strict_types=1);
// src/Chat/ChatService.php
namespace App\Chat;
use PDO;
final class ChatService
{
    public function __construct(private PDO $pdo) {}
    public static function install(PDO $pdo): void
    {
        $pdo->query('CREATE TABLE IF NOT EXISTS chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, room TEXT NOT NULL, sender TEXT NOT NULL, body TEXT NOT NULL, created_at INTEGER NOT NULL)');
    }
    public function send(string $room, string $sender, string $body): int
    {
        $body = trim($body);
        if ($room === '' || $sender === '' || $body === '' || mb_strlen($body) > 500) {
            throw new InvalidArgumentException('پیام نامعتبر');
        }
        $this->pdo->prepare('INSERT INTO chat_messages (room, sender, body, created_at) VALUES (?, ?, ?, ?)')->execute([$room, $sender, $body, time()]);
        return (int) $this->pdo->lastInsertId();
    }
    /** @return array<int, array<string, mixed>> */
    public function since(string $room, int $sinceId, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT id, sender, body, created_at FROM chat_messages WHERE room = ? AND id > ? ORDER BY id ASC LIMIT ?');
        $stmt->execute([$room, $sinceId, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
```
### گام ۲: Endpointهای دریافت و ارسال
```php
<?php
declare(strict_types=1);
// ===== public/chat/messages.php — GET ?room=X&since=ID[&long=1] =====
require __DIR__ . '/../../scaffolds/pdo-factory.php';
require __DIR__ . '/../../src/Chat/ChatService.php';
use App\Chat\ChatService;
header('Content-Type: application/json; charset=UTF-8');
$service = new ChatService(App\pdo());
$room = (string) ($_GET['room'] ?? 'default');
$since = (int) ($_GET['since'] ?? 0);
$deadline = time() + (isset($_GET['long']) ? 25 : 0);
do {
    $messages = $service->since($room, $since);
    if ($messages !== [] || !isset($_GET['long']) || time() >= $deadline) { break; }
    sleep(1); // هشدار: در php -S تک‌نخی این حلقه کل سرور را برای بقیه نگه می‌دارد
} while (true);
echo json_encode(['messages' => $messages, 'since' => $since], JSON_UNESCAPED_UNICODE);
// ===== public/chat/send.php — فایل جدا؛ POST بدنه JSON =====
require __DIR__ . '/../../scaffolds/pdo-factory.php';
ChatService::install(App\pdo());
$raw = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
try {
    $id = (new ChatService(App\pdo()))->send((string) ($raw['room'] ?? 'default'), (string) ($raw['sender'] ?? 'guest'), (string) ($raw['body'] ?? ''));
    echo json_encode(['id' => $id]);
} catch (InvalidArgumentException) {
    http_response_code(400); echo json_encode(['error' => 'پیام نامعتبر']);
}
```
### گام ۳: صفحه چت با Polling سمت کلاینت
```php
<?php
declare(strict_types=1);
// public/chat/index.php
$esc = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title><?= $esc('چت') ?></title>
<div id="log"></div><input id="msg"><button onclick="send()">ارسال</button>
<script>
let since = 0;
async function poll() {
  const j = await (await fetch('/chat/messages.php?room=lobby&since=' + since)).json();
  for (const m of j.messages) {
    const div = document.createElement('div');
    div.textContent = m.sender + ': ' + m.body; // امن؛ هرگز innerHTML
    document.getElementById('log').append(div);
    since = m.id;
  }
  setTimeout(poll, 2000);
}
poll();
async function send() {
  await fetch('/chat/send.php', {method: 'POST', headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({room: 'lobby', sender: 'guest', body: document.getElementById('msg').value})});
}
</script>
```
### گام ۴: تست CLI
```php
<?php
declare(strict_types=1);
// tests/chat_test.php — اجرا با bin/php
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../src/Chat/ChatService.php';
use App\Chat\ChatService;
$pdo = App\pdo();
ChatService::install($pdo);
$svc = new ChatService($pdo);
$id1 = $svc->send('lobby', 'علی', 'سلام');
$id2 = $svc->send('lobby', 'مریم', 'سلام علی');
assert($id2 > $id1);
$news = $svc->since('lobby', $id1);
assert(count($news) === 1 && $news[0]['sender'] === 'مریم');
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/chat_test.php
bin/php -S 127.0.0.1:8080 -t public
curl "http://127.0.0.1:8080/chat/messages.php?room=lobby&since=0"
```
خروجی انتظاری تست:
```
OK
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -S` تک‌نخی است: یک درخواست Long Polling کل سرور را تا ۲۵ ثانیه برای بقیه کاربران قفل می‌کند؛ در sandbox فقط Short Polling استفاده کنید.
- `pdo_sqlite` غایب است؛ با SQLite3 یا MariaDB (پورت 13306) اجرا کنید (DSN در pdo-factory).
- پردازش‌ها ephemeral اند؛ پیام‌ها فقط در DB معتبرند و در حافظه ماندگار نیستند.
- در JS همیشه `textContent` نه `innerHTML`؛ در PHP خروجی با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`.
- Long Polling واقعی به وب‌سرور چندنخی یا workerهای جدا نیاز دارد؛ این Recipe الگو را آموزش می‌دهد.
- Rate Limit ارسال با FileRateLimiter به send.php اضافه شود تا spam محدود شود.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، محدودیت طول پیام، htmlspecialchars ENT_QUOTES 'UTF-8')
- [ ] دریافت پیام‌ها مبتنی بر cursor (since id) است
- [ ] هر دو حالت long=0 و long=1 تست شده‌اند
## 10. منابع و ارجاعات (References)
- php.net — `sleep`: https://www.php.net/manual/en/function.sleep.php
- php.net — `json_encode`: https://www.php.net/manual/en/function.json-encode.php
- php.net — PDO: https://www.php.net/manual/en/book.pdo.php
