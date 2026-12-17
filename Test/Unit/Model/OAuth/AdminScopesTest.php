<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\AdminScopes;
use Beehexa\McpServer\Model\OAuth\Grant;
use Beehexa\McpServer\Model\OAuth\Scope;
use Magento\Authorization\Model\Role;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\TestCase;

class AdminScopesTest extends TestCase
{
    /**
     * @param list<string> $allowedResources
     */
    private function scopes(array $allowedResources, bool $active = true, bool $pii = true, ?array $max = null): AdminScopes
    {
        $config = $this->createMock(Config::class);
        $config->method('getOAuthMaxScopes')->willReturn($max ?? Scope::data());
        $config->method('isPiiExposed')->willReturn($pii);
        $acl = $this->createMock(Acl::class);
        $acl->method('isAllowed')->willReturnCallback(
            static fn ($role, $resource): bool => $role === '7' && in_array($resource, $allowedResources, true)
        );
        $builder = $this->createMock(AclBuilder::class);
        $builder->method('getAcl')->willReturn($acl);
        $role = $this->createMock(Role::class);
        $role->method('getId')->willReturn(7);
        $user = $this->createMock(User::class);
        $user->method('load')->willReturnSelf();
        $user->method('getId')->willReturn(42);
        $user->method('getIsActive')->willReturn($active);
        $user->method('getRole')->willReturn($role);
        $user->method('getAclRole')->willReturn(7);
        $factory = $this->createMock(UserFactory::class);
        $factory->method('create')->willReturn($user);

        return new AdminScopes($config, $builder, $factory);
    }

    public function testAllowedFollowsAclAndStorePolicy(): void
    {
        $s = $this->scopes(['Magento_Sales::actions_view', 'Magento_Sales::shipment', 'Magento_Customer::manage', 'Beehexa_McpServer::connect']);
        $this->assertSame(['orders:read', 'shipments:read', 'customers:pii'], $s->allowedFor(42));
        $this->assertTrue($s->mayConnect(42));

        $this->assertSame(['orders:read'], $this->scopes(['Magento_Sales::actions_view', 'Magento_Customer::manage'], pii: false)->allowedFor(42));
        $this->assertSame(['orders:read'], $this->scopes(['Magento_Sales::actions_view', 'Magento_Catalog::products'], max: ['orders:read'])->allowedFor(42));
        $this->assertFalse($this->scopes([])->mayConnect(42));
    }

    public function testInactiveUserHasNothing(): void
    {
        $s = $this->scopes(['Magento_Sales::actions_view', 'Beehexa_McpServer::connect'], active: false);
        $this->assertSame([], $s->allowedFor(42));
        $this->assertFalse($s->mayConnect(42));
    }

    public function testEffectiveIsGrantedCutToCurrentAcl(): void
    {
        $grant = new Grant(1, 42, 'jane', 'c', 'Claude', 'claude', 'https://shop.example', ['orders:read', 'catalog:read', 'offline_access'], null, 'now');
        $s = $this->scopes(['Magento_Sales::actions_view']);
        $this->assertSame(['orders:read', 'offline_access'], $s->effective($grant));
    }
}
