<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Output;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Order → array for MCP output, by ALLOWLIST: only the fields built below are ever
 * emitted. Anything else on the order (names, e-mail, phone, addresses, remote_ip,
 * x_forwarded_for, comments/status history, payment additional information, custom
 * attributes added by other modules) is dropped by construction.
 */
class OrderMapper
{
    /** Top-level keys, in output order. */
    public const FIELDS = [
        'entity_id', 'increment_id', 'store_id', 'store_code', 'status', 'state',
        'created_at', 'created_at_local', 'updated_at',
        'customer_id', 'customer_is_guest', 'customer_group_id',
        'order_currency_code', 'base_currency_code',
        'grand_total', 'subtotal', 'discount_amount', 'shipping_amount', 'tax_amount',
        'total_paid', 'total_refunded', 'total_due', 'total_qty_ordered',
        'shipping_description', 'payment_method', 'items',
    ];

    /** Compact allowlist for lists (subset of FIELDS, no line items). */
    public const SUMMARY_FIELDS = [
        'entity_id', 'increment_id', 'store_code', 'status', 'state', 'created_at', 'created_at_local',
        'customer_is_guest', 'order_currency_code', 'grand_total', 'total_qty_ordered',
        'shipping_description', 'payment_method',
    ];

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(OrderInterface $order): array
    {
        $storeId = (int)$order->getStoreId();
        $storeTz = (string)$this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $storeId);

        $items = [];
        foreach ($order->getItems() ?? [] as $item) {
            if ($item->getParentItemId()) {
                continue; // children of configurable/bundle lines are folded into their parent
            }
            $items[] = $this->item($item);
        }

        return [
            'entity_id' => (int)$order->getEntityId(),
            'increment_id' => (string)$order->getIncrementId(),
            'store_id' => $storeId,
            'store_code' => $this->storeCode($storeId),
            'status' => (string)$order->getStatus(),
            'state' => (string)$order->getState(),
            'created_at' => $this->utc($order->getCreatedAt()),
            'created_at_local' => $this->local($order->getCreatedAt(), $storeTz),
            'updated_at' => $this->utc($order->getUpdatedAt()),
            'customer_id' => $order->getCustomerId() === null ? null : (int)$order->getCustomerId(),
            'customer_is_guest' => (bool)$order->getCustomerIsGuest(),
            'customer_group_id' => $order->getCustomerGroupId() === null ? null : (int)$order->getCustomerGroupId(),
            'order_currency_code' => (string)$order->getOrderCurrencyCode(),
            'base_currency_code' => (string)$order->getBaseCurrencyCode(),
            'grand_total' => $this->amount($order->getGrandTotal()),
            'subtotal' => $this->amount($order->getSubtotal()),
            'discount_amount' => $this->amount($order->getDiscountAmount()),
            'shipping_amount' => $this->amount($order->getShippingAmount()),
            'tax_amount' => $this->amount($order->getTaxAmount()),
            'total_paid' => $this->amount($order->getTotalPaid()),
            'total_refunded' => $this->amount($order->getTotalRefunded()),
            'total_due' => $this->amount($order->getTotalDue()),
            'total_qty_ordered' => $this->amount($order->getTotalQtyOrdered()),
            'shipping_description' => $order->getShippingDescription() === null ? null : (string)$order->getShippingDescription(),
            'payment_method' => $order->getPayment()?->getMethod(),
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummary(OrderInterface $order): array
    {
        $full = $this->toArray($order);
        $summary = [];
        foreach (self::SUMMARY_FIELDS as $key) {
            $summary[$key] = $full[$key];
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(OrderItemInterface $item): array
    {
        return [
            'sku' => (string)$item->getSku(),
            'name' => (string)$item->getName(),
            'product_type' => (string)$item->getProductType(),
            'qty_ordered' => $this->amount($item->getQtyOrdered()),
            'qty_invoiced' => $this->amount($item->getQtyInvoiced()),
            'qty_shipped' => $this->amount($item->getQtyShipped()),
            'qty_refunded' => $this->amount($item->getQtyRefunded()),
            'qty_canceled' => $this->amount($item->getQtyCanceled()),
            'price' => $this->amount($item->getPrice()),
            'row_total' => $this->amount($item->getRowTotal()),
        ];
    }

    private function storeCode(int $storeId): ?string
    {
        try {
            return (string)$this->storeManager->getStore($storeId)->getCode();
        } catch (\Exception) {
            return null; // store deleted since the order was placed
        }
    }

    private function amount(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float)$value;
    }

    /** sales_order timestamps are stored in UTC. */
    private function utc(?string $dbTime): ?string
    {
        if ($dbTime === null || $dbTime === '') {
            return null;
        }

        return (new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }

    private function local(?string $dbTime, string $tz): ?string
    {
        if ($dbTime === null || $dbTime === '' || $tz === '') {
            return null;
        }

        return (new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($tz))
            ->format(\DATE_ATOM);
    }
}
