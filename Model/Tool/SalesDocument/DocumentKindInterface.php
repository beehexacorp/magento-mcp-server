<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * One kind of sales document (invoice, shipment, credit memo): what to call it, where to load it
 * from and which document-specific fields to emit. Shared by the get_* and list_* tools.
 *
 * Documents are typed `object`: Magento's invoice, shipment and credit memo interfaces share no
 * common parent.
 */
interface DocumentKindInterface
{
    /** Columns shared by sales_invoice, sales_shipment and sales_creditmemo. */
    public const ORDER_ID = 'order_id';
    public const INCREMENT_ID = 'increment_id';
    public const STORE_ID = 'store_id';
    public const CREATED_AT = 'created_at';

    /** Singular key used in tool names and output, e.g. "invoice". */
    public function key(): string;

    /** Plural key, e.g. "invoices". */
    public function plural(): string;

    /** Human label for descriptions, e.g. "invoice". */
    public function label(): string;

    /**
     * @throws NoSuchEntityException
     */
    public function get(int $entityId): object;

    public function getList(SearchCriteriaInterface $criteria): SearchResultsInterface;

    /** Column holding the document's status / state. */
    public function statusField(): string;

    /**
     * @return array<int, string> status value => label
     */
    public function statusLabels(): array;

    /**
     * Document-specific fields (totals, tracking…) — allowlist, never payment data.
     *
     * @return array<string, mixed>
     */
    public function fields(object $document): array;

    /**
     * @return list<array<string, mixed>> line items
     */
    public function items(object $document): array;

    /**
     * @return list<object> comments (objects with getCreatedAt()/getComment())
     */
    public function comments(object $document): array;
}
