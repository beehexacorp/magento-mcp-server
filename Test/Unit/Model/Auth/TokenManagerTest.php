<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Auth;

use Beehexa\McpServer\Model\Auth\TokenManager;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use PHPUnit\Framework\TestCase;

class TokenManagerTest extends TestCase
{
    /** @var array<string, string> in-memory core_config_data (default scope) */
    private array $config = [];

    private TokenManager $manager;

    protected function setUp(): void
    {
        $this->config = [];

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(fn (string $path) => $this->config[$path] ?? null);

        $writer = $this->createMock(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function (string $path, $value): void {
            $this->config[$path] = (string)$value;
        });

        $this->manager = new TokenManager($scopeConfig, $writer, $this->createMock(TypeListInterface::class));
    }

    public function testNoTokenUntilGenerated(): void
    {
        $this->assertFalse($this->manager->hasToken());
        $this->assertFalse($this->manager->verify('anything'));
        $this->assertFalse($this->manager->verify(''));
    }

    public function testGenerateReturnsRawTokenThatVerifies(): void
    {
        $raw = $this->manager->generate();

        $this->assertStringStartsWith(TokenManager::TOKEN_PREFIX, $raw);
        $this->assertGreaterThanOrEqual(64, strlen($raw), 'token must carry >= 256 bits of entropy');
        $this->assertTrue($this->manager->hasToken());
        $this->assertTrue($this->manager->verify($raw));
        $this->assertFalse($this->manager->verify('wrong'));
        $this->assertFalse($this->manager->verify($raw . 'x'));
        $this->assertFalse($this->manager->verify(''));
    }

    public function testStoresOnlyAHashNeverTheRawToken(): void
    {
        $raw = $this->manager->generate();
        $stored = $this->config[TokenManager::XML_PATH_TOKEN_HASH] ?? '';

        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString($raw, $stored);
        $this->assertStringNotContainsString(substr($raw, strlen(TokenManager::TOKEN_PREFIX)), $stored);
    }

    public function testRegenerateInvalidatesPreviousToken(): void
    {
        $first = $this->manager->generate();
        $second = $this->manager->generate();

        $this->assertNotSame($first, $second);
        $this->assertFalse($this->manager->verify($first));
        $this->assertTrue($this->manager->verify($second));
    }
}
