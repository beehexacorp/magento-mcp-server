<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool;

use Beehexa\McpServer\Model\Catalog\AnyStockStatusFilter;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Mcp\Server\Exception\ToolCallException;

/**
 * find_product: look products up by SKU or name (catalog database, no search engine).
 */
class FindProduct implements ToolInterface
{
    public const MAX_PAGE_SIZE = 100;
    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_QUERY_LENGTH = 128;
    private const MODES = ['auto', 'sku', 'name'];

    private const VISIBILITY = [
        Visibility::VISIBILITY_NOT_VISIBLE => 'not_visible',
        Visibility::VISIBILITY_IN_CATALOG => 'catalog',
        Visibility::VISIBILITY_IN_SEARCH => 'search',
        Visibility::VISIBILITY_BOTH => 'catalog_search',
    ];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly SortOrderBuilder $sortOrderBuilder,
        private readonly ScopeGuard $scopeGuard
    ) {
    }

    public function getName(): string
    {
        return 'find_product';
    }

    public function getTitle(): string
    {
        return 'Find products by SKU or name';
    }

    public function getDescription(): string
    {
        return 'Find products. by="auto" (default): exact SKU match if one exists, otherwise products whose name '
            . 'contains the query. by="sku": SKU contains the query. by="name": name contains the query. '
            . 'Returns id, sku, name, type, status, visibility and base price; at most '
            . self::MAX_PAGE_SIZE . ' per page.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_QUERY_LENGTH, 'description' => 'SKU or (part of a) product name'],
                'by' => ['type' => 'string', 'enum' => self::MODES, 'default' => 'auto'],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE_SIZE, 'default' => self::DEFAULT_PAGE_SIZE],
                'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws ToolCallException
     */
    public function execute(string $query, string $by = 'auto', int $page_size = self::DEFAULT_PAGE_SIZE, int $page = 1): array
    {
        $query = trim($query);
        if ($query === '' || mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            throw new ToolCallException('Provide a query of 1-' . self::MAX_QUERY_LENGTH . ' characters.');
        }
        if (!in_array($by, self::MODES, true)) {
            throw new ToolCallException('"by" must be one of: ' . implode(', ', self::MODES) . '.');
        }
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $page_size));
        $page = max(1, $page);

        if ($by === 'auto') {
            $product = $this->exactSku($query);
            if ($product !== null) {
                return [
                    'matched_by' => 'sku_exact',
                    'total_count' => 1,
                    'page' => 1,
                    'page_size' => $pageSize,
                    'items' => [$this->toArray($product)],
                ];
            }
            $by = 'name';
        }

        $field = $by === 'sku' ? ProductInterface::SKU : ProductInterface::NAME;
        $this->searchCriteriaBuilder
            ->addFilter($field, '%' . addcslashes($query, '%_\\') . '%', 'like')
            // Out-of-stock products too (the storefront would hide them).
            ->addFilter(AnyStockStatusFilter::FIELD, 1);
        if ($this->scopeGuard->isRestricted()) {
            // Website 0 has no products: a token whose websites no longer exist sees none.
            $this->searchCriteriaBuilder->addFilter('website_id', implode(',', $this->scopeGuard->websiteIds() ?: [0]));
        }
        $criteria = $this->searchCriteriaBuilder
            ->addSortOrder($this->sortOrderBuilder->setField(ProductInterface::SKU)->setAscendingDirection()->create())
            ->setPageSize($pageSize)
            ->setCurrentPage($page)
            ->create();
        $results = $this->productRepository->getList($criteria);

        return [
            'matched_by' => $field . '_contains',
            'total_count' => (int)$results->getTotalCount(),
            'page' => $page,
            'page_size' => $pageSize,
            'items' => array_values(array_map([$this, 'toArray'], $results->getItems())),
        ];
    }

    /**
     * Allowlisted product fields only.
     *
     * @return array<string, mixed>
     */
    /** The product with exactly this SKU, or null when there is none or it is outside the token's websites. */
    private function exactSku(string $sku): ?ProductInterface
    {
        try {
            $product = $this->productRepository->get($sku);
        } catch (NoSuchEntityException) {
            return null;
        }

        // Outside the token's websites: behave as if the SKU did not exist.
        return $this->scopeGuard->isProductInScope($product) ? $product : null;
    }

    private function toArray(ProductInterface $product): array
    {
        $price = $product->getPrice();

        return [
            'id' => (int)$product->getId(),
            'sku' => (string)$product->getSku(),
            'name' => (string)$product->getName(),
            'type' => (string)$product->getTypeId(),
            'status' => (int)$product->getStatus() === Status::STATUS_ENABLED ? 'enabled' : 'disabled',
            'visibility' => self::VISIBILITY[(int)$product->getVisibility()] ?? 'unknown',
            'price' => $price === null ? null : (float)$price,
        ];
    }
}
