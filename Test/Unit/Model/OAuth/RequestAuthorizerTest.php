<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\OAuth\AdminScopes;
use Beehexa\McpServer\Model\OAuth\Grant;
use Beehexa\McpServer\Model\OAuth\GrantRepository;
use Beehexa\McpServer\Model\OAuth\RequestAuthorizer;
use PHPUnit\Framework\TestCase;

class RequestAuthorizerTest extends TestCase
{
    private int $revoked = 0;

    private function authorizer(?Grant $grant, bool $mayConnect, array $effective): RequestAuthorizer
    {
        $grants = $this->createMock(GrantRepository::class);
        $grants->method('get')->willReturn($grant);
        $grants->method('revoke')->willReturnCallback(function () {
            $this->revoked++;
            return true;
        });
        $scopes = $this->createMock(AdminScopes::class);
        $scopes->method('mayConnect')->willReturn($mayConnect);
        $scopes->method('effective')->willReturn($effective);

        return new RequestAuthorizer($grants, $scopes, new RequestContext());
    }

    private function grant(?string $revokedAt = null): Grant
    {
        return new Grant(5, 42, 'jane', 'c', 'Claude', 'claude', 'https://shop.example', ['orders:read', 'inventory:read', 'customers:pii'], null, 'now', null, $revokedAt);
    }

    private function oauthToken(): Token
    {
        return new Token(9, 'Claude — jane', '', 'now', allowedTools: ['get_order', 'list_orders', 'get_inventory', 'list_low_stock'], allowPii: true,
            kind: Token::KIND_OAUTH, grantId: 5, scopes: ['orders:read', 'inventory:read', 'customers:pii']);
    }

    public function testStaticTokenPassesThrough(): void
    {
        $token = new Token(1, 'static', '', 'now', allowPii: true);
        $this->assertSame($token, $this->authorizer(null, false, [])->apply($token));
    }

    public function testScopesCutToCurrentAcl(): void
    {
        $out = $this->authorizer($this->grant(), true, ['orders:read'])->apply($this->oauthToken());
        $this->assertSame(['get_order', 'list_orders'], $out->allowedTools);
        $this->assertFalse($out->allowPii);
        $this->assertSame(['orders:read'], $out->scopes);
        $this->assertSame(9, $out->id);
    }

    public function testRevokedGrantOrMissingGrantRefuses(): void
    {
        $this->assertNull($this->authorizer($this->grant('2026-12-17 00:00:00'), true, ['orders:read'])->apply($this->oauthToken()));
        $this->assertNull($this->authorizer(null, true, ['orders:read'])->apply($this->oauthToken()));
    }

    public function testUserWhoMayNoLongerConnectIsRefusedAndTheGrantRevoked(): void
    {
        $this->assertNull($this->authorizer($this->grant(), false, [])->apply($this->oauthToken()));
        $this->assertSame(1, $this->revoked);
    }
}
