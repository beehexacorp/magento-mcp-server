<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Observer;

use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Beehexa\McpServer\Observer\RevokeGrantsOnAccountChange;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RevokeGrantsOnAccountChangeTest extends TestCase
{
    /**
     * @dataProvider cases
     */
    public function testReason(array $orig, array $data, string $event, ?string $expected): void
    {
        $this->assertSame($expected, RevokeGrantsOnAccountChange::reason($this->user($orig, $data), $event));
    }

    public static function cases(): array
    {
        $same = ['password' => 'hash1', 'is_active' => 1];

        return [
            'nothing changed' => [$same, $same, 'admin_user_save_after', null],
            'password changed' => [$same, ['password' => 'hash2', 'is_active' => 1], 'admin_user_save_after', 'password changed'],
            'deactivated' => [$same, ['password' => 'hash1', 'is_active' => 0], 'admin_user_save_after', 'account deactivated'],
            'deactivated and new password' => [$same, ['password' => 'hash2', 'is_active' => 0], 'admin_user_save_after', 'account deactivated'],
            'reactivated' => [['password' => 'hash1', 'is_active' => 0], $same, 'admin_user_save_after', null],
            'new user (no original)' => [[], ['password' => 'hash1', 'is_active' => 1], 'admin_user_save_after', null],
            'deleted' => [$same, $same, 'admin_user_delete_after', 'account deleted'],
            'empty new password ignored' => [$same, ['password' => '', 'is_active' => 1], 'admin_user_save_after', null],
        ];
    }

    public function testRevokesAllGrantsOfTheUser(): void
    {
        $grants = $this->createMock(GrantRepository::class);
        $grants->expects($this->once())->method('revokeAllForUser')->with(7)->willReturn(2);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info');

        $user = $this->user(['password' => 'a', 'is_active' => 1], ['password' => 'b', 'is_active' => 1]);
        (new RevokeGrantsOnAccountChange($grants, $logger))->execute($this->observer($user, 'admin_user_save_after'));
    }

    public function testNothingOnUnrelatedSave(): void
    {
        $grants = $this->createMock(GrantRepository::class);
        $grants->expects($this->never())->method('revokeAllForUser');
        $user = $this->user(['password' => 'a', 'is_active' => 1], ['password' => 'a', 'is_active' => 1, 'firstname' => 'X']);
        (new RevokeGrantsOnAccountChange($grants, $this->createMock(LoggerInterface::class)))->execute($this->observer($user, 'admin_user_save_after'));
    }

    public function testRepositoryFailureIsLoggedNotThrown(): void
    {
        $grants = $this->createMock(GrantRepository::class);
        $grants->method('revokeAllForUser')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $user = $this->user(['password' => 'a', 'is_active' => 1], ['password' => 'a', 'is_active' => 1]);
        (new RevokeGrantsOnAccountChange($grants, $logger))->execute($this->observer($user, 'admin_user_delete_after'));
    }

    private function user(array $orig, array $data): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getUserName')->willReturn('jane');
        $user->method('getOrigData')->willReturnCallback(static fn (?string $key = null) => $key === null ? $orig : ($orig[$key] ?? null));
        $user->method('getData')->willReturnCallback(static fn (?string $key = null) => $key === null ? $data : ($data[$key] ?? null));
        $user->method('getIsActive')->willReturn($data['is_active'] ?? null);

        return $user;
    }

    private function observer(User $user, string $eventName): Observer
    {
        $event = new Event(['object' => $user]);
        $event->setName($eventName);

        return new Observer(['event' => $event]);
    }
}
