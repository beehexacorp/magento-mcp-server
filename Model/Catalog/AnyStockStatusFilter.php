<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Catalog;

use Magento\Framework\Api\Filter;
use Magento\Framework\Api\SearchCriteria\CollectionProcessor\FilterProcessor\CustomFilterInterface;
use Magento\Framework\Data\Collection\AbstractDb;

/**
 * Search-criteria filter `beehexa_mcp_any_stock` for ProductRepository::getList(): keeps out-of-stock
 * products in the result.
 *
 * On the storefront, CatalogInventory's AddStockStatusToCollection plugin hides out-of-stock products
 * whenever "Display Out of Stock Products" is No. The MCP endpoint is a storefront route, but
 * find_product is a merchant lookup: an out-of-stock product must still be found. The stock helper
 * skips its filter for collections flagged `has_stock_status_filter`.
 */
class AnyStockStatusFilter implements CustomFilterInterface
{
    public const FIELD = 'beehexa_mcp_any_stock';
    private const STOCK_FILTER_FLAG = 'has_stock_status_filter';

    public function apply(Filter $filter, AbstractDb $collection): bool
    {
        $collection->setFlag(self::STOCK_FILTER_FLAG, true);

        return true;
    }
}
