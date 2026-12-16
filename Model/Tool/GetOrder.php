<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool;

use Beehexa\McpServer\Model\Output\OrderMapper;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Mcp\Server\Exception\ToolCallException;

/**
 * get_order: one order by entity_id, or by increment_id (+ optional store code).
 *
 * increment_id is unique per store only. Without a store, every match is returned
 * with its store code and a note, never an error or an arbitrary pick.
 */
class GetOrder implements ToolInterface
{
    /** Stops a pathological increment_id from returning an unbounded list. */
    private const MAX_MATCHES = 20;

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly OrderMapper $orderMapper,
        private readonly ScopeGuard $scopeGuard
    ) {
    }

    public function getName(): string
    {
        return 'get_order';
    }

    public function getTitle(): string
    {
        return 'Get order';
    }

    public function getDescription(): string
    {
        return 'One order by increment_id (the number customers see, e.g. "000000123") or by entity_id. '
            . 'increment_id is unique per store view only: pass "store" (store view code) to pick one; without it '
            . 'every matching order is returned with its store_code. Includes status, totals and line items; '
            . 'no customer personal data.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'increment_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50, 'description' => 'Order number as shown to customers'],
                'entity_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Internal order id'],
                'store' => ['type' => 'string', 'description' => 'Store view code, e.g. "default"'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws ToolCallException
     */
    public function execute(?string $increment_id = null, ?int $entity_id = null, ?string $store = null): array
    {
        $increment_id = $increment_id === null ? null : trim($increment_id);
        if (($increment_id === null || $increment_id === '') === ($entity_id === null)) {
            throw new ToolCallException('Provide exactly one of "increment_id" or "entity_id".');
        }
        $storeId = ($store === null || $store === '') ? null : $this->scopeGuard->storeIdByCode($store);

        $orders = $entity_id !== null
            ? [$this->byEntityId($entity_id, $storeId)]
            : $this->byIncrementId((string)$increment_id, $storeId, (string)$store);

        $result = [
            'count' => count($orders),
            'orders' => array_map([$this->orderMapper, 'toArray'], $orders),
        ];
        if (count($orders) > 1) {
            $result['note'] = 'increment_id matches orders in several store views; pass "store" to select one.';
        }

        return $result;
    }

    private function byEntityId(int $entityId, ?int $storeId): OrderInterface
    {
        try {
            $order = $this->orderRepository->get($entityId);
        } catch (NoSuchEntityException) {
            throw new ToolCallException(sprintf('No order with entity_id %d.', $entityId));
        }
        if (!$this->scopeGuard->isStoreAllowed((int)$order->getStoreId())) {
            // Out of the token's websites: indistinguishable from a missing order.
            throw new ToolCallException(sprintf('No order with entity_id %d.', $entityId));
        }
        if ($storeId !== null && (int)$order->getStoreId() !== $storeId) {
            throw new ToolCallException(sprintf('No order with entity_id %d in that store view.', $entityId));
        }

        return $order;
    }

    /**
     * @return list<OrderInterface>
     */
    private function byIncrementId(string $incrementId, ?int $storeId, string $storeCode): array
    {
        $this->searchCriteriaBuilder->addFilter(OrderInterface::INCREMENT_ID, $incrementId);
        if ($storeId !== null) {
            $this->searchCriteriaBuilder->addFilter(OrderInterface::STORE_ID, $storeId);
        } elseif (($scopeStores = $this->scopeGuard->storeIdsFilter()) !== null) {
            $this->searchCriteriaBuilder->addFilter(OrderInterface::STORE_ID, $scopeStores ?: [-1], 'in');
        }
        $criteria = $this->searchCriteriaBuilder->setPageSize(self::MAX_MATCHES)->create();
        $orders = array_values($this->orderRepository->getList($criteria)->getItems());

        if ($orders === []) {
            throw new ToolCallException(sprintf(
                'No order with increment_id "%s"%s.',
                $incrementId,
                $storeId === null ? '' : sprintf(' in store "%s"', $storeCode)
            ));
        }

        return $orders;
    }
}
