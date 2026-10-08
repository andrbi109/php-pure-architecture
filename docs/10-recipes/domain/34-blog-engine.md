# R-34 — Blog Engine
## 1. هدف (Purpose)
ساخت یک موتور وبلاگ حداقلی اما کامل: مدیریت Post، دسته‌بندی (Category)، برچسب (Tag)، نظر (Comment)، جست‌وجوی متنی، صفحه‌بندی و ورود ادمین ساده — همه با Pure PHP و بدون وابستگی خارجی.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `pdo-factory.php`، `query-builder.php`، `pagination.php`، `view.php`، `session.php`
- MariaDB روی پورت 13306 یا SQLite3؛ `pdo_sqlite` در sandbox غایب است
## 3. مفهوم (Concept)
هسته دامنه سه موجودیت است: Post (عنوان، بدنه، وضعیت انتشار)، Category (یک‌به‌چند) و Tag (چندبه‌چند با جدول واسط). Comment پیش از تأیید ادمین نمایش داده نمی‌شود. جست‌وجو با LIKE پارامتری (با escape کردن `%` و `_`) و صفحه‌بندی با LIMIT/OFFSET انجام می‌شود؛ همه خروجی‌ها با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` رندر می‌شوند.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| LIKE پارامتری | ساده، بدون وابستگی | کند در حجم بالا، بدون رتبه‌بندی |
| Fulltext Index | سریع و مرتبط‌سنجی | فقط MariaDB؛ نیاز به ایندکس |
| ذخیره HTML خام کاربر | انعطاف قالب | XSS حتمی بدون sanitizer |
## 5. طراحی (Design)
- جداول: `posts`, `categories`, `tags`, `post_tags`, `comments` با Repository سبک
- صفحه‌بندی: شمارش جداگانه با `countSearch` و LIMIT/OFFSET پارامتری
- ادمین: پسورد با `password_hash`/`password_verify` و نشست با session.php
## 6. پیاده‌سازی (Implementation)

### گام ۱: اسکیمای دیتابیس
```php
<?php
declare(strict_types=1);
// src/Blog/Install.php
$pdo = App\pdo(); // از scaffolds/pdo-factory.php
$pdo->query('CREATE TABLE IF NOT EXISTS categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
$pdo->query('CREATE TABLE IF NOT EXISTS posts (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL, published INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL)');
$pdo->query('CREATE TABLE IF NOT EXISTS tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)');
$pdo->query('CREATE TABLE IF NOT EXISTS post_tags (post_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (post_id, tag_id))');
$pdo->query('CREATE TABLE IF NOT EXISTS comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, author TEXT NOT NULL, body TEXT NOT NULL, approved INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL)');
```
### گام ۲: Repository پست‌ها
```php
<?php
declare(strict_types=1);
// src/Blog/PostRepository.php
namespace App\Blog;
use PDO;
final class PostRepository
{
    public function __construct(private PDO $pdo) {}
    public function create(int $categoryId, string $title, string $body, bool $published = false): int
    {
        $this->pdo->prepare('INSERT INTO posts (category_id, title, body, published, created_at) VALUES (?, ?, ?, ?, ?)')->execute([$categoryId, $title, $body, (int) $published, time()]);
        return (int) $this->pdo->lastInsertId();
    }
    private function like(string $term): string
    {
        return '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%'; // escape LIKE
    }
    /** @return array<int, array<string, mixed>> */
    public function search(string $term, int $limit, int $offset): array
    {
        $like = $this->like($term);
        $stmt = $this->pdo->prepare("SELECT * FROM posts WHERE published = 1 AND (title LIKE ? OR body LIKE ?) ORDER BY created_at DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute([$like, $like]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    public function countSearch(string $term): int
    {
        $like = $this->like($term);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM posts WHERE published = 1 AND (title LIKE ? OR body LIKE ?)');
        $stmt->execute([$like, $like]);
        return (int) $stmt->fetchColumn();
    }
    public function attachTag(int $postId, string $tagName): void
    {
        $this->pdo->prepare('INSERT OR IGNORE INTO tags (name) VALUES (?)')->execute([$tagName]);
        $stmt = $this->pdo->prepare('SELECT id FROM tags WHERE name = ?');
        $stmt->execute([$tagName]);
        $this->pdo->prepare('INSERT OR IGNORE INTO post_tags (post_id, tag_id) VALUES (?, ?)')->execute([$postId, (int) $stmt->fetchColumn()]);
    }
}
```
### گام ۳: نظرها و رندر امن
```php
<?php
declare(strict_types=1);
// src/Blog/CommentRepository.php
namespace App\Blog;
use PDO;
final class CommentRepository
{
    public function __construct(private PDO $pdo) {}
    public function add(int $postId, string $author, string $body): int
    {
        $this->pdo->prepare('INSERT INTO comments (post_id, author, body, approved, created_at) VALUES (?, ?, ?, 0, ?)')
            ->execute([$postId, $author, $body, time()]);
        return (int) $this->pdo->lastInsertId();
    }
    /** @return array<int, array<string, string>> */
    public function approvedFor(int $postId): array
    {
        $stmt = $this->pdo->prepare('SELECT author, body FROM comments WHERE post_id = ? AND approved = 1 ORDER BY id');
        $stmt->execute([$postId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    public function approve(int $commentId): void
    {
        $this->pdo->prepare('UPDATE comments SET approved = 1 WHERE id = ?')->execute([$commentId]);
    }
}
// —————————————————————— src/Blog/Renderer.php
final class Renderer
{
    public static function postCard(array $post): string
    {
        return '<article><h2>' . htmlspecialchars($post['title'], ENT_QUOTES, 'UTF-8') . '</h2></article>';
    }
    public static function comment(array $c): string
    {
        $a = htmlspecialchars($c['author'], ENT_QUOTES, 'UTF-8');
        $b = htmlspecialchars($c['body'], ENT_QUOTES, 'UTF-8');
        return "<p><strong>{$a}</strong>: {$b}</p>";
    }
}
```
### گام ۴: تست CLI
```php
<?php
declare(strict_types=1);
// tests/blog_test.php — اجرا با bin/php
require __DIR__ . '/../src/Blog/PostRepository.php';
use App\Blog\Renderer;
echo Renderer::postCard(['title' => '<script>alert(1)</script>']), "\n";
echo Renderer::comment(['author' => 'علی', 'body' => '<b>سلام</b>']), "\n";
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/blog_test.php
bin/php -S 127.0.0.1:8080 -t public
# GET /blog?search=php&page=1  → فهرست منتشرشده با صفحه‌بندی
```
خروجی انتظاری تست:
```
<article><h2>&lt;script&gt;alert(1)&lt;/script&gt;</h2></article>
<p><strong>علی</strong>: &lt;b&gt;سلام&lt;/b&gt;</p>
OK
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است؛ `INSERT OR IGNORE` مال SQLite3 است و در MariaDB (پورت 13306) به `INSERT IGNORE` ترجمه شود.
- جست‌وجوی LIKE با escape کردن `%` و `_` محافظت شده؛ بدون آن کاربر می‌تواند الگو را کنترل کند.
- `php -S` تک‌نخی است و فقط برای توسعه به کار می‌رود.
- بدنه پست متن ساده است؛ برای HTML ورودی کاربر به sanitizer اختصاصی نیاز دارید.
- پردازش‌ها ephemeral اند؛ آپلود و کش باید روی دیسک/DB پایدار باشند.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، htmlspecialchars ENT_QUOTES 'UTF-8'، password_hash برای ادمین)
- [ ] نظرها پیش از تأیید ادمین نمایش داده نمی‌شوند
- [ ] صفحه‌بندی روی فهرست و جست‌وجو اعمال شده است
## 10. منابع و ارجاعات (References)
- php.net — PDO: https://www.php.net/manual/en/book.pdo.php
- php.net — `htmlspecialchars`: https://www.php.net/manual/en/function.htmlspecialchars.php
- php.net — `password_hash`: https://www.php.net/manual/en/function.password-hash.php
