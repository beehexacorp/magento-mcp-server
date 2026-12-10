<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool;

use Beehexa\McpServer\Model\Input\DateRange;
use Beehexa\McpServer\Model\Output\OrderMapper;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;

/**
 * list_orders: orders in a bounded store-local date window, optionally by status and store view.
 */
class ListOrders implements ToolInterface
{
    public const MAX_PAGE_SIZE = 100;
    private const DEFAULT_PAGE_SIZE = 20;

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly SortOrderBuilder $sortOrderBuilder,
        private readonly OrderMapper $orderMapper,
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone,
        private readonly DateRange $dateRange
    ) {
    }

    public function getName(): string
    {
        return 'list_orders';
    }

    public function getTitle(): string
    {
        return 'List orders';
    }

    public function getDescription(): string
    {
        return 'Orders placed in a date window, newest first. Dates are calendar days (YYYY-MM-DD, inclusive) in '
            . 'the store\'s timezone (of "store" if given, else the default store view); the answer echoes the '
            . 'timezone used. No dates = the last ' . DateRange::DEFAULT_DAYS . ' days including today. Maximum '
            . DateRange::MAX_DAYS . ' days per call and ' . self::MAX_PAGE_SIZE . ' orders per page. Optional '
            . 'filters: status (e.g. pending, processing, complete, canceled, closed, holded) and store view code. '
            . 'Returns order summaries; use get_order for line items. No customer personal data.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'description' => 'Order status code, e.g. "pending"'],
                'date_from' => ['type' => 'string', 'format' => 'date', 'description' => 'First day, YYYY-MM-DD, store-local'],
                'date_to' => ['type' => 'string', 'format' => 'date', 'description' => 'Last day (inclusive), YYYY-MM-DD, store-local'],
                'store' => ['type' => 'string', 'description' => 'Store view code, e.g. "default"'],
                'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE_SIZE, 'default' => self::DEFAULT_PAGE_SIZE],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws ToolCallException
     */
    public function execute(
        ?string $status = null,
        ?string $date_from = null,
        ?string $date_to = null,
        ?string $store = null,
        int $page = 1,
        int $page_size = self::DEFAULT_PAGE_SIZE
    ): array {
        $storeId = ($store === null || $store === '') ? null : $this->storeIdByCode($store);
        $tzStoreId = $storeId ?? (int)$this->storeManager->getDefaultStoreView()?->getId();
        $range = $this->dateRange->resolve(
            $date_from,
            $date_to,
            (string)$this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $tzStoreId) ?: 'UTC'
        );
        $page = max(1, $page);
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $page_size));

        $this->searchCriteriaBuilder
            ->addFilter(OrderInterface::CREATED_AT, $range['from_utc'], 'gteq')
            ->addFilter(OrderInterface::CREATED_AT, $range['to_utc_exclusive'], 'lt');
        $status = $status === null ? null : trim($status);
        if ($status !== null && $status !== '') {
            $this->searchCriteriaBuilder->addFilter(OrderInterface::STATUS, $status);
        }
        if ($storeId !== null) {
            $this->searchCriteriaBuilder->addFilter(OrderInterface::STORE_ID, $storeId);
        }
        $criteria = $this->searchCriteriaBuilder
            ->addSortOrder($this->sortOrderBuilder->setField(OrderInterface::CREATED_AT)->setDescendingDirection()->create())
            ->setPageSize($pageSize)
            ->setCurrentPage($page)
            ->create();

        $results = $this->orderRepository->getList($criteria);
        $total = (int)$results->getTotalCount();
        // Magento returns the last page again when asked past the end; don't repeat rows.
        $items = ($page - 1) * $pageSize >= $total ? [] : array_values($results->getItems());

        return [
            'timezone' => $range['timezone'],
            'date_from' => $range['date_from'],
            'date_to' => $range['date_to'],
            'days' => $range['days'],
            'status' => $status ?: null,
            'store' => $storeId === null ? null : $store,
            'total_count' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'orders' => array_map([$this->orderMapper, 'toSummary'], $items),
        ];
    }

    private function storeIdByCode(string $code): int
    {
        $codes = [];
        foreach ($this->storeManager->getStores() as $s) {
            if ($s->getCode() === $code) {
                return (int)$s->getId();
            }
            $codes[] = (string)$s->getCode();
        }

        throw new ToolCallException(sprintf('Unknown store view code "%s". Known: %s.', $code, implode(', ', $codes)));
    }
}
