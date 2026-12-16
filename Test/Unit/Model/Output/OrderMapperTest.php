<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Output;

use Beehexa\McpServer\Model\Privacy\PiiPolicy;
use Beehexa\McpServer\Model\Output\OrderMapper;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderExtensionInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterface;
use Magento\Sales\Api\Data\ShippingAssignmentInterface;
use Magento\Sales\Api\Data\ShippingInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class OrderMapperTest extends TestCase
{
    /** Fields that must never appear in default (PII-off) output. */
    public const PII_KEYS = [
        'customer_firstname', 'customer_lastname', 'customer_middlename', 'customer_email', 'customer_name',
        'customer_dob', 'customer_taxvat', 'customer_gender', 'telephone', 'billing_address', 'shipping_address',
        'addresses', 'remote_ip', 'x_forwarded_for', 'status_histories', 'comments', 'customer_note',
        'additional_information', 'payment_additional_info',
    ];

    public static function mapper(bool $exposePii = false): OrderMapper
    {
        $tc = new self('helper');
        $store = $tc->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $stores = $tc->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $tz = $tc->createMock(TimezoneInterface::class);
        $tz->method('getConfigTimezone')->willReturn('Asia/Ho_Chi_Minh');
        $pii = $tc->createMock(PiiPolicy::class);
        $pii->method('isExposed')->willReturn($exposePii);

        return new OrderMapper($stores, $tz, $pii);
    }

    /**
     * An order full of PII, plus a non-allowlisted custom attribute.
     */
    public static function order(): OrderInterface
    {
        $tc = new self('helper');
        $item = $tc->createMock(OrderItemInterface::class);
        $item->method('getParentItemId')->willReturn(null);
        $item->method('getSku')->willReturn('24-UG06');
        $item->method('getName')->willReturn('Affirm Water Bottle');
        $item->method('getProductType')->willReturn('simple');
        $item->method('getQtyOrdered')->willReturn(1.0);
        $item->method('getQtyInvoiced')->willReturn(0.0);
        $item->method('getQtyShipped')->willReturn(0.0);
        $item->method('getQtyRefunded')->willReturn(0.0);
        $item->method('getQtyCanceled')->willReturn(0.0);
        $item->method('getPrice')->willReturn(7.0);
        $item->method('getRowTotal')->willReturn(7.0);
        $child = $tc->createMock(OrderItemInterface::class);
        $child->method('getParentItemId')->willReturn(10);

        $payment = $tc->createMock(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn('checkmo');
        $payment->method('getAdditionalInformation')->willReturn(['card' => '4111']);

        $o = $tc->createMock(OrderInterface::class);
        $o->method('getEntityId')->willReturn(3);
        $o->method('getIncrementId')->willReturn('000000003');
        $o->method('getStoreId')->willReturn(1);
        $o->method('getStatus')->willReturn('pending');
        $o->method('getState')->willReturn('new');
        $o->method('getCreatedAt')->willReturn('2026-12-09 17:30:00');
        $o->method('getUpdatedAt')->willReturn('2026-12-09 17:30:00');
        $o->method('getCustomerId')->willReturn(null);
        $o->method('getCustomerIsGuest')->willReturn(1);
        $o->method('getCustomerGroupId')->willReturn(0);
        $o->method('getOrderCurrencyCode')->willReturn('USD');
        $o->method('getBaseCurrencyCode')->willReturn('USD');
        $o->method('getGrandTotal')->willReturn(12.0);
        $o->method('getSubtotal')->willReturn(7.0);
        $o->method('getDiscountAmount')->willReturn(0.0);
        $o->method('getShippingAmount')->willReturn(5.0);
        $o->method('getTaxAmount')->willReturn(0.0);
        $o->method('getTotalPaid')->willReturn(null);
        $o->method('getTotalRefunded')->willReturn(null);
        $o->method('getTotalDue')->willReturn(12.0);
        $o->method('getTotalQtyOrdered')->willReturn(1.0);
        $o->method('getShippingDescription')->willReturn('Flat Rate - Fixed');
        $o->method('getPayment')->willReturn($payment);
        $o->method('getItems')->willReturn([$item, $child]);
        // PII present on the object — must not leak.
        $o->method('getCustomerFirstname')->willReturn('Jane');
        $o->method('getCustomerLastname')->willReturn('Doe');
        $o->method('getCustomerEmail')->willReturn('jane@example.com');
        $o->method('getRemoteIp')->willReturn('203.0.113.7');
        $o->method('getXForwardedFor')->willReturn('198.51.100.1');
        $o->method('getCustomerNote')->willReturn('leave at door');

        $address = $tc->createMock(OrderAddressInterface::class);
        $address->method('getFirstname')->willReturn('Jane');
        $address->method('getLastname')->willReturn('Doe');
        $address->method('getStreet')->willReturn(['1 Test Street']);
        $address->method('getCity')->willReturn('Los Angeles');
        $address->method('getRegion')->willReturn('California');
        $address->method('getPostcode')->willReturn('90001');
        $address->method('getCountryId')->willReturn('US');
        $address->method('getTelephone')->willReturn('5550100');
        $address->method('getEmail')->willReturn('jane@example.com');
        $o->method('getBillingAddress')->willReturn($address);
        $shipping = $tc->createMock(ShippingInterface::class);
        $shipping->method('getAddress')->willReturn($address);
        $assignment = $tc->createMock(ShippingAssignmentInterface::class);
        $assignment->method('getShipping')->willReturn($shipping);
        // OrderExtensionInterface is generated: with a cold generated/ dir it may lack the method.
        $ext = method_exists(OrderExtensionInterface::class, 'getShippingAssignments')
            ? $tc->createMock(OrderExtensionInterface::class)
            : $tc->getMockBuilder(OrderExtensionInterface::class)->addMethods(['getShippingAssignments'])->getMockForAbstractClass();
        $ext->method('getShippingAssignments')->willReturn([$assignment]);
        $o->method('getExtensionAttributes')->willReturn($ext);

        $history = $tc->createMock(OrderStatusHistoryInterface::class);
        $history->method('getCreatedAt')->willReturn('2026-12-09 17:31:00');
        $history->method('getStatus')->willReturn('pending');
        $history->method('getComment')->willReturn('Customer called about delivery');
        $o->method('getStatusHistories')->willReturn([$history]);

        return $o;
    }

    public function testDefaultOutputIsExactlyTheAllowlist(): void
    {
        $out = self::mapper()->toArray(self::order());

        $this->assertSame(OrderMapper::FIELDS, array_keys($out));
        $this->assertSame(['sku', 'name', 'product_type', 'qty_ordered', 'qty_invoiced', 'qty_shipped', 'qty_refunded', 'qty_canceled', 'price', 'row_total'], array_keys($out['items'][0]));
    }

    public function testNoPiiAnywhereInDefaultOutput(): void
    {
        $out = self::mapper()->toArray(self::order());
        $json = json_encode($out);

        foreach (self::PII_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $out);
        }
        foreach (['Jane', 'Doe', 'jane@example.com', '203.0.113.7', '198.51.100.1', 'leave at door', '4111'] as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
    }

    public function testDatesAreUtcAndStoreLocal(): void
    {
        $out = self::mapper()->toArray(self::order());

        $this->assertSame('2026-12-09T17:30:00+00:00', $out['created_at']);
        $this->assertSame('2026-12-10T00:30:00+07:00', $out['created_at_local']);
        $this->assertSame('default', $out['store_code']);
    }

    public function testSummaryIsASmallerAllowlist(): void
    {
        $out = self::mapper()->toSummary(self::order());

        $this->assertSame(OrderMapper::SUMMARY_FIELDS, array_keys($out));
        $this->assertSame([], array_diff(OrderMapper::SUMMARY_FIELDS, OrderMapper::FIELDS), 'summary ⊂ full allowlist');
        $this->assertStringNotContainsString('jane', strtolower((string)json_encode($out)));
    }

    public function testOnlyParentItemsAndPaymentMethodCode(): void
    {
        $out = self::mapper()->toArray(self::order());

        $this->assertCount(1, $out['items']);
        $this->assertSame('checkmo', $out['payment_method']);
        $this->assertTrue($out['customer_is_guest']);
        $this->assertNull($out['total_paid']);
    }
}
