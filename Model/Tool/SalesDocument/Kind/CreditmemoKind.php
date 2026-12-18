<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool\SalesDocument\Kind;

use Beehexa\McpServer\Model\Tool\SalesDocument\DocumentKindInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Model\Order\Creditmemo;

class CreditmemoKind implements DocumentKindInterface
{
    use LineItems;

    public function __construct(private readonly CreditmemoRepositoryInterface $repository)
    {
    }

    public function key(): string
    {
        return 'creditmemo';
    }

    public function plural(): string
    {
        return 'creditmemos';
    }

    public function label(): string
    {
        return 'credit memo (refund)';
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
        return CreditmemoInterface::STATE;
    }

    public function statusLabels(): array
    {
        return [Creditmemo::STATE_OPEN => 'open', Creditmemo::STATE_REFUNDED => 'refunded', Creditmemo::STATE_CANCELED => 'canceled'];
    }

    /**
     * @param CreditmemoInterface $document
     */
    public function fields(object $document): array
    {
        // transaction_id is deliberately absent: never payment data.
        return [
            'status' => $this->statusLabels()[(int)$document->getState()] ?? (string)$document->getState(),
            'invoice_id' => $document->getInvoiceId() === null ? null : (int)$document->getInvoiceId(),
            'order_currency_code' => (string)$document->getOrderCurrencyCode(),
            'grand_total' => self::amount($document->getGrandTotal()),
            'subtotal' => self::amount($document->getSubtotal()),
            'discount_amount' => self::amount($document->getDiscountAmount()),
            'shipping_amount' => self::amount($document->getShippingAmount()),
            'tax_amount' => self::amount($document->getTaxAmount()),
            'adjustment_positive' => self::amount($document->getAdjustmentPositive()),
            'adjustment_negative' => self::amount($document->getAdjustmentNegative()),
        ];
    }

    /**
     * @param CreditmemoInterface $document
     */
    public function comments(object $document): array
    {
        return array_values($document->getComments() ?? []);
    }
}
