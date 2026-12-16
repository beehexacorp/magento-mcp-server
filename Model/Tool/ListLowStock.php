<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool;

use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventoryIndexer\Model\StockIndexTableNameResolverInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Mcp\Server\Exception\ToolCallException;

/**
 * list_low_stock: the products with the LOWEST stock across the catalog, ranked in the database.
 *
 * MSI: salable qty per stock = index quantity + reservations - min qty (0 when the index says not
 * salable), the same formula as Magento's GetProductSalableQty. SQL ranks every product of a
 * qty-managed type in one query per stock; the top candidates are then re-checked with
 * GetProductSalableQty so the numbers returned are exactly Magento's.
 * Without MSI: cataloginventory_stock_item.qty.
 *
 * Excluded: composite products (no own qty), products with Manage Stock = No (unlimited), disabled
 * products (default-scope status).
 */
class ListLowStock implements ToolInterface
{
    public const MAX_LIMIT = 100;
    private const DEFAULT_LIMIT = 10;
    /** Extra rows ranked by SQL then re-checked exactly, so per-stock config quirks can't hide a product. */
    private const CANDIDATE_FACTOR = 2;
    private const MIN_CANDIDATES = 20;
    private const MSI_MODULES = ['Magento_InventoryApi', 'Magento_InventorySalesApi', 'Magento_InventoryIndexer'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly EavConfig $eavConfig,
        private readonly MetadataPool $metadataPool,
        private readonly ModuleManager $moduleManager,
        private readonly ObjectManagerInterface $objectManager,
        private readonly ScopeGuard $scopeGuard
    ) {
    }

    public function getName(): string
    {
        return 'list_low_stock';
    }

    public function getTitle(): string
    {
        return 'List lowest-stock products';
    }

