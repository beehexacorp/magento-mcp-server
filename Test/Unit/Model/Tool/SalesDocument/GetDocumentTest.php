<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool\SalesDocument;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Output\SalesDocumentMapper;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Beehexa\McpServer\Model\Tool\SalesDocument\DocumentKindInterface;
use Beehexa\McpServer\Model\Tool\SalesDocument\GetDocument;
use Beehexa\McpServer\Model\Tool\SalesDocument\OrderLookup;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class GetDocumentTest extends TestCase
{
    /** @var list<array{0:string,1:mixed,2:string}> */
    private array $filters = [];
    /** @var list<object> */
    private array $listResult = [];
    private DocumentKindInterface&MockObject $kind;
    private OrderLookup&MockObject $orders;

    protected function setUp(): void
    {
        $this->filters = [];
        $this->kind = $this->createMock(DocumentKindInterface::class);
        $this->kind->method('key')->willReturn('invoice');
        $this->kind->method('plural')->willReturn('invoices');
        $this->kind->method('label')->willReturn('invoice');
        $this->kind->method('get')->willReturnCallback(function (int $id) {
            if ($id === 7) {
                return $this->doc(7, 1, 40);
            }
            if ($id === 8) {
                return $this->doc(8, 2, 41); // store 2 = other website
            }
            throw new NoSuchEntityException(__('nope'));
        });
        $this->kind->method('getList')->willReturnCallback(function () {
            $r = $this->createMock(SearchResultsInterface::class);
            $r->method('getItems')->willReturn($this->listResult);
            return $r;
        });
        $this->orders = $this->createMock(OrderLookup::class);
        $this->orders->method('byIds')->willReturn([]);
    }

    private function doc(int $id, int $storeId, int $orderId): InvoiceInterface
    {
        $d = $this->createMock(InvoiceInterface::class);
        $d->method('getEntityId')->willReturn($id);
        $d->method('getStoreId')->willReturn($storeId);
        $d->method('getOrderId')->willReturn($orderId);
        return $d;
    }

    /**
     * @param list<string>|null $websites
     */
    private function tool(?array $websites = null): GetDocument
    {
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnCallback(function ($f, $v, $t = 'eq') use ($builder) {
            $this->filters[] = [$f, $v, $t];
            return $builder;
        });
        $builder->method('setPageSize')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $mapper = $this->createMock(SalesDocumentMapper::class);
        $mapper->method('toArray')->willReturnCallback(static fn ($k, $d) => ['entity_id' => $d->getEntityId()]);

        $w1 = $this->createMock(WebsiteInterface::class);
        $w1->method('getId')->willReturn(1);
        $w1->method('getCode')->willReturn('base');
        $w2 = $this->createMock(WebsiteInterface::class);
        $w2->method('getId')->willReturn(2);
        $w2->method('getCode')->willReturn('b2b');
        $s1 = $this->createMock(StoreInterface::class);
        $s1->method('getId')->willReturn(1);
        $s1->method('getCode')->willReturn('default');
        $s1->method('getWebsiteId')->willReturn(1);
        $s2 = $this->createMock(StoreInterface::class);
        $s2->method('getId')->willReturn(2);
        $s2->method('getCode')->willReturn('b2b_en');
        $s2->method('getWebsiteId')->willReturn(2);
        $sm = $this->createMock(StoreManagerInterface::class);
        $sm->method('getWebsites')->willReturn([1 => $w1, 2 => $w2]);
        $sm->method('getStores')->willReturn([1 => $s1, 2 => $s2]);
        $context = new RequestContext();
        $context->setToken(new Token(1, 't', '', '2026-12-17 00:00:00', allowedWebsites: $websites));

        return new GetDocument($this->kind, $builder, $mapper, $this->orders, new ScopeGuard($context, $sm));
    }

    public function testNameAndSchemaFollowTheKind(): void
    {
        $tool = $this->tool();
        $this->assertSame('get_invoice', $tool->getName());
        $this->assertSame(
            ['increment_id', 'entity_id', 'order_increment_id', 'order_id', 'store'],
            array_keys($tool->getInputSchema()['properties'])
        );
    }

    public function testByEntityId(): void
    {
        $r = $this->tool()->execute(entity_id: 7);
        $this->assertSame(['count' => 1, 'invoices' => [['entity_id' => 7]]], $r);
    }

    public function testEntityIdOutsideTokenWebsitesIsNotFound(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No invoice with entity_id 8.');
        $this->tool(['base'])->execute(entity_id: 8);
    }

    public function testEntityIdInAnotherStoreViewThanRequestedIsNotFound(): void
    {
        $this->expectException(ToolCallException::class);
        $this->tool()->execute(entity_id: 7, store: 'b2b_en');
    }

    public function testByIncrementIdFiltersByStoreAndScope(): void
    {
        $this->listResult = [$this->doc(7, 1, 40)];
        $this->tool(['base'])->execute(increment_id: '000000003');
        $this->assertSame([['increment_id', '000000003', 'eq'], ['store_id', [1], 'in']], $this->filters);

        $this->filters = [];
        $this->tool()->execute(increment_id: '000000003', store: 'default');
        $this->assertSame([['increment_id', '000000003', 'eq'], ['store_id', 1, 'eq']], $this->filters);
    }

    public function testByOrderNumberUsesOrderLookupAndReportsMisses(): void
    {
        $this->orders->method('idsByIncrementId')->willReturnCallback(static fn (string $inc) => $inc === '000000004' ? [40, 41] : []);
        $this->listResult = [$this->doc(7, 1, 40), $this->doc(9, 1, 41)];
        $r = $this->tool()->execute(order_increment_id: '000000004');
        $this->assertSame(2, $r['count']);
        $this->assertSame([['order_id', [40, 41], 'in']], $this->filters);

        $this->listResult = [];
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No invoice for order "000000009".');
        $this->tool()->execute(order_increment_id: '000000009');
    }

    public function testExactlyOneIdentifierRequired(): void
    {
        foreach ([[], ['entity_id' => 7, 'order_id' => 40], ['increment_id' => '  ']] as $args) {
            try {
                $this->tool()->execute(...$args);
                $this->fail('accepted ' . json_encode($args));
            } catch (ToolCallException $e) {
                $this->assertStringContainsString('exactly one', $e->getMessage());
            }
        }
    }

    public function testSeveralStoreViewMatchesGetANote(): void
    {
        $this->listResult = [$this->doc(7, 1, 40), $this->doc(8, 2, 41)];
        $r = $this->tool()->execute(increment_id: '000000003');
        $this->assertSame(2, $r['count']);
        $this->assertStringContainsString('store', $r['note']);
    }
}
