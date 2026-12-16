<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Scope;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Scope\ScopeGuard;
use Magento\Catalog\Model\Product;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;

class ScopeGuardTest extends TestCase
{
    /**
     * Two websites: base (id 1, store views default=1, fr=3) and b2b (id 2, store view b2b_en=2).
     *
     * @param list<string>|null $websites token restriction
     */
    private function guard(?array $websites, bool $withToken = true): ScopeGuard
    {
        $sm = $this->createMock(StoreManagerInterface::class);
        $sm->method('getWebsites')->willReturn([
            2 => $this->website(2, 'b2b', 20),
            1 => $this->website(1, 'base', 10),
        ]);
        $sm->method('getStores')->willReturn([
            1 => $this->store(1, 'default', 1),
            2 => $this->store(2, 'b2b_en', 2),
            3 => $this->store(3, 'fr', 1),
        ]);
        $sm->method('getDefaultStoreView')->willReturn($this->store(1, 'default', 1));
        $sm->method('getGroup')->willReturnCallback(function (int $groupId) {
            $group = $this->createMock(GroupInterface::class);
            $group->method('getDefaultStoreId')->willReturn($groupId === 20 ? 2 : 1);

            return $group;
        });

        $context = new RequestContext();
        if ($withToken) {
            $context->setToken(new Token(1, 't', '', '2026-12-16 00:00:00', allowedWebsites: $websites));
        }

        return new ScopeGuard($context, $sm);
    }

    public function testNoTokenSeesNothing(): void
    {
        $guard = $this->guard(null, false);

        $this->assertTrue($guard->isRestricted());
        $this->assertSame([], $guard->websiteCodes());
        $this->assertSame([], $guard->storeIdsFilter());
        $this->assertFalse($guard->isStoreAllowed(1));
    }

    public function testUnrestrictedSeesEverything(): void
    {
        foreach ([$this->guard(null)] as $guard) {
            $this->assertFalse($guard->isRestricted());
            $this->assertSame(['base', 'b2b'], $guard->websiteCodes());
            $this->assertNull($guard->storeIdsFilter());
            $this->assertTrue($guard->isStoreAllowed(2));
            $this->assertSame(2, $guard->storeIdByCode('b2b_en'));
            $this->assertSame(1, $guard->defaultStoreId());
        }
    }

    public function testRestrictedToOneWebsite(): void
    {
        $guard = $this->guard(['b2b']);

        $this->assertTrue($guard->isRestricted());
        $this->assertSame(['b2b'], $guard->websiteCodes());
        $this->assertSame([2], $guard->storeIdsFilter());
        $this->assertTrue($guard->isStoreAllowed(2));
        $this->assertFalse($guard->isStoreAllowed(1));
        $this->assertSame(2, $guard->defaultStoreId());
    }

    public function testOutOfScopeStoreCodeLooksUnknownAndKnownListIsScoped(): void
    {
        try {
            $this->guard(['b2b'])->storeIdByCode('default');
            $this->fail('expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertSame('Unknown store view code "default". Known: b2b_en.', $e->getMessage());
        }
    }

    public function testOutOfScopeWebsiteCodeLooksUnknown(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Unknown website code "base". Known: b2b.');
        $this->guard(['b2b'])->assertWebsiteCode('base');
    }

    public function testDeletedWebsiteFailsClosed(): void
    {
        $guard = $this->guard(['gone']);

        $this->assertSame([], $guard->websiteCodes());
        $this->assertSame([], $guard->storeIdsFilter());
        $this->assertFalse($guard->isStoreAllowed(1));
    }

    public function testAlignCurrentStoreSwitchesOutOfScopeStore(): void
    {
        $sm = $this->storeManagerWithCurrent(1);
        $sm->expects($this->once())->method('setCurrentStore')->with(2);
        $this->guardWith($sm, ['b2b'])->alignCurrentStore();
    }

    public function testAlignCurrentStoreKeepsInScopeOrUnrestricted(): void
    {
        $sm = $this->storeManagerWithCurrent(3); // fr, website base
        $sm->expects($this->never())->method('setCurrentStore');
        $this->guardWith($sm, ['base'])->alignCurrentStore();
        $this->guardWith($sm, null)->alignCurrentStore();
    }

    public function testProductScope(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getWebsiteIds')->willReturn(['1']);

        $this->assertTrue($this->guard(null)->isProductInScope($product));
        $this->assertTrue($this->guard(['base'])->isProductInScope($product));
        $this->assertFalse($this->guard(['b2b'])->isProductInScope($product));
    }

    private function storeManagerWithCurrent(int $currentStoreId): StoreManagerInterface
    {
        $sm = $this->createMock(StoreManagerInterface::class);
        $sm->method('getWebsites')->willReturn([1 => $this->website(1, 'base', 10), 2 => $this->website(2, 'b2b', 20)]);
        $sm->method('getStores')->willReturn([
            1 => $this->store(1, 'default', 1),
            2 => $this->store(2, 'b2b_en', 2),
            3 => $this->store(3, 'fr', 1),
        ]);
        $sm->method('getStore')->willReturn($this->store($currentStoreId, 'x', 0));
        $sm->method('getGroup')->willReturnCallback(function (int $groupId) {
            $group = $this->createMock(GroupInterface::class);
            $group->method('getDefaultStoreId')->willReturn($groupId === 20 ? 2 : 1);

            return $group;
        });

        return $sm;
    }

    /**
     * @param list<string>|null $websites
     */
    private function guardWith(StoreManagerInterface $sm, ?array $websites): ScopeGuard
    {
        $context = new RequestContext();
        $context->setToken(new Token(1, 't', '', '2026-12-16 00:00:00', allowedWebsites: $websites));

        return new ScopeGuard($context, $sm);
    }

    private function website(int $id, string $code, int $groupId): WebsiteInterface
    {
        $w = $this->createMock(WebsiteInterface::class);
        $w->method('getId')->willReturn($id);
        $w->method('getCode')->willReturn($code);
        $w->method('getDefaultGroupId')->willReturn($groupId);

        return $w;
    }

    private function store(int $id, string $code, int $websiteId): StoreInterface
    {
        $s = $this->createMock(StoreInterface::class);
        $s->method('getId')->willReturn($id);
        $s->method('getCode')->willReturn($code);
        $s->method('getWebsiteId')->willReturn($websiteId);

        return $s;
    }
}
