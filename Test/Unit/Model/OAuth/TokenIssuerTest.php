<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\AdminScopes;
use Beehexa\McpServer\Model\OAuth\Grant;
use Beehexa\McpServer\Model\OAuth\RefreshTokenRepository;
use Beehexa\McpServer\Model\OAuth\TokenIssuer;
use PHPUnit\Framework\TestCase;

class TokenIssuerTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $created = [];

    private function issuer(array $effective, bool $mayConnect = true): TokenIssuer
    {
        $tokens = $this->createMock(TokenRepository::class);
        $tokens->method('createForGrant')->willReturnCallback(function (...$args) {
            $this->created = $args;
            return [new Token(9, 'x', '', 'now', kind: Token::KIND_OAUTH, grantId: $args[0]), 'bhxmcp_at_raw'];
        });
        $refresh = $this->createMock(RefreshTokenRepository::class);
        $refresh->method('issue')->willReturn('bhxmcp_rt_raw');
        $scopes = $this->createMock(AdminScopes::class);
        $scopes->method('mayConnect')->willReturn($mayConnect);
        $scopes->method('effective')->willReturn($effective);
        $config = $this->createMock(Config::class);
        $config->method('getOAuthRefreshTokenDays')->willReturn(30);

        return new TokenIssuer($tokens, $refresh, $scopes, $config);
    }

    public function testAccessTokenRestrictedByScopesAndWebsites(): void
    {
        $grant = new Grant(5, 42, 'jane', 'c', 'Claude', 'claude', 'https://shop.example', ['orders:read', 'inventory:read', 'customers:pii', 'offline_access'], ['b2b'], 'now');
        $r = $this->issuer(['orders:read', 'inventory:read', 'customers:pii', 'offline_access'])->issue($grant);

        $this->assertSame('bhxmcp_at_raw', $r['access_token']);
        $this->assertSame('bhxmcp_rt_raw', $r['refresh_token']);
        $this->assertSame(3600, $r['expires_in']);
        $this->assertSame('orders:read inventory:read customers:pii offline_access', $r['scope']);
        [$grantId, $name, $scopes, $tools, $websites, $pii, $ttl] = $this->created;
        $this->assertSame(5, $grantId);
        $this->assertSame(['get_inventory', 'list_low_stock', 'get_order', 'list_orders'], array_values(array_intersect(['get_inventory', 'list_low_stock', 'get_order', 'list_orders'], $tools)));
        $this->assertSame(['b2b'], $websites);
        $this->assertTrue($pii);
    }

    public function testNoRefreshWithoutOfflineAccessAndNoPiiWhenCut(): void
    {
        $grant = new Grant(5, 42, 'jane', 'c', 'Claude', 'claude', 'https://shop.example', ['orders:read', 'customers:pii'], null, 'now');
        $r = $this->issuer(['orders:read'])->issue($grant);
        $this->assertArrayNotHasKey('refresh_token', $r);
        $this->assertFalse($this->created[5]);
        $this->assertSame(['get_order', 'list_orders'], $this->created[3]);
    }

    public function testUserWhoMayNoLongerConnectGetsNothing(): void
    {
        $grant = new Grant(5, 42, 'jane', 'c', 'Claude', 'claude', 'https://shop.example', ['orders:read'], null, 'now');
        $this->assertNull($this->issuer(['orders:read'], false)->issue($grant));
    }
}
