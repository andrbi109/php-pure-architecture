<?php

declare(strict_types=1);

/**
 * tests/Unit/UserRepositoryTest.php — Integration Test با SQLite in-memory (سند T-10)
 * اگر pdo_sqlite در بیلد استاتیک غایب بود، تست با SkipTestException و پیام شفاف
 * skip می‌شود (سند C-12). رفع F19: skip حالا وضعیت مجزای SKIP دارد، دیگر PASS نیست.
 */
use App\Models\User;
use App\Models\UserStatus;
use App\Repositories\UserRepository;
use Pure\Testing\SkipTestException;
use Pure\Testing\TestCase;

final class UserRepositoryTest extends TestCase
{
    private ?UserRepository $repo = null;

    public function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new SkipTestException('pdo_sqlite در بیلد استاتیک غایب است — سند C-12');
        }
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->repo = new UserRepository($pdo);
        $this->repo->createTable();
    }

    public function testInsertAndFindRoundtripWithEnumCasting(): void
    {
        $id = $this->repo->save(new User(name: 'Ali', email: 'ali@example.com', status: UserStatus::Active));
        $this->assertTrue($id > 0, 'insert should return id');
        $found = $this->repo->find($id);
        $this->assertInstanceOf(User::class, $found);
        $this->assertSame('Ali', $found->name);
        $this->assertSame(UserStatus::Active, $found->status, 'Enum باید از رشته cast شود');
    }

    public function testFindActiveOnlyReturnsActive(): void
    {
        $this->repo->save(new User(name: 'A', email: 'a@x.com', status: UserStatus::Active));
        $this->repo->save(new User(name: 'B', email: 'b@x.com', status: UserStatus::Pending));
        $this->assertCount(1, $this->repo->findActive());
    }

    public function testFindMissingReturnsNull(): void
    {
        $this->assertNull($this->repo->find(999));
    }
}
