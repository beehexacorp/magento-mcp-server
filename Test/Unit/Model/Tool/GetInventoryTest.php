<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool;

use Beehexa\McpServer\Model\Tool\GetInventory;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\StockRepositoryInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\MockObject\MockObject;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Beehexa\McpServer\Test\Unit\Helper\TestContext;
use PHPUnit\Framework\TestCase;

class GetInventoryTest extends TestCase
{
    private ProductRepositoryInterface&MockObject $products;
    private StockRegistryInterface&MockObject $stockRegistry;
    private ModuleManager&MockObject $modules;
    private ObjectManagerInterface&MockObject $objectManager;
    private StoreManagerInterface&MockObject $storeManager;

    protected function setUp(): void
    {
        $this->products = $this->createMock(ProductRepositoryInterface::class);
        $this->stockRegistry = $this->createMock(StockRegistryInterface::class);
        $this->modules = $this->createMock(ModuleManager::class);
        $this->objectManager = $this->createMock(ObjectManagerInterface::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);

        $this->products->method('get')->willReturnCallback(function (string $sku) {
            if ($sku !== 'SKU-1' && $sku !== 'CONF-1') {
                throw new NoSuchEntityException(__('not found'));
            }
            $product = $this->createMock(ProductInterface::class);
            $product->method('getSku')->willReturn($sku);
            $product->method('getName')->willReturn($sku === 'SKU-1' ? 'Simple One' : 'Configurable One');
            $product->method('getTypeId')->willReturn($sku === 'SKU-1' ? 'simple' : 'configurable');
            return $product;
        });

        $item = $this->createMock(StockItemInterface::class);
        $item->method('getQty')->willReturn(42.0);
        $item->method('getIsInStock')->willReturn(true);
        $item->method('getManageStock')->willReturn(true);
        $this->stockRegistry->method('getStockItemBySku')->willReturn($item);
    }

    private function tool(): GetInventory
    {
        return new GetInventory(
            $this->products,
            $this->stockRegistry,
            $this->modules,
            $this->objectManager,
            new ScopeGuard(TestContext::unrestricted(), $this->storeManager)
        );
    }

    public function testDefinitionIsReadOnlyAndRequiresSku(): void
    {
        $tool = $this->tool();
        $this->assertSame('get_inventory', $tool->getName());
        $this->assertSame(['sku'], $tool->getInputSchema()['required']);
    }

    public function testUnknownSkuIsACleanToolError(): void
    {
        $this->modules->method('isEnabled')->willReturn(false);
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No product with SKU "NOPE"');
        $this->tool()->execute('NOPE');
    }

    public function testBlankSkuIsACleanToolError(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tool()->execute('   ');
    }

    public function testMsiDisabledFallsBackToStockRegistry(): void
    {
        $this->modules->method('isEnabled')->willReturn(false);
        $this->objectManager->expects($this->never())->method('get');

        $result = $this->tool()->execute('SKU-1');

        $this->assertSame('SKU-1', $result['sku']);
        $this->assertFalse($result['msi']);
        $this->assertSame(42.0, $result['qty']);
        $this->assertTrue($result['is_in_stock']);
        $this->assertArrayNotHasKey('stocks', $result);
    }

    public function testMsiDisabledCompositeHasNullQtyAndNote(): void
    {
        $this->modules->method('isEnabled')->willReturn(false);

        $result = $this->tool()->execute('CONF-1');

        $this->assertNull($result['qty']);
        $this->assertStringContainsString('child', $result['note']);
    }

    public function testMsiEnabledReportsSalableQtyPerStockAndSources(): void
    {
        $this->modules->method('isEnabled')->willReturn(true);
        $this->mockMsi(salableQty: 37.0, salable: true);

        $result = $this->tool()->execute('SKU-1');

        $this->assertTrue($result['msi']);
        $this->assertSame(37.0, $result['qty'], 'single stock: qty is its salable qty');
        $this->assertTrue($result['is_in_stock']);
        $this->assertSame([['stock_id' => 1, 'stock_name' => 'Default Stock', 'websites' => ['base'], 'salable_qty' => 37.0, 'is_salable' => true]], $result['stocks']);
        $this->assertSame([['source_code' => 'default', 'quantity' => 40.0, 'in_stock' => true]], $result['sources']);
    }

    public function testCompositeProductHasNoOwnQty(): void
    {
        $this->modules->method('isEnabled')->willReturn(true);
        $this->mockMsi(salableQty: null, salable: true);

        $result = $this->tool()->execute('CONF-1');

        $this->assertNull($result['qty']);
        $this->assertNull($result['stocks'][0]['salable_qty']);
        $this->assertStringContainsString('child', $result['note']);
    }

    private function mockMsi(?float $salableQty, bool $salable): void
    {
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getCode')->willReturn('base');
        $this->storeManager->method('getWebsites')->willReturn([$website]);

        $stock = $this->createMock(StockInterface::class);
        $stock->method('getStockId')->willReturn(1);
        $stock->method('getName')->willReturn('Default Stock');
        $resolver = $this->createMock(StockResolverInterface::class);
        $resolver->method('execute')->willReturn($stock);

        $qty = $this->createMock(GetProductSalableQtyInterface::class);
        if ($salableQty === null) {
            $qty->method('execute')->willThrowException(new InputException(__('no source items')));
        } else {
            $qty->method('execute')->willReturn($salableQty);
        }
        $isSalable = $this->createMock(IsProductSalableInterface::class);
        $isSalable->method('execute')->willReturn($salable);

        $sourceItem = $this->createMock(SourceItemInterface::class);
        $sourceItem->method('getSourceCode')->willReturn('default');
        $sourceItem->method('getQuantity')->willReturn(40.0);
        $sourceItem->method('getStatus')->willReturn(SourceItemInterface::STATUS_IN_STOCK);
        $sources = $this->createMock(GetSourceItemsBySkuInterface::class);
        $sources->method('execute')->willReturn($salableQty === null ? [] : [$sourceItem]);

        $this->objectManager->method('get')->willReturnMap([
            [StockResolverInterface::class, $resolver],
            [GetProductSalableQtyInterface::class, $qty],
            [IsProductSalableInterface::class, $isSalable],
            [GetSourceItemsBySkuInterface::class, $sources],
            [StockRepositoryInterface::class, $this->createMock(StockRepositoryInterface::class)],
        ]);
    }
}
