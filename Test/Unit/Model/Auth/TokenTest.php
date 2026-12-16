<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Auth;

use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Auth\TokenRepository;
use PHPUnit\Framework\TestCase;

class TokenTest extends TestCase
{
    private const NOW = 1797400000; // 2026-12-16 ~ UTC

    public function testFromRowDecodesRestrictions(): void
    {
        $token = Token::fromRow([
            'token_id' => '3', 'name' => 'Bot', 'token_hint' => 'ab12', 'created_at' => '2026-12-01 10:00:00',
            'expires_at' => null, 'last_used_at' => '', 'revoked_at' => null,
            'allowed_tools' => '["get_inventory","find_product"]', 'allowed_websites' => null,
            'allow_pii' => '1', 'rate_limit' => '30',
        ]);

        $this->assertSame(3, $token->id);
        $this->assertNull($token->lastUsedAt);
        $this->assertSame(['get_inventory', 'find_product'], $token->allowedTools);
        $this->assertNull($token->allowedWebsites);
        $this->assertTrue($token->allowPii);
        $this->assertSame(30, $token->rateLimit);
    }

    public function testCorruptRestrictionFailsClosed(): void
    {
        $token = Token::fromRow(['token_id' => 1, 'name' => 'x', 'created_at' => 'now', 'allowed_tools' => '{oops']);

        $this->assertSame([], $token->allowedTools);
    }

    /**
     * @dataProvider statuses
     */
    public function testStatus(?string $expiresAt, ?string $revokedAt, string $expected): void
    {
        $token = new Token(1, 'x', '', '2026-01-01 00:00:00', $expiresAt, null, $revokedAt);

        $this->assertSame($expected, $token->status(self::NOW));
        $this->assertSame($expected === 'active', $token->isActive(self::NOW));
    }

    public static function statuses(): array
    {
        $past = gmdate('Y-m-d H:i:s', self::NOW - 1);
        $future = gmdate('Y-m-d H:i:s', self::NOW + 3600);

        return [
            'no expiry' => [null, null, 'active'],
            'future expiry' => [$future, null, 'active'],
            'expired' => [$past, null, 'expired'],
            'expires exactly now' => [gmdate('Y-m-d H:i:s', self::NOW), null, 'expired'],
            'revoked wins over expired' => [$past, $past, 'revoked'],
        ];
    }

    public function testHashFormatMatchesLegacyConfigHash(): void
    {
        // The MVP stored 'sha256:' . sha256(raw) in core_config_data; migration copies it verbatim.
        $this->assertSame('sha256:' . hash('sha256', 'bhxmcp_x'), TokenRepository::hash('bhxmcp_x'));
    }
}
