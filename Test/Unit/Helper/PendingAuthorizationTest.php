<?php

namespace Zoho\ZohoMail\Test\Unit\Helper;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Zoho\ZohoMail\Helper\PendingAuthorization;

class PendingAuthorizationTest extends TestCase
{
    private array $records = [];
    private string $sessionId = 'original-session';
    private int $userId = 12;
    private bool $lockAvailable = true;
    private PendingAuthorization $pending;

    protected function setUp(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturnCallback(fn () => $this->userId);
        $session = $this->getMockBuilder(Session::class)->disableOriginalConstructor()
            ->onlyMethods(['getSessionId', 'isLoggedIn'])->addMethods(['getUser'])->getMock();
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getSessionId')->willReturnCallback(fn () => $this->sessionId);
        $session->method('getUser')->willReturn($user);

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('save')->willReturnCallback(function ($data, $key) {
            $this->records[$key] = $data;
            return true;
        });
        $cache->method('load')->willReturnCallback(fn ($key) => $this->records[$key] ?? false);
        $cache->method('remove')->willReturnCallback(function ($key) {
            unset($this->records[$key]);
            return true;
        });
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnArgument(0);
        $encryptor->method('decrypt')->willReturnArgument(0);
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturnCallback(fn () => $this->lockAvailable);
        $this->pending = new PendingAuthorization($session, $cache, $encryptor, $lock);
    }

    public function testStateIsOpaqueAndSingleUse(): void
    {
        $context = ['storeId' => 3, 'clientSecret' => 'example-secret'];
        $state = $this->pending->create($context);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $state);
        $result = $this->pending->consume($state, '3');
        unset($result['expiresAt']);
        self::assertSame($context, $result);
        $this->assertRejected($state, '3');
    }

    public function testStateRequiresTheOriginalSessionUserAndStore(): void
    {
        $state = $this->pending->create(['storeId' => 3]);
        $this->assertRejected(null, '3');
        $this->assertRejected(str_repeat('a', 64), '3');
        $this->assertRejected($state, '4');
        $this->sessionId = 'different-session';
        $this->assertRejected($state, '3');
        $this->sessionId = 'original-session';
        $this->userId = 13;
        $this->assertRejected($state, '3');
        $this->userId = 12;
        self::assertSame(3, $this->pending->consume($state, '3')['storeId']);
    }

    public function testExpiredAndLockedStateAreRejected(): void
    {
        $state = $this->pending->create(['storeId' => 3]);
        $this->lockAvailable = false;
        $this->assertRejected($state, '3');
        $this->lockAvailable = true;
        $key = array_key_first($this->records);
        $this->records[$key] = json_encode(['storeId' => 3, 'expiresAt' => time() - 1]);
        $this->assertRejected($state, '3');
    }

    private function assertRejected($state, string $store): void
    {
        try {
            $this->pending->consume($state, $store);
            self::fail('Unexpectedly accepted OAuth state.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString('Invalid or expired', $exception->getMessage());
        }
    }
}