<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Mcp;

use Beehexa\McpServer\Model\Mcp\AllowedHostsProvider;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class AllowedHostsProviderTest extends TestCase
{
    private AllowedHostsProvider $provider;

    protected function setUp(): void
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->with(true)->willReturn([
            $this->store('http://admin.internal/', 'https://admin.internal/'),
            $this->store('http://www.Shop-Example.com/', 'https://www.shop-example.com/'),
            $this->store('http://de.shop-example.com:8080/', 'https://de.shop-example.com/', 'https://cdn.shop-example.com/'),
        ]);
        $this->provider = new AllowedHostsProvider($storeManager);
    }

    public function testCollectsLowercaseHostsOfEveryStoreBaseUrl(): void
    {
        $hosts = $this->provider->hosts();
        sort($hosts);

        $this->assertSame(
            ['admin.internal', 'cdn.shop-example.com', 'de.shop-example.com', 'www.shop-example.com'],
            $hosts
        );
    }

    /**
     * @dataProvider hostHeaders
     */
    public function testIsAllowed(string $hostHeader, bool $expected): void
    {
        $this->assertSame($expected, $this->provider->isAllowed($hostHeader));
    }

    public static function hostHeaders(): array
    {
        return [
            'real store domain' => ['www.shop-example.com', true],
            'real domain, other case + port' => ['WWW.Shop-Example.com:443', true],
            'second store view' => ['de.shop-example.com:8080', true],
            'unknown host' => ['evil.example.com', false],
            'suffix trick' => ['www.shop-example.com.evil.com', false],
            'localhost not implied' => ['localhost', false],
            'empty' => ['', false],
        ];
    }

    private function store(string $unsecure, string $secure, ?string $web = null): StoreInterface
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturnCallback(
            static function (string $type, bool $isSecure) use ($unsecure, $secure, $web): string {
                if ($type === UrlInterface::URL_TYPE_WEB && $web !== null) {
                    return $web;
                }
                return $isSecure ? $secure : $unsecure;
            }
        );

        return $store;
    }
}
