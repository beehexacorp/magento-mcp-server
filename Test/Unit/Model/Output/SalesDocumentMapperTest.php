<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Output;

use Beehexa\McpServer\Model\Output\SalesDocumentMapper;
use Beehexa\McpServer\Model\Privacy\PiiPolicy;
use Beehexa\McpServer\Model\Tool\SalesDocument\Kind\ShipmentKind;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\ShipmentCommentInterface;
use Magento\Sales\Api\Data\ShipmentInterface;
use Magento\Sales\Api\Data\ShipmentItemInterface;
use Magento\Sales\Api\Data\ShipmentTrackInterface;
use Magento\Sales\Api\OrderAddressRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class SalesDocumentMapperTest extends TestCase
{
    private function mapper(bool $pii): SalesDocumentMapper
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $tz = $this->createMock(TimezoneInterface::class);
        $tz->method('getConfigTimezone')->willReturn('Asia/Ho_Chi_Minh');
        $policy = $this->createMock(PiiPolicy::class);
        $policy->method('isExposed')->willReturn($pii);
        $policy->expects($pii ? $this->once() : $this->never())->method('markReturned');
        $address = $this->createMock(OrderAddressInterface::class);
        $address->method('getFirstname')->willReturn('Fixture');
        $address->method('getCity')->willReturn('Los Angeles');
        $address->method('getTelephone')->willReturn('5550100');
        $addresses = $this->createMock(OrderAddressRepositoryInterface::class);
        $addresses->method('get')->willReturn($address);

        return new SalesDocumentMapper($stores, $tz, $policy, $addresses);
    }

    private function shipment(): ShipmentInterface
    {
        $track = $this->createMock(ShipmentTrackInterface::class);
        $track->method('getCarrierCode')->willReturn('ups');
        $track->method('getTitle')->willReturn('UPS');
        $track->method('getTrackNumber')->willReturn('1Z999');
        $item = $this->createMock(ShipmentItemInterface::class);
        $item->method('getSku')->willReturn('24-WB01');
        $item->method('getName')->willReturn('Voyage Yoga Bag');
        $item->method('getQty')->willReturn(1.0);
        $item->method('getPrice')->willReturn(32.0);
        $comment = $this->createMock(ShipmentCommentInterface::class);
        $comment->method('getCreatedAt')->willReturn('2026-12-07 05:00:00');
        $comment->method('getComment')->willReturn('Left at the door');

        $s = $this->createMock(ShipmentInterface::class);
        $s->method('getEntityId')->willReturn(3);
        $s->method('getIncrementId')->willReturn('000000003');
        $s->method('getOrderId')->willReturn(5);
        $s->method('getStoreId')->willReturn(1);
        $s->method('getCreatedAt')->willReturn('2026-12-07 05:00:00');
        $s->method('getUpdatedAt')->willReturn('2026-12-07 05:00:00');
        $s->method('getTotalQty')->willReturn(1.0);
        $s->method('getTotalWeight')->willReturn(null);
        $s->method('getTracks')->willReturn([$track]);
        $s->method('getItems')->willReturn([$item]);
        $s->method('getComments')->willReturn([$comment]);
        $s->method('getBillingAddressId')->willReturn(9);
        $s->method('getShippingAddressId')->willReturn(10);
        $s->method('getExtensionAttributes')->willReturn(null);

        return $s;
    }

    public function testAllowlistWithoutPii(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getIncrementId')->willReturn('000000005');
        $kind = new ShipmentKind($this->createMock(ShipmentRepositoryInterface::class));

        $out = $this->mapper(false)->toArray($kind, $this->shipment(), $order);

        $this->assertSame(
            ['entity_id', 'increment_id', 'order_id', 'order_increment_id', 'store_id', 'store_code', 'created_at',
                'created_at_local', 'updated_at', 'total_qty', 'total_weight', 'tracks', 'source_code', 'items'],
            array_keys($out)
        );
        $this->assertSame('000000005', $out['order_increment_id']);
        $this->assertSame('2026-12-07T12:00:00+07:00', $out['created_at_local']);
        $this->assertSame([['carrier_code' => 'ups', 'title' => 'UPS', 'track_number' => '1Z999']], $out['tracks']);
        $this->assertSame('24-WB01', $out['items'][0]['sku']);
        $this->assertStringNotContainsString('Los Angeles', json_encode($out));

        $summary = $this->mapper(false)->toSummary($kind, $this->shipment(), null);
        $this->assertArrayNotHasKey('items', $summary);
        $this->assertNull($summary['order_increment_id']);
    }

    public function testPiiAddsAddressesAndComments(): void
    {
        $kind = new ShipmentKind($this->createMock(ShipmentRepositoryInterface::class));
        $out = $this->mapper(true)->toArray($kind, $this->shipment(), null);

        $this->assertSame('Los Angeles', $out['shipping_address']['city']);
        $this->assertSame('Fixture', $out['billing_address']['firstname']);
        $this->assertSame([['created_at' => '2026-12-07T05:00:00+00:00', 'comment' => 'Left at the door']], $out['comments']);
    }
}
