<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument;

use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Orders behind sales documents, loaded in one query per call and limited to the token's websites.
 */
class OrderLookup
{
    private const MAX_IDS = 200;

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly ScopeGuard $scopeGuard
    ) {
    }

    /**
     * @param list<int> $orderIds
     * @return array<int, OrderInterface> order id => order (only orders in scope)
     */
    public function byIds(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if ($orderIds === []) {
            return [];
        }
        $this->searchCriteriaBuilder->addFilter(OrderInterface::ENTITY_ID, array_slice($orderIds, 0, self::MAX_IDS), 'in');
        $this->applyScope();
        $out = [];
        foreach ($this->orderRepository->getList($this->searchCriteriaBuilder->setPageSize(self::MAX_IDS)->create())->getItems() as $order) {
            $out[(int)$order->getEntityId()] = $order;
        }

        return $out;
    }

    /**
     * Order ids for an order number (unique per store view only), within scope.
     *
     * @return list<int>
     */
    public function idsByIncrementId(string $incrementId, ?int $storeId): array
    {
        $this->searchCriteriaBuilder->addFilter(OrderInterface::INCREMENT_ID, $incrementId);
        if ($storeId !== null) {
            $this->searchCriteriaBuilder->addFilter(OrderInterface::STORE_ID, $storeId);
        } else {
            $this->applyScope();
        }
        $ids = [];
        foreach ($this->orderRepository->getList($this->searchCriteriaBuilder->setPageSize(20)->create())->getItems() as $order) {
            $ids[] = (int)$order->getEntityId();
        }

        return $ids;
    }

    private function applyScope(): void
    {
        $stores = $this->scopeGuard->storeIdsFilter();
        if ($stores !== null) {
            $this->searchCriteriaBuilder->addFilter(OrderInterface::STORE_ID, $stores ?: [-1], 'in');
        }
    }
}
