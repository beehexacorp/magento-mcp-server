<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool;

use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\GetSourcesAssignedToStockOrderedByPriorityInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Mcp\Server\Exception\ToolCallException;

/**
 * get_inventory: stock for one SKU.
 *
 * MSI enabled: salable qty per stock (each stock with the websites it serves) and
 * physical qty per source. MSI disabled or absent: legacy cataloginventory stock item.
 * MSI services are resolved lazily through the object manager so the class still
 * compiles and runs on stores where the Inventory modules are disabled/removed.
 */
class GetInventory implements ToolInterface
{
    private const MSI_MODULES = ['Magento_InventoryApi', 'Magento_InventorySalesApi'];
    private const MAX_SKU_LENGTH = 64;
    /** Product types whose stock lives on their children. */
    private const COMPOSITE_TYPES = ['configurable', 'bundle', 'grouped'];
    private const COMPOSITE_NOTE = 'This product type has no own quantity (composite product); query its child SKUs.';

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly ModuleManager $moduleManager,
        private readonly ObjectManagerInterface $objectManager,
        private readonly ScopeGuard $scopeGuard
    ) {
    }

    public function getName(): string
    {
        return 'get_inventory';
    }

    public function getTitle(): string
    {
        return 'Get inventory by SKU';
    }

    public function getDescription(): string
    {
        return 'Stock level of one product by exact SKU. With Multi-Source Inventory: salable quantity per stock '
            . '(and the websites each stock serves) plus physical quantity per source. Composite products '
            . '(configurable, bundle, grouped) have no own quantity; query their child SKUs.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_SKU_LENGTH, 'description' => 'Exact product SKU'],
                'website' => ['type' => 'string', 'description' => 'Website code to limit the answer to the stock serving it; omit for all stocks'],
            ],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws ToolCallException
     */
    public function execute(string $sku, ?string $website = null): array
    {
        $sku = trim($sku);
        if ($sku === '' || mb_strlen($sku) > self::MAX_SKU_LENGTH) {
            throw new ToolCallException('Provide a SKU of 1-' . self::MAX_SKU_LENGTH . ' characters.');
        }

        try {
            $product = $this->productRepository->get($sku);
        } catch (NoSuchEntityException) {
            throw new ToolCallException(sprintf('No product with SKU "%s".', $sku));
        }
        if (!$this->scopeGuard->isProductInScope($product)) {
            throw new ToolCallException(sprintf('No product with SKU "%s".', $sku));
        }

        $result = [
            'sku' => (string)$product->getSku(),
            'name' => (string)$product->getName(),
            'type' => (string)$product->getTypeId(),
        ];

        return $this->isMsiEnabled()
            ? $result + $this->msiStock((string)$product->getSku(), $website)
            : $result + $this->legacyStock((string)$product->getSku(), (string)$product->getTypeId());
    }

    private function isMsiEnabled(): bool
    {
        foreach (self::MSI_MODULES as $module) {
            if (!$this->moduleManager->isEnabled($module)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyStock(string $sku, string $typeId): array
    {
        $item = $this->stockRegistry->getStockItemBySku($sku);
        $composite = in_array($typeId, self::COMPOSITE_TYPES, true);

        $result = [
            'msi' => false,
            // A composite's own stock item qty is meaningless (usually 0); don't let it read as "sold out".
            'qty' => $composite ? null : (float)$item->getQty(),
            'is_in_stock' => (bool)$item->getIsInStock(),
            'manage_stock' => (bool)$item->getManageStock(),
        ];
        if ($composite) {
            $result['note'] = self::COMPOSITE_NOTE;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function msiStock(string $sku, ?string $websiteCode): array
    {
        $stocks = [];
        $stocksInScope = $this->stocksByWebsite($websiteCode);
        foreach ($stocksInScope as $stockId => $info) {
            $stocks[] = [
                'stock_id' => $stockId,
                'stock_name' => $info['name'],
                'websites' => $info['websites'],
                'salable_qty' => $this->salableQty($sku, $stockId),
                'is_salable' => $this->isSalable($sku, $stockId),
            ];
        }

        /** @var GetSourceItemsBySkuInterface $getSourceItems */
        $getSourceItems = $this->objectManager->get(GetSourceItemsBySkuInterface::class);
        $sourceItems = array_values($getSourceItems->execute($sku));
        if ($this->scopeGuard->isRestricted()) {
            // Only the sources feeding the token's stocks: other brands' warehouses stay hidden.
            $codes = $this->sourceCodesOfStocks(array_keys($stocksInScope));
            $sourceItems = array_values(array_filter(
                $sourceItems,
                static fn (SourceItemInterface $item): bool => isset($codes[(string)$item->getSourceCode()])
            ));
        }
        $sources = array_map(static fn (SourceItemInterface $item): array => [
            'source_code' => (string)$item->getSourceCode(),
            'quantity' => (float)$item->getQuantity(),
            'in_stock' => (int)$item->getStatus() === SourceItemInterface::STATUS_IN_STOCK,
        ], $sourceItems);

        $result = [
            'msi' => true,
            // One stock in scope: its salable qty. Several: no single number (sources may be shared), see stocks.
            'qty' => count($stocks) === 1 ? $stocks[0]['salable_qty'] : null,
            'is_in_stock' => in_array(true, array_column($stocks, 'is_salable'), true),
            'stocks' => $stocks,
            'sources' => $sources,
        ];

        if ($stocks !== [] && array_filter(array_column($stocks, 'salable_qty'), static fn ($q) => $q !== null) === []) {
            $result['note'] = self::COMPOSITE_NOTE;
        }

        return $result;
    }

    /**
     * @return array<int, array{name: string, websites: list<string>}> stock id => info
     */
    private function stocksByWebsite(?string $websiteCode): array
    {
        $codes = $this->scopeGuard->websiteCodes();
        if ($websiteCode !== null && $websiteCode !== '') {
            $this->scopeGuard->assertWebsiteCode($websiteCode);
            $codes = [$websiteCode];
        }

        /** @var StockResolverInterface $resolver */
        $resolver = $this->objectManager->get(StockResolverInterface::class);
        $stocks = [];
        foreach ($codes as $code) {
            try {
                $stock = $resolver->execute(SalesChannelInterface::TYPE_WEBSITE, $code);
            } catch (NoSuchEntityException) {
                continue; // website not assigned to any stock
            }
            $id = (int)$stock->getStockId();
            $stocks[$id]['name'] = (string)$stock->getName();
            $stocks[$id]['websites'][] = $code;
        }
        ksort($stocks);

        return $stocks;
    }

    /**
     * @param list<int> $stockIds
     * @return array<string, true> source code set
     */
    private function sourceCodesOfStocks(array $stockIds): array
    {
        /** @var GetSourcesAssignedToStockOrderedByPriorityInterface $getSources */
        $getSources = $this->objectManager->get(GetSourcesAssignedToStockOrderedByPriorityInterface::class);
        $codes = [];
        foreach ($stockIds as $stockId) {
            foreach ($getSources->execute($stockId) as $source) {
                $codes[(string)$source->getSourceCode()] = true;
            }
        }

        return $codes;
    }

    private function salableQty(string $sku, int $stockId): ?float
    {
        try {
            /** @var GetProductSalableQtyInterface $getQty */
            $getQty = $this->objectManager->get(GetProductSalableQtyInterface::class);

            return (float)$getQty->execute($sku, $stockId);
        } catch (LocalizedException) {
            // Composite types and products without source items have no salable qty.
            return null;
        }
    }

    private function isSalable(string $sku, int $stockId): bool
    {
        /** @var IsProductSalableInterface $isSalable */
        $isSalable = $this->objectManager->get(IsProductSalableInterface::class);

        return $isSalable->execute($sku, $stockId);
    }
}
