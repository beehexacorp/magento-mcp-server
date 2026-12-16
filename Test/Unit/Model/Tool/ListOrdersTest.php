<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool;

use Beehexa\McpServer\Model\Input\DateRange;
use Beehexa\McpServer\Model\Output\OrderMapper;
use Beehexa\McpServer\Model\Tool\ListOrders;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Store\Api\Data\WebsiteInterface;
use Beehexa\McpServer\Test\Unit\Helper\TestContext;
use PHPUnit\Framework\TestCase;

class ListOrdersTest extends TestCase
{
    /** @var list<array{0:string,1:mixed,2:string}> */
    private array $filters = [];
    private ?int $pageSize = null;
    private ?int $page = null;

    private function tool(int $total = 0): ListOrders
    {
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnCallback(function ($f, $v, $c = 'eq') use ($builder) {
            $this->filters[] = [$f, $v, $c];
            return $builder;
        });
        $builder->method('setPageSize')->willReturnCallback(function ($s) use ($builder) {
            $this->pageSize = $s;
            return $builder;
        });
        $builder->method('setCurrentPage')->willReturnCallback(function ($p) use ($builder) {
            $this->page = $p;
            return $builder;
        });
        $builder->method('addSortOrder')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $sort = $this->createMock(SortOrderBuilder::class);
        $sort->method('setField')->willReturnSelf();
        $sort->method('setDescendingDirection')->willReturnSelf();
        $sort->method('create')->willReturn($this->createMock(SortOrder::class));

        $repo = $this->createMock(OrderRepositoryInterface::class);
        $repo->method('getList')->willReturnCallback(function () use ($total) {
            $r = $this->createMock(OrderSearchResultInterface::class);
            $r->method('getItems')->willReturn([$this->createMock(OrderInterface::class)]);
            $r->method('getTotalCount')->willReturn($total);
            return $r;
        });

        $mapper = $this->createMock(OrderMapper::class);
        $mapper->method('toSummary')->willReturn(['increment_id' => '1']);

        $default = $this->createMock(StoreInterface::class);
        $default->method('getId')->willReturn(1);
        $default->method('getCode')->willReturn('default');
        $default->method('getWebsiteId')->willReturn(1);
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getId')->willReturn(1);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getWebsites')->willReturn([1 => $website]);
        $stores->method('getStores')->willReturn([1 => $default]);
        $stores->method('getDefaultStoreView')->willReturn($default);

        $tz = $this->createMock(TimezoneInterface::class);
        $tz->method('getConfigTimezone')->willReturn('UTC');

        return new ListOrders($repo, $builder, $sort, $mapper, $tz, new DateRange(), new ScopeGuard(TestContext::unrestricted(), $stores));
    }

    public function testDefaultWindowIsBoundedAndFiltersOnCreatedAt(): void
    {
        $r = $this->tool(1)->execute();

        $this->assertSame(7, $r['days']);
        $createdAt = array_values(array_filter($this->filters, static fn ($f) => $f[0] === 'created_at'));
        $this->assertSame(['gteq', 'lt'], array_column($createdAt, 2), 'half-open [from, to) on created_at');
        $this->assertSame(20, $this->pageSize);
        $this->assertSame(1, $this->page);
    }

    public function testStatusAndStoreFilters(): void
    {
        $this->tool()->execute(status: 'pending', store: 'default');

        $this->assertContains(['status', 'pending', 'eq'], $this->filters);
        $this->assertContains(['store_id', 1, 'eq'], $this->filters);
    }

    public function testPageSizeOver100IsClampedWhenCalledDirectly(): void
    {
        $r = $this->tool()->execute(page_size: 1000, page: 0);

        $this->assertSame(100, $this->pageSize);
        $this->assertSame(1, $this->page);
        $this->assertSame(100, $r['page_size']);
    }

    public function testRangeOver90DaysIsToolError(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tool()->execute(date_from: '2026-01-01', date_to: '2026-12-01');
    }

    public function testUnknownStoreIsToolError(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tool()->execute(store: 'nope');
    }
}
