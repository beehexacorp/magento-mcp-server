<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool;

use Beehexa\McpServer\Model\Tool\FindProduct;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductSearchResultsInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\MockObject\MockObject;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Store\Model\StoreManagerInterface;
use Beehexa\McpServer\Test\Unit\Helper\TestContext;
use PHPUnit\Framework\TestCase;

class FindProductTest extends TestCase
{
    private ProductRepositoryInterface&MockObject $repository;
    private SearchCriteriaBuilder&MockObject $criteriaBuilder;

    /** @var list<array{0: string, 1: mixed, 2: string}> */
    private array $filters = [];
    private ?int $pageSize = null;
    private ?int $currentPage = null;
    /** @var list<ProductInterface> */
    private array $listItems = [];
    private int $listTotal = 0;

    protected function setUp(): void
    {
        $this->filters = [];
        $this->repository = $this->createMock(ProductRepositoryInterface::class);
        $this->criteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);

        $this->criteriaBuilder->method('addFilter')->willReturnCallback(function ($field, $value, $type = 'eq') {
            $this->filters[] = [$field, $value, $type];
            return $this->criteriaBuilder;
        });
        $this->criteriaBuilder->method('setPageSize')->willReturnCallback(function ($size) {
            $this->pageSize = $size;
            return $this->criteriaBuilder;
        });
        $this->criteriaBuilder->method('setCurrentPage')->willReturnCallback(function ($page) {
            $this->currentPage = $page;
            return $this->criteriaBuilder;
        });
        $this->criteriaBuilder->method('addSortOrder')->willReturnSelf();
        $this->criteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $this->repository->method('get')->willReturnCallback(function (string $sku) {
            if ($sku === '24-MB01') {
                return $this->product('24-MB01', 'Joust Duffle Bag');
            }
            throw new NoSuchEntityException(__('nope'));
        });
        $this->repository->method('getList')->willReturnCallback(function () {
            $results = $this->createMock(ProductSearchResultsInterface::class);
            $results->method('getItems')->willReturn($this->listItems);
            $results->method('getTotalCount')->willReturn($this->listTotal);
            return $results;
        });
    }

    private function tool(): FindProduct
    {
        $sortOrder = $this->createMock(SortOrder::class);
        $sortBuilder = $this->createMock(SortOrderBuilder::class);
        $sortBuilder->method('setField')->willReturnSelf();
        $sortBuilder->method('setAscendingDirection')->willReturnSelf();
        $sortBuilder->method('create')->willReturn($sortOrder);

        return new FindProduct(
            $this->repository,
            $this->criteriaBuilder,
            $sortBuilder,
            new ScopeGuard(TestContext::unrestricted(), $this->createMock(StoreManagerInterface::class))
        );
    }

    private function product(string $sku, string $name): ProductInterface
    {
        $p = $this->createMock(ProductInterface::class);
        $p->method('getId')->willReturn(1);
        $p->method('getSku')->willReturn($sku);
        $p->method('getName')->willReturn($name);
        $p->method('getTypeId')->willReturn('simple');
        $p->method('getStatus')->willReturn(1);
        $p->method('getVisibility')->willReturn(4);
        $p->method('getPrice')->willReturn(34.0);
        return $p;
    }

    public function testAutoReturnsExactSkuMatchWithoutListing(): void
    {
        $this->repository->expects($this->never())->method('getList');

        $r = $this->tool()->execute('24-MB01');

        $this->assertSame(1, $r['total_count']);
        $this->assertSame('24-MB01', $r['items'][0]['sku']);
        $this->assertSame('sku_exact', $r['matched_by']);
    }

    public function testAutoFallsBackToNameContains(): void
    {
        $this->listItems = [$this->product('24-MB01', 'Joust Duffle Bag')];
        $this->listTotal = 1;

        $r = $this->tool()->execute('Duffle');

        $this->assertSame([['name', '%Duffle%', 'like'], ['beehexa_mcp_any_stock', 1, 'eq']], $this->filters);
        $this->assertSame('name_contains', $r['matched_by']);
        $this->assertSame('Joust Duffle Bag', $r['items'][0]['name']);
    }

    public function testBySkuUsesSkuContains(): void
    {
        $this->tool()->execute('MB0', 'sku');
        $this->assertSame([['sku', '%MB0%', 'like'], ['beehexa_mcp_any_stock', 1, 'eq']], $this->filters);
    }

    public function testPageSizeIsCappedAt100AndPageAtLeast1(): void
    {
        $r = $this->tool()->execute('bag', 'name', 500, 0);

        $this->assertSame(100, $this->pageSize);
        $this->assertSame(1, $this->currentPage);
        $this->assertSame(100, $r['page_size']);
    }

    public function testNoMatchIsEmptyListNotError(): void
    {
        $r = $this->tool()->execute('zzz-nothing');

        $this->assertSame([], $r['items']);
        $this->assertSame(0, $r['total_count']);
    }

    public function testLikeWildcardsInQueryAreEscaped(): void
    {
        $this->tool()->execute('50%_off', 'name');
        $this->assertSame('%50\\%\\_off%', $this->filters[0][1]);
    }

    public function testOutputIsAllowlisted(): void
    {
        $r = $this->tool()->execute('24-MB01');
        $this->assertSame(
            ['id', 'sku', 'name', 'type', 'status', 'visibility', 'price'],
            array_keys($r['items'][0])
        );
        $this->assertSame('enabled', $r['items'][0]['status']);
        $this->assertSame('catalog_search', $r['items'][0]['visibility']);
    }

    public function testBlankQueryOrBadModeIsToolError(): void
    {
        try {
            $this->tool()->execute('  ');
            $this->fail('blank query accepted');
        } catch (ToolCallException) {
        }
        $this->expectException(ToolCallException::class);
        $this->tool()->execute('bag', 'description');
    }
}
