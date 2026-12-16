<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool;

use Beehexa\McpServer\Model\Output\OrderMapper;
use Beehexa\McpServer\Model\Tool\GetOrder;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\MockObject\MockObject;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Store\Api\Data\WebsiteInterface;
use Beehexa\McpServer\Test\Unit\Helper\TestContext;
use PHPUnit\Framework\TestCase;

class GetOrderTest extends TestCase
{
    private OrderRepositoryInterface&MockObject $orders;
    /** @var list<array{0:string,1:mixed}> */
    private array $filters = [];
    /** @var list<OrderInterface> */
    private array $listResult = [];

    protected function setUp(): void
    {
        $this->filters = [];
        $this->orders = $this->createMock(OrderRepositoryInterface::class);
        $this->orders->method('get')->willReturnCallback(function (int $id) {
            if ($id === 3) {
                return $this->order(3, 1);
            }
            throw new NoSuchEntityException(__('nope'));
        });
        $this->orders->method('getList')->willReturnCallback(function () {
            $r = $this->createMock(OrderSearchResultInterface::class);
            $r->method('getItems')->willReturn($this->listResult);
            return $r;
        });
    }

    private function order(int $id, int $storeId): OrderInterface
    {
        $o = $this->createMock(OrderInterface::class);
        $o->method('getEntityId')->willReturn($id);
        $o->method('getStoreId')->willReturn($storeId);
        return $o;
    }

    private function tool(): GetOrder
    {
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnCallback(function ($field, $value) use ($builder) {
            $this->filters[] = [$field, $value];
            return $builder;
        });
        $builder->method('setPageSize')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $mapper = $this->createMock(OrderMapper::class);
        $mapper->method('toArray')->willReturnCallback(
            static fn (OrderInterface $o): array => ['entity_id' => $o->getEntityId(), 'store_id' => $o->getStoreId()]
        );

        $default = $this->createMock(StoreInterface::class);
        $default->method('getId')->willReturn(1);
        $default->method('getCode')->willReturn('default');
        $second = $this->createMock(StoreInterface::class);
        $second->method('getId')->willReturn(2);
        $second->method('getCode')->willReturn('mcp_second');
        $default->method('getWebsiteId')->willReturn(1);
        $second->method('getWebsiteId')->willReturn(1);
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getId')->willReturn(1);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn([1 => $website]);
        $stores->method('getStores')->willReturn([1 => $default, 2 => $second]);

        return new GetOrder($this->orders, $builder, $mapper, new ScopeGuard(TestContext::unrestricted(), $stores));
    }

    public function testByEntityId(): void
    {
        $r = $this->tool()->execute(entity_id: 3);

        $this->assertSame(1, $r['count']);
        $this->assertSame(3, $r['orders'][0]['entity_id']);
    }

    public function testUnknownEntityIdIsToolError(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No order with entity_id 999');
        $this->tool()->execute(entity_id: 999);
    }

    public function testEntityIdInOtherStoreIsNotFound(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tool()->execute(entity_id: 3, store: 'mcp_second');
    }

    public function testIncrementIdAmbiguousAcrossStoresReturnsAllWithNote(): void
    {
        $this->listResult = [$this->order(3, 1), $this->order(8, 2)];

        $r = $this->tool()->execute(increment_id: '000000003');

        $this->assertSame([['increment_id', '000000003']], $this->filters);
        $this->assertSame(2, $r['count']);
        $this->assertStringContainsString('store', $r['note']);
    }

    public function testIncrementIdWithStoreFiltersByStoreId(): void
    {
        $this->listResult = [$this->order(8, 2)];

        $r = $this->tool()->execute(increment_id: '000000003', store: 'mcp_second');

        $this->assertSame([['increment_id', '000000003'], ['store_id', 2]], $this->filters);
        $this->assertSame(1, $r['count']);
        $this->assertArrayNotHasKey('note', $r);
    }

    public function testUnknownIncrementIdIsToolError(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No order with increment_id "X1"');
        $this->tool()->execute(increment_id: 'X1');
    }

    public function testUnknownStoreCodeIsToolError(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('mcp_second');
        $this->tool()->execute(increment_id: '000000003', store: 'nope');
    }

    public function testNeedsExactlyOneIdentifier(): void
    {
        try {
            $this->tool()->execute();
            $this->fail('no identifier accepted');
        } catch (ToolCallException) {
        }
        $this->expectException(ToolCallException::class);
        $this->tool()->execute(increment_id: '1', entity_id: 1);
    }
}
