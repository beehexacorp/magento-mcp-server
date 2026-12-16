<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Setup\Patch\Data;

use Beehexa\McpServer\Setup\Patch\Data\MigrateSingleToken;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;

class MigrateSingleTokenTest extends TestCase
{
    private const HASH = 'sha256:0123abcd';

    /** @var list<array<string, mixed>> */
    private array $inserted = [];
    private int $deletes = 0;

    /**
     * @param list<mixed> $fetchOne answers to fetchOne(): config value, then "token exists?"
     */
    private function migrate(array $fetchOne, mixed $locked): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $conn = $this->createMock(AdapterInterface::class);
        $conn->method('select')->willReturn($select);
        $conn->method('fetchOne')->willReturnOnConsecutiveCalls(...$fetchOne);
        $conn->method('insert')->willReturnCallback(function (string $t, array $row) {
            $this->inserted[] = $row;
            return 1;
        });
        $conn->method('delete')->willReturnCallback(function () {
            $this->deletes++;
            return 1;
        });
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($conn);
        $setup->method('getTable')->willReturnArgument(0);
        $deployment = $this->createMock(DeploymentConfig::class);
        $deployment->method('get')->with('system/default/beehexa_mcp/auth/token_hash')->willReturn($locked);

        (new MigrateSingleToken($setup, $deployment))->apply();
    }

    public function testMigratesDatabaseValue(): void
    {
        $this->migrate([self::HASH, false], null);

        $this->assertSame(self::HASH, $this->inserted[0]['token_hash']);
        $this->assertSame(1, $this->inserted[0]['allow_pii']);
        $this->assertSame(1, $this->deletes);
    }

    public function testFallsBackToValueLockedInEnvPhp(): void
    {
        $this->migrate([false, false], self::HASH);

        $this->assertSame(MigrateSingleToken::MIGRATED_NAME, $this->inserted[0]['name']);
        $this->assertSame(self::HASH, $this->inserted[0]['token_hash']);
    }

    public function testIdempotentAndNoTokenIsNoop(): void
    {
        $this->migrate([self::HASH, '7'], null); // already migrated
        $this->migrate([false], null);            // never had a token
        $this->assertSame([], $this->inserted);
    }
}
