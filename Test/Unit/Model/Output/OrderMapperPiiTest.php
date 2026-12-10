<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Output;

use Beehexa\McpServer\Model\Output\OrderMapper;
use PHPUnit\Framework\TestCase;

class OrderMapperPiiTest extends TestCase
{
    public function testDefaultOutputHasNoPiiEvenThoughOrderCarriesIt(): void
    {
        $out = OrderMapperTest::mapper(false)->toArray(OrderMapperTest::order());
        $json = (string)json_encode($out);

        $this->assertSame(OrderMapper::FIELDS, array_keys($out));
        foreach (['Jane', 'Doe', 'jane@example.com', '5550100', 'Test Street', 'Los Angeles', '90001', 'Customer called'] as $pii) {
            $this->assertStringNotContainsString($pii, $json, "leaked: $pii");
        }
    }

    public function testExposePiiAddsContactAddressesAndHistory(): void
    {
        $out = OrderMapperTest::mapper(true)->toArray(OrderMapperTest::order());

        $this->assertSame(array_merge(OrderMapper::FIELDS, OrderMapper::PII_FIELDS), array_keys($out));
        $this->assertSame(['firstname' => 'Jane', 'lastname' => 'Doe', 'email' => 'jane@example.com', 'telephone' => '5550100'], $out['customer']);
        $this->assertSame('Los Angeles', $out['billing_address']['city']);
        $this->assertSame(['1 Test Street'], $out['shipping_address']['street']);
        $this->assertSame('Customer called about delivery', $out['status_history'][0]['comment']);
    }

    public function testNeverExposedEvenWithPiiOn(): void
    {
        $json = (string)json_encode(OrderMapperTest::mapper(true)->toArray(OrderMapperTest::order()));

        foreach (['203.0.113.7', '198.51.100.1', '4111', 'remote_ip', 'x_forwarded_for', 'additional_information'] as $never) {
            $this->assertStringNotContainsString($never, $json, "must never appear: $never");
        }
    }

    public function testSummaryAddsOnlyNameAndEmailWhenPiiOn(): void
    {
        $off = OrderMapperTest::mapper(false)->toSummary(OrderMapperTest::order());
        $on = OrderMapperTest::mapper(true)->toSummary(OrderMapperTest::order());

        $this->assertArrayNotHasKey('customer_name', $off);
        $this->assertSame('Jane Doe', $on['customer_name']);
        $this->assertSame('jane@example.com', $on['customer_email']);
        $this->assertArrayNotHasKey('billing_address', $on);
    }
}
