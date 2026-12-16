<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool;

use Beehexa\McpServer\Model\Tool\ListLowStock;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Beehexa\McpServer\Test\Unit\Helper\TestContext;
use PHPUnit\Framework\TestCase;

/**
 * The ranking SQL is covered end to end by dev/smoke/tools.py against dev/fixtures/stock.php;
 * these tests pin the contract around it.
 */
class ListLowStockTest extends TestCase
{
    private function tool(): ListLowStock
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->createMock(AdapterInterface::class));
        $modules = $this->createMock(ModuleManager::class);
        $modules->method('isEnabled')->willReturn(true);
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getCode')->willReturn('base');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn([$website]);
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->method('get')->willReturnCallback(fn (string $class) => $this->createMock($class));

        return new ListLowStock(
            $resource,
            $this->createMock(StockConfigurationInterface::class),
            $this->createMock(EavConfig::class),
            $this->createMock(MetadataPool::class),
            $modules,
            $om,
            new ScopeGuard(TestContext::unrestricted(), $stores)
        );
    }

    public function testDefinition(): void
    {
        $tool = $this->tool();
        $schema = $tool->getInputSchema();

        $this->assertSame('list_low_stock', $tool->getName());
        $this->assertSame(ListLowStock::MAX_LIMIT, $schema['properties']['limit']['maximum']);
        $this->assertSame(10, $schema['properties']['limit']['default']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertStringContainsString('lowest', $tool->getDescription());
    }

    public function testUnknownWebsiteIsToolErrorListingKnownCodes(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Known: base');
        $this->tool()->execute(10, 'nope');
    }
}