    public function getDescription(): string
    {
        return 'The products with the lowest stock across the whole catalog, lowest first (e.g. "10 items with the '
            . 'smallest salable qty", "what is about to run out"). With Multi-Source Inventory the measure is salable '
            . 'quantity (on hand minus open reservations minus the out-of-stock threshold) per stock; otherwise the '
            . 'stock item quantity. Optional: website code (one stock), max_qty (only items at or below it). '
            . 'Composite products, products with Manage Stock = No and disabled products are not ranked. '
            . 'At most ' . self::MAX_LIMIT . ' items.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT],
                'website' => ['type' => 'string', 'description' => 'Website code; omit for every stock in use'],
                'max_qty' => ['type' => 'number', 'description' => 'Only products whose quantity is at or below this'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws ToolCallException
     */
    public function execute(int $limit = self::DEFAULT_LIMIT, ?string $website = null, int|float|null $max_qty = null): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $maxQty = $max_qty === null ? null : (float)$max_qty;
        $msi = $this->isMsiEnabled();

        $items = $msi ? $this->rankMsi($limit, $website, $maxQty) : $this->rankLegacy($limit, $maxQty);

        return [
            'msi' => $msi,
            'measure' => $msi ? 'salable_qty' : 'qty',
            'limit' => $limit,
            'max_qty' => $maxQty,
            'count' => count($items),
            'items' => $items,
            'note' => 'Composite products, products with Manage Stock = No and disabled products are not ranked.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rankMsi(int $limit, ?string $websiteCode, ?float $maxQty): array
    {
        /** @var StockIndexTableNameResolverInterface $indexTables */
        $indexTables = $this->objectManager->get(StockIndexTableNameResolverInterface::class);
        /** @var GetProductSalableQtyInterface $salableQty */
        $salableQty = $this->objectManager->get(GetProductSalableQtyInterface::class);
        $conn = $this->resource->getConnection();
        $candidates = max(self::MIN_CANDIDATES, $limit * self::CANDIDATE_FACTOR);

        $rows = [];
        foreach ($this->stocks($websiteCode) as $stockId => $stock) {
            $reservations = $conn->select()
                ->from($this->resource->getTableName('inventory_reservation'), ['sku', 'reserved' => 'SUM(quantity)'])
                ->where('stock_id = ?', $stockId)
                ->group('sku');
            $reserved = 'COALESCE(r.reserved, 0)';
            $salableExpr = "CASE WHEN idx.is_salable = 0 THEN 0 ELSE idx.quantity + $reserved - {$this->minQtyExpr()} END";

            // A stock index lists every SKU with a source item in the stock, also products that are not
            // sold on any website the stock serves: rank only products assigned to those websites.
            $select = $this->baseSelect('idx', $indexTables->execute($stockId), 'sku', $stock['website_ids'])
                ->columns([
                    'quantity' => 'idx.quantity',
                    'is_salable' => 'idx.is_salable',
                    'reserved' => new Expression($reserved),
                    'rank_qty' => new Expression($salableExpr),
                ])
                ->joinLeft(['r' => $reservations], 'r.sku = idx.sku', [])
                ->order('rank_qty ASC')->order('e.sku ASC')
                ->limit($candidates);
            if ($maxQty !== null) {
                $select->where("($salableExpr) <= ?", $maxQty);
            }

            foreach ($conn->fetchAll($select) as $row) {
                try {
                    $exact = (float)$salableQty->execute((string)$row['sku'], $stockId);
                } catch (LocalizedException) {
                    continue;
                }
                if ($maxQty !== null && $exact > $maxQty) {
                    continue;
                }
                $rows[] = [
                    'sku' => (string)$row['sku'],
                    'name' => $row['name'],
                    'type' => (string)$row['type_id'],
                    'salable_qty' => $exact,
                    'quantity' => (float)$row['quantity'],
                    'reserved' => (float)$row['reserved'],
                    'is_salable' => (bool)$row['is_salable'],
                    'stock_id' => $stockId,
                    'stock_name' => $stock['name'],
                    'websites' => $stock['websites'],
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['salable_qty'], $a['sku'], $a['stock_id']] <=> [$b['salable_qty'], $b['sku'], $b['stock_id']]);

        return array_slice($rows, 0, $limit);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rankLegacy(int $limit, ?float $maxQty): array
    {
        $select = $this->baseSelect(
            'si_rank',
            $this->resource->getTableName('cataloginventory_stock_item'),
            null,
            $this->scopeGuard->isRestricted() ? $this->scopeGuard->websiteIds() : null
        )
            ->columns(['qty' => 'si.qty', 'is_in_stock' => 'si.is_in_stock'])
            ->order('si.qty ASC')->order('e.sku ASC')
            ->limit($limit);
        if ($maxQty !== null) {
            $select->where('si.qty <= ?', $maxQty);
        }

        return array_map(static fn (array $row): array => [
            'sku' => (string)$row['sku'],
            'name' => $row['name'],
            'type' => (string)$row['type_id'],
            'qty' => (float)$row['qty'],
            'is_in_stock' => (bool)$row['is_in_stock'],
        ], $this->resource->getConnection()->fetchAll($select));
    }

    /**
     * Products of qty-managed types, stock managed, enabled, with their default-scope name.
     *
     * @param string|null $joinSkuColumn column of $table holding the SKU, or null when $table is the
     *                                   legacy stock item table itself (joined by product id)
     * @param list<int>|null $websiteIds only products assigned to one of these websites; null = no filter
     */
    private function baseSelect(string $alias, string $table, ?string $joinSkuColumn, ?array $websiteIds): Select
    {
        $conn = $this->resource->getConnection();
        $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
        $productTable = $this->resource->getTableName('catalog_product_entity');
        $stockItemTable = $this->resource->getTableName('cataloginventory_stock_item');
        $statusId = (int)$this->eavConfig->getAttribute('catalog_product', 'status')->getId();
        $nameId = (int)$this->eavConfig->getAttribute('catalog_product', 'name')->getId();
        $intTable = $this->resource->getTableName('catalog_product_entity_int');
        $varcharTable = $this->resource->getTableName('catalog_product_entity_varchar');
        $qtyTypes = array_keys(array_filter($this->stockConfiguration->getIsQtyTypeIds()));
        $manageStock = (int)$this->stockConfiguration->getManageStock();

        if ($joinSkuColumn !== null) {
            $select = $conn->select()->from([$alias => $table], [])
                ->join(['e' => $productTable], "e.sku = $alias.$joinSkuColumn", ['sku', 'type_id'])
                ->join(['si' => $stockItemTable], 'si.product_id = e.entity_id AND si.website_id = 0', []);
        } else {
            $select = $conn->select()->from(['si' => $table], [])
                ->join(['e' => $productTable], 'e.entity_id = si.product_id', ['sku', 'type_id'])
                ->where('si.website_id = 0');
        }

        if ($websiteIds !== null) {
            $select->where('EXISTS ?', $conn->select()
                ->from(['pw' => $this->resource->getTableName('catalog_product_website')], [new Expression('1')])
                ->where('pw.product_id = e.entity_id')
                ->where('pw.website_id IN (?)', $websiteIds ?: [-1]));
        }

        return $select
            ->joinLeft(['st' => $intTable], "st.$linkField = e.$linkField AND st.attribute_id = $statusId AND st.store_id = 0", [])
            ->joinLeft(['nm' => $varcharTable], "nm.$linkField = e.$linkField AND nm.attribute_id = $nameId AND nm.store_id = 0", ['name' => 'nm.value'])
            ->where('e.type_id IN (?)', $qtyTypes ?: ['simple'])
            ->where("(CASE WHEN si.use_config_manage_stock = 1 THEN $manageStock ELSE si.manage_stock END) = 1")
            ->where('COALESCE(st.value, ?) = ' . Status::STATUS_ENABLED, Status::STATUS_ENABLED);
    }

    private function minQtyExpr(): string
    {
        $configMin = (float)$this->stockConfiguration->getMinQty();

        return "(CASE WHEN si.use_config_min_qty = 1 THEN $configMin ELSE si.min_qty END)";
    }

    /**
     * @return array<int, array{name: string, websites: list<string>, website_ids: list<int>}> stock id => info
     */
    private function stocks(?string $websiteCode): array
    {
        $idsByCode = [];
        foreach ($this->scopeGuard->websites() as $id => $website) {
            $idsByCode[(string)$website->getCode()] = $id;
        }
        $codes = array_keys($idsByCode);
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
                continue;
            }
            $id = (int)$stock->getStockId();
            $stocks[$id]['name'] = (string)$stock->getName();
            $stocks[$id]['websites'][] = $code;
            $stocks[$id]['website_ids'][] = $idsByCode[$code];
        }
        ksort($stocks);

        return $stocks;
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
}
