<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument;

use Beehexa\McpServer\Model\Output\SalesDocumentMapper;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Beehexa\McpServer\Model\Tool\ToolInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Mcp\Server\Exception\ToolCallException;

/**
 * get_invoice / get_shipment / get_creditmemo: one document by its own number or id, or every
 * document of an order (by order number or order id). Which kind is decided by DI (DocumentKindInterface).
 *
 * A document outside the token's websites is reported as not found.
 */
class GetDocument implements ToolInterface
{
    private const MAX_MATCHES = 20;

    public function __construct(
        private readonly DocumentKindInterface $kind,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly SalesDocumentMapper $mapper,
        private readonly OrderLookup $orderLookup,
        private readonly ScopeGuard $scopeGuard
    ) {
    }

    public function getName(): string
    {
        return 'get_' . $this->kind->key();
    }

    public function getTitle(): string
    {
        return 'Get ' . $this->kind->label();
    }

    public function getDescription(): string
    {
        $label = $this->kind->label();

        return sprintf(
            'One %1$s by its increment_id (the %1$s number) or entity_id, or every %1$s of an order by '
            . 'order_increment_id (the order number customers see) or order_id. Numbers are unique per store view '
            . 'only: pass "store" (store view code) to pick one; without it every match is returned with its '
            . 'store_code. Includes line items; addresses and comments only when the store allows personal data.',
            $label
        );
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'increment_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50, 'description' => ucfirst($this->kind->label()) . ' number'],
                'entity_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Internal ' . $this->kind->label() . ' id'],
                'order_increment_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50, 'description' => 'Order number as shown to customers'],
                'order_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Internal order id'],
                'store' => ['type' => 'string', 'description' => 'Store view code, e.g. "default"'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws ToolCallException
     */
    public function execute(
        ?string $increment_id = null,
        ?int $entity_id = null,
        ?string $order_increment_id = null,
        ?int $order_id = null,
        ?string $store = null
    ): array {
        $increment_id = self::blankToNull($increment_id);
        $order_increment_id = self::blankToNull($order_increment_id);
        $given = array_filter([$increment_id, $entity_id, $order_increment_id, $order_id], static fn ($v) => $v !== null);
        if (count($given) !== 1) {
            throw new ToolCallException('Provide exactly one of "increment_id", "entity_id", "order_increment_id" or "order_id".');
        }
        $storeId = self::blankToNull($store) === null ? null : $this->scopeGuard->storeIdByCode((string)$store);

        if ($entity_id !== null) {
            $documents = [$this->byEntityId($entity_id, $storeId)];
        } elseif ($increment_id !== null) {
            $documents = $this->byFilter([DocumentKindInterface::INCREMENT_ID => $increment_id], $storeId);
            if ($documents === []) {
                throw $this->notFound(sprintf('No %s with increment_id "%s"', $this->kind->label(), $increment_id), $storeId, $store);
            }
        } else {
            $orderIds = $order_id !== null ? [$order_id] : $this->orderLookup->idsByIncrementId((string)$order_increment_id, $storeId);
            $documents = $orderIds === [] ? [] : $this->byFilter([DocumentKindInterface::ORDER_ID => $orderIds], $storeId);
            if ($documents === []) {
                throw $this->notFound(sprintf(
                    'No %s for order %s',
                    $this->kind->label(),
                    $order_id !== null ? 'entity_id ' . $order_id : '"' . $order_increment_id . '"'
                ), $storeId, $store);
            }
        }

        $orders = $this->orderLookup->byIds(array_map(static fn (object $d): int => (int)$d->getOrderId(), $documents));
        $result = [
            'count' => count($documents),
            $this->kind->plural() => array_map(
                fn (object $d): array => $this->mapper->toArray($this->kind, $d, $orders[(int)$d->getOrderId()] ?? null),
                $documents
            ),
        ];
        if (count($documents) > 1 && $increment_id !== null) {
            $result['note'] = 'increment_id matches documents in several store views; pass "store" to select one.';
        }

        return $result;
    }

    private function byEntityId(int $entityId, ?int $storeId): object
    {
        try {
            $document = $this->kind->get($entityId);
        } catch (NoSuchEntityException) {
            throw new ToolCallException(sprintf('No %s with entity_id %d.', $this->kind->label(), $entityId));
        }
        $docStore = (int)$document->getStoreId();
        if (!$this->scopeGuard->isStoreAllowed($docStore) || ($storeId !== null && $docStore !== $storeId)) {
            // Out of the token's websites (or not in the requested store view): indistinguishable from missing.
            throw new ToolCallException(sprintf('No %s with entity_id %d.', $this->kind->label(), $entityId));
        }

        return $document;
    }

    /**
     * @param array<string, mixed> $filters field => value or list of values
     * @return list<object>
     */
    private function byFilter(array $filters, ?int $storeId): array
    {
        foreach ($filters as $field => $value) {
            $this->searchCriteriaBuilder->addFilter($field, $value, is_array($value) ? 'in' : 'eq');
        }
        if ($storeId !== null) {
            $this->searchCriteriaBuilder->addFilter(DocumentKindInterface::STORE_ID, $storeId);
        } elseif (($scopeStores = $this->scopeGuard->storeIdsFilter()) !== null) {
            $this->searchCriteriaBuilder->addFilter(DocumentKindInterface::STORE_ID, $scopeStores ?: [-1], 'in');
        }

        return array_values($this->kind->getList($this->searchCriteriaBuilder->setPageSize(self::MAX_MATCHES)->create())->getItems());
    }

    private function notFound(string $what, ?int $storeId, ?string $store): ToolCallException
    {
        return new ToolCallException($what . ($storeId === null ? '' : sprintf(' in store "%s"', $store)) . '.');
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
