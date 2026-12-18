<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument\Kind;

use Beehexa\McpServer\Model\Tool\SalesDocument\DocumentKindInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Invoice;

class InvoiceKind implements DocumentKindInterface
{
    use LineItems;

    public function __construct(private readonly InvoiceRepositoryInterface $repository)
    {
    }

    public function key(): string
    {
        return 'invoice';
    }

    public function plural(): string
    {
        return 'invoices';
    }

    public function label(): string
    {
        return 'invoice';
    }

    public function get(int $entityId): object
    {
        return $this->repository->get($entityId);
    }

    public function getList(SearchCriteriaInterface $criteria): SearchResultsInterface
    {
        return $this->repository->getList($criteria);
    }

    public function statusField(): string
    {
        return InvoiceInterface::STATE;
    }

    public function statusLabels(): array
    {
        return [Invoice::STATE_OPEN => 'open', Invoice::STATE_PAID => 'paid', Invoice::STATE_CANCELED => 'canceled'];
    }

    /**
     * @param InvoiceInterface $document
     */
    public function fields(object $document): array
    {
        // transaction_id is deliberately absent: never payment data.
        return [
            'status' => $this->statusLabels()[(int)$document->getState()] ?? (string)$document->getState(),
            'order_currency_code' => (string)$document->getOrderCurrencyCode(),
            'grand_total' => self::amount($document->getGrandTotal()),
            'subtotal' => self::amount($document->getSubtotal()),
            'discount_amount' => self::amount($document->getDiscountAmount()),
            'shipping_amount' => self::amount($document->getShippingAmount()),
            'tax_amount' => self::amount($document->getTaxAmount()),
            'total_qty' => self::amount($document->getTotalQty()),
            'is_used_for_refund' => (bool)$document->getIsUsedForRefund(),
        ];
    }

    /**
     * @param InvoiceInterface $document
     */
    public function comments(object $document): array
    {
        return array_values($document->getComments() ?? []);
    }
}
