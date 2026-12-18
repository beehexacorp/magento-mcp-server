<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool\SalesDocument;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Input\DateRange;
use Beehexa\McpServer\Model\Output\SalesDocumentMapper;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Beehexa\McpServer\Model\Tool\SalesDocument\DocumentKindInterface;
use Beehexa\McpServer\Model\Tool\SalesDocument\ListDocuments;
use Beehexa\McpServer\Model\Tool\SalesDocument\OrderLookup;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;

class ListDocumentsTest extends TestCase
{
    /** @var list<array{0:string,1:mixed,2:string}> */
    private array $filters = [];
    private int $total = 0;
    /** @var list<object> */
    private array $items = [];
    private ?int $pageSize = null;
    private ?int $currentPage = null;

    /**
     * @param array<int, string> $labels
     * @param list<string>|null $websites
     */
    private function tool(array $labels = [1 => 'open', 2 => 'refunded', 3 => 'canceled'], ?array $websites = null): ListDocuments
    {
        $kind = $this->createMock(DocumentKindInterface::class);
        $kind->method('key')->willReturn('creditmemo');
        $kind->method('plural')->willReturn('creditmemos');
        $kind->method('label')->willReturn('credit memo');
        $kind->method('statusField')->willReturn('state');
        $kind->method('statusLabels')->willReturn($labels);
        $kind->method('getList')->willReturnCallback(function () {
            $r = $this->createMock(SearchResultsInterface::class);
            $r->method('getItems')->willReturn($this->items);
            $r->method('getTotalCount')->willReturn($this->total);
            return $r;
        });

        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnCallback(function ($f, $v, $t = 'eq') use ($builder) {
            $this->filters[] = [$f, $v, $t];
            return $builder;
        });
        $builder->method('addSortOrder')->willReturnSelf();
        $builder->method('setPageSize')->willReturnCallback(function ($s) use ($builder) {
            $this->pageSize = $s;
            return $builder;
        });
        $builder->method('setCurrentPage')->willReturnCallback(function ($p) use ($builder) {
            $this->currentPage = $p;
            return $builder;
        });
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $sort = $this->createMock(SortOrderBuilder::class);
        $sort->method('setField')->willReturnSelf();
        $sort->method('setDescendingDirection')->willReturnSelf();
        $sort->method('create')->willReturn($this->createMock(SortOrder::class));

        $mapper = $this->createMock(SalesDocumentMapper::class);
        $mapper->method('toSummary')->willReturnCallback(static fn ($k, $d) => ['entity_id' => $d->getEntityId()]);
        $orders = $this->createMock(OrderLookup::class);
        $orders->method('byIds')->willReturn([]);

        $w = $this->createMock(WebsiteInterface::class);
        $w->method('getId')->willReturn(1);
        $w->method('getCode')->willReturn('base');
        $w->method('getDefaultGroupId')->willReturn(1);
        $group = $this->createMock(GroupInterface::class);
        $group->method('getDefaultStoreId')->willReturn(1);
        $s = $this->createMock(StoreInterface::class);
        $s->method('getId')->willReturn(1);
        $s->method('getCode')->willReturn('default');
        $s->method('getWebsiteId')->willReturn(1);
        $sm = $this->createMock(StoreManagerInterface::class);
        $sm->method('getWebsites')->willReturn([1 => $w]);
        $sm->method('getStores')->willReturn([1 => $s]);
        $sm->method('getDefaultStoreView')->willReturn($s);
        $sm->method('getGroup')->willReturn($group);
        $tz = $this->createMock(TimezoneInterface::class);
        $tz->method('getConfigTimezone')->willReturn('UTC');
        $context = new RequestContext();
        $context->setToken(new Token(1, 't', '', '2026-12-17 00:00:00', allowedWebsites: $websites));

        return new ListDocuments($kind, $builder, $sort, $mapper, $orders, $tz, new DateRange(), new ScopeGuard($context, $sm));
    }

    public function testStatusIsAnEnumOfTheKindsLabels(): void
    {
        $schema = $this->tool()->getInputSchema();
        $this->assertSame(['open', 'refunded', 'canceled'], $schema['properties']['status']['enum']);
        $this->assertArrayNotHasKey('status', $this->tool([])->getInputSchema()['properties']);
    }

    public function testDefaultWindowStatusAndScopeFilters(): void
    {
        $r = $this->tool(websites: ['base'])->execute(status: 'refunded');

        $this->assertSame(['created_at', 'created_at', 'state', 'store_id'], array_column($this->filters, 0));
        $this->assertSame(2, $this->filters[2][1]); // label → stored value
        $this->assertSame([[1], 'in'], [$this->filters[3][1], $this->filters[3][2]]);
        $this->assertSame(7, $r['days']);
        $this->assertSame('refunded', $r['status']);
        $this->assertSame([], $r['creditmemos']);
    }

    public function testUnknownStatusIsAToolErrorNamingTheKnownOnes(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Known: open, refunded, canceled.');
        $this->tool()->execute(status: 'paid');
    }

    public function testPagingIsCappedAndPastTheEndIsEmpty(): void
    {
        $doc = $this->createMock(CreditmemoInterface::class);
        $doc->method('getEntityId')->willReturn(5);
        $doc->method('getOrderId')->willReturn(40);
        $this->items = [$doc];
        $this->total = 1;

        $r = $this->tool()->execute(page: 1, page_size: 500);
        $this->assertSame(100, $this->pageSize);
        $this->assertSame([['entity_id' => 5]], $r['creditmemos']);

        $r = $this->tool()->execute(page: 2, page_size: 100);
        $this->assertSame(2, $this->currentPage);
        $this->assertSame([], $r['creditmemos']);
        $this->assertSame(1, $r['total_count']);
    }
}
