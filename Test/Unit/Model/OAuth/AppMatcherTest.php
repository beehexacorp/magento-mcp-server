<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\AppMatcher;
use Beehexa\McpServer\Model\OAuth\Client;
use PHPUnit\Framework\TestCase;

class AppMatcherTest extends TestCase
{
    private function matcher(array $apps = ['claude', 'chatgpt', 'claude_code'], bool $other = false): AppMatcher
    {
        $config = $this->createMock(Config::class);
        $config->method('getOAuthApps')->willReturn($apps);
        $config->method('isOtherOAuthAppsAllowed')->willReturn($other);

        return new AppMatcher($config);
    }

    /**
     * @dataProvider uris
     */
    public function testAppFor(array $redirectUris, ?string $clientId, string $expected): void
    {
        $this->assertSame($expected, $this->matcher()->appFor($redirectUris, $clientId));
    }

    public static function uris(): array
    {
        return [
            'claude' => [['https://claude.ai/api/mcp/auth_callback'], null, 'claude'],
            'chatgpt stable' => [['https://chatgpt.com/connector_platform_oauth_redirect'], null, 'chatgpt'],
            'chatgpt callback id' => [['https://chatgpt.com/connector/oauth/abc_123-X'], null, 'chatgpt'],
            'chatgpt callback id with path tricks' => [['https://chatgpt.com/connector/oauth/../evil'], null, 'other'],
            'claude code loopback' => [['http://localhost/callback', 'http://127.0.0.1/callback'], null, 'claude_code'],
            'claude code by CIMD id' => [['https://whatever.example/cb'], AppMatcher::CLAUDE_CODE_CIMD, 'claude_code'],
            'mixed apps' => [['https://claude.ai/api/mcp/auth_callback', 'https://chatgpt.com/connector_platform_oauth_redirect'], null, 'other'],
            'claude lookalike' => [['https://claude.ai.evil.example/api/mcp/auth_callback'], null, 'other'],
            'claude with query' => [['https://claude.ai/api/mcp/auth_callback?x=1'], null, 'other'],
            'https loopback is not loopback' => [['https://localhost/callback'], null, 'other'],
        ];
    }

    public function testIsAllowedFollowsConfig(): void
    {
        $m = $this->matcher(['claude']);
        $this->assertTrue($m->isAllowed('claude'));
        $this->assertFalse($m->isAllowed('chatgpt'));
        $this->assertFalse($m->isAllowed('other'));
        $this->assertTrue($this->matcher([], true)->isAllowed('other'));
    }

    public function testClientAcceptsExactOrLoopbackAnyPort(): void
    {
        $client = new Client('id', 'dcr', 'claude_code', 'cc', ['http://localhost/callback', 'https://app.example/cb'], 'now');
        $this->assertTrue($client->acceptsRedirectUri('http://localhost:3118/callback'));
        $this->assertTrue($client->acceptsRedirectUri('http://localhost/callback'));
        $this->assertTrue($client->acceptsRedirectUri('https://app.example/cb'));
        $this->assertFalse($client->acceptsRedirectUri('https://app.example/cb/'));
        $this->assertFalse($client->acceptsRedirectUri('https://app.example:444/cb'));
        $this->assertFalse($client->acceptsRedirectUri('http://localhost:3118/other'));
        $this->assertFalse($client->acceptsRedirectUri('http://127.0.0.1:3118/callback'));
        $v6 = new Client('id', 'dcr', 'claude_code', 'cc', ['http://[::1]/callback'], 'now');
        $this->assertTrue($v6->acceptsRedirectUri('http://[::1]:3118/callback'));
    }
}
