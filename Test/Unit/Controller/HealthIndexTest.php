<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Controller;

use Beehexa\McpServer\Controller\Health\Index;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Http\RequestHost;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use PHPUnit\Framework\TestCase;

class HealthIndexTest extends TestCase
{
    public function testReportsIssuerAndConnectors(): void
    {
        $data = null;
        $controller = $this->controller(true, true, 'Shop.Example', 'https', $data);

        $result = $controller->execute();

        $this->assertInstanceOf(Json::class, $result);
        $this->assertSame('ok', $data['status']);
        $this->assertSame('https://shop.example', $data['issuer']);
        $this->assertTrue($data['connectors']);
        $this->assertSame('/beehexa-mcp', $data['endpoint']);
    }

    public function testHttpIssuerIsReportedAsIs(): void
    {
        $data = null;
        $this->controller(true, false, 'shop.example', 'http', $data)->execute();

        $this->assertSame('http://shop.example', $data['issuer']);
        $this->assertFalse($data['connectors']);
    }

    public function testDisabledEndpointIs404(): void
    {
        $data = null;
        $this->assertInstanceOf(Raw::class, $this->controller(false, true, 'shop.example', 'https', $data)->execute());
        $this->assertNull($data);
    }

    public function testUnknownHostIs404(): void
    {
        $data = null;
        $this->assertInstanceOf(Raw::class, $this->controller(true, true, null, 'https', $data)->execute());
    }

    private function controller(bool $enabled, bool $oauth, ?string $host, string $scheme, ?array &$data): Index
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn($enabled);
        $config->method('isOAuthEnabled')->willReturn($oauth);
        $requestHost = $this->createMock(RequestHost::class);
        $requestHost->method('storeHost')->willReturn($host);
        $requestHost->method('scheme')->willReturn($scheme);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function (array $payload) use ($json, &$data) {
            $data = $payload;

            return $json;
        });
        $json->method('setHeader')->willReturnSelf();
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);
        $raw = $this->createMock(Raw::class);
        $raw->method('setHttpResponseCode')->willReturnSelf();
        $raw->method('setContents')->willReturnSelf();
        $raw->method('setHeader')->willReturnSelf();
        $rawFactory = $this->createMock(RawFactory::class);
        $rawFactory->method('create')->willReturn($raw);

        return new Index($this->createMock(HttpRequest::class), $jsonFactory, $rawFactory, $config, $requestHost);
    }
}
