<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Auth;

use Beehexa\McpServer\Model\Auth\TokenOptions;
use Beehexa\McpServer\Model\Auth\TokenRequestReader;
use Beehexa\McpServer\Model\Config;
use Magento\Framework\App\RequestInterface;
use PHPUnit\Framework\TestCase;

class TokenRequestReaderTest extends TestCase
{
    /**
     * @dataProvider expiries
     */
    public function testExpiry(int $configuredDefault, string $param, ?int $expectedDays): void
    {
        $reader = $this->reader($configuredDefault);

        $this->assertSame($expectedDays, $reader->read($this->request(['name' => 'x', 'expires_days' => $param]))['expiresInDays']);
    }

    public static function expiries(): array
    {
        return [
            'blank → configured default' => [90, '', 90],
            'blank, default never' => [0, '', null],
            'explicit never' => [90, '0', null],
            'preset' => [90, '365', 365],
            'configured non-preset default is accepted' => [45, '45', 45],
            'arbitrary value refused → never' => [90, '7', null],
            'garbage → never' => [90, 'abc', null],
        ];
    }

    public function testChoicesIncludeConfiguredDefault(): void
    {
        $this->assertSame([30, 45, 90, 180, 365], $this->reader(45)->expiryChoices());
        $this->assertSame([30, 90, 180, 365], $this->reader(90)->expiryChoices());
        $this->assertSame([30, 90, 180, 365], $this->reader(0)->expiryChoices());
    }

    public function testIpAllowlistIsPassedThroughOptions(): void
    {
        $this->assertSame(['203.0.113.9'], $this->reader(90)->read($this->request(['name' => 'x', 'ip_allowlist' => '203.0.113.9']))['ipAllowlist']);
        $this->assertNull($this->reader(90)->read($this->request(['name' => 'x']))['ipAllowlist']);
    }

    private function reader(int $defaultDays): TokenRequestReader
    {
        $config = $this->createMock(Config::class);
        $config->method('getDefaultTokenExpiryDays')->willReturn($defaultDays);
        $options = $this->createMock(TokenOptions::class);
        $options->method('tools')->willReturn(null);
        $options->method('websites')->willReturn(null);
        $options->method('rateLimit')->willReturn(null);
        $options->method('ips')->willReturnCallback(static fn ($v) => $v === '' ? null : [$v]);

        return new TokenRequestReader($options, $config);
    }

    private function request(array $params): RequestInterface
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(static fn (string $key, $default = null) => $params[$key] ?? $default);

        return $request;
    }
}
