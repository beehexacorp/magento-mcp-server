<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument;

use Beehexa\McpServer\Model\Input\DateRange;
use Beehexa\McpServer\Model\Output\SalesDocumentMapper;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Beehexa\McpServer\Model\Tool\ToolInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Mcp\Server\Exception\ToolCallException;

/**
 * list_invoices / list_shipments / list_creditmemos: documents in a bounded store-local date window,
 * newest first, optionally by status and store view. Which kind is decided by DI (DocumentKindInterface).
 */
class ListDocuments implements ToolInterface
{
    public const MAX_PAGE_SIZE = 100;
    private const DEFAULT_PAGE_SIZE = 20;

    public function __construct(
        private readonly DocumentKindInterface $kind,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly SortOrderBuilder $sortOrderBuilder,
        private readonly SalesDocumentMapper $mapper,
        private readonly OrderLookup $orderLookup,
        private readonly TimezoneInterface $timezone,
        private readonly DateRange $dateRange,
        private readonly ScopeGuard $scopeGuard
    ) {
    }

    public function getName(): string
    {
        return 'list_' . $this->kind->plural();
    }

    public function getTitle(): string
    {
        return 'List ' . $this->kind->plural();
    }

    public function getDescription(): string
    {
        $labels = $this->kind->statusLabels();

        return sprintf(
            '%s created in a date window, newest first. Dates are calendar days (YYYY-MM-DD, inclusive) in the '
            . 'store\'s timezone (of "store" if given, else the default store view); the answer echoes the timezone '
            . 'used. No dates = the last %d days including today. Maximum %d days per call and %d rows per page. '
            . 'Optional filters: %sstore view code. Returns summaries; use get_%s for line items. '
            . 'Addresses and comments only via get_%s when the store allows personal data.',
            ucfirst($this->kind->plural()),
            DateRange::DEFAULT_DAYS,
            DateRange::MAX_DAYS,
            self::MAX_PAGE_SIZE,
            $labels === [] ? '' : 'status (' . implode(', ', $labels) . ') and ',
            $this->kind->key(),
            $this->kind->key()
        );
    }

    public function getInputSchema(): array
    {
        $properties = [
            'date_from' => ['type' => 'string', 'format' => 'date', 'description' => 'First day, YYYY-MM-DD, store-local'],
            'date_to' => ['type' => 'string', 'format' => 'date', 'description' => 'Last day (inclusive), YYYY-MM-DD, store-local'],
            'store' => ['type' => 'string', 'description' => 'Store view code, e.g. "default"'],
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE_SIZE, 'default' => self::DEFAULT_PAGE_SIZE],
        ];
        $labels = $this->kind->statusLabels();
        if ($labels !== []) {
            $properties = ['status' => ['type' => 'string', 'enum' => array_values($labels)]] + $properties;
        }

        return ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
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
        $storeId = ($store === null || trim($store) === '') ? null : $this->scopeGuard->storeIdByCode($store);
        $tzStoreId = $storeId ?? $this->scopeGuard->defaultStoreId();
        $range = $this->dateRange->resolve(
            $date_from,
            $date_to,
            (string)$this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $tzStoreId) ?: 'UTC'
        );
        $page = max(1, $page);
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $page_size));

        $this->searchCriteriaBuilder
            ->addFilter(DocumentKindInterface::CREATED_AT, $range['from_utc'], 'gteq')
            ->addFilter(DocumentKindInterface::CREATED_AT, $range['to_utc_exclusive'], 'lt');
        $status = $status === null ? null : trim($status);
        if ($status !== null && $status !== '') {
            $value = array_search($status, $this->kind->statusLabels(), true);
            if ($value === false) {
                throw new ToolCallException(sprintf(
                    'Unknown status "%s". Known: %s.',
                    $status,
                    implode(', ', $this->kind->statusLabels()) ?: 'none'
                ));
            }
            $this->searchCriteriaBuilder->addFilter($this->kind->statusField(), $value);
        }
        if ($storeId !== null) {
            $this->searchCriteriaBuilder->addFilter(DocumentKindInterface::STORE_ID, $storeId);
        } elseif (($scopeStores = $this->scopeGuard->storeIdsFilter()) !== null) {
            $this->searchCriteriaBuilder->addFilter(DocumentKindInterface::STORE_ID, $scopeStores ?: [-1], 'in');
        }
        $criteria = $this->searchCriteriaBuilder
            ->addSortOrder($this->sortOrderBuilder->setField(DocumentKindInterface::CREATED_AT)->setDescendingDirection()->create())
            ->setPageSize($pageSize)
            ->setCurrentPage($page)
            ->create();

        $results = $this->kind->getList($criteria);
        $total = (int)$results->getTotalCount();
        // Magento returns the last page again when asked past the end; don't repeat rows.
        $documents = ($page - 1) * $pageSize >= $total ? [] : array_values($results->getItems());
        $orders = $this->orderLookup->byIds(array_map(static fn (object $d): int => (int)$d->getOrderId(), $documents));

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
            $this->kind->plural() => array_map(
                fn (object $d): array => $this->mapper->toSummary($this->kind, $d, $orders[(int)$d->getOrderId()] ?? null),
                $documents
            ),
        ];
    }
}
