<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\OAuth\AppMatcher;
use Beehexa\McpServer\Model\OAuth\Client;
use Beehexa\McpServer\Model\OAuth\ClientRegistration;
use Beehexa\McpServer\Model\OAuth\ClientRepository;
use Beehexa\McpServer\Model\OAuth\RegistrationException;
use PHPUnit\Framework\TestCase;

class ClientRegistrationTest extends TestCase
{
    private ?Client $saved = null;

    private function registration(array $apps = ['claude', 'chatgpt', 'claude_code']): ClientRegistration
    {
        $repo = $this->createMock(ClientRepository::class);
        $repo->method('save')->willReturnCallback(function (Client $c) {
            $this->saved = $c;
        });
        $config = $this->createMock(Config::class);
        $config->method('getOAuthApps')->willReturn($apps);
        $config->method('isOtherOAuthAppsAllowed')->willReturn(false);

        return new ClientRegistration($repo, new AppMatcher($config));
    }

    public function testRegistersAClaudeClient(): void
    {
        $r = $this->registration()->register([
            'client_name' => "Claude\n(web)",
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.ai/api/mcp/auth_callback'],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ]);

        $this->assertStringStartsWith('bhxc_', $r['client_id']);
        $this->assertSame('none', $r['token_endpoint_auth_method']);
        $this->assertSame(['https://claude.ai/api/mcp/auth_callback'], $r['redirect_uris']);
        $this->assertSame('Claude (web)', $r['client_name']);
        $this->assertSame('claude', $this->saved->app);
        $this->assertSame(Client::KIND_DCR, $this->saved->kind);
    }

    /**
     * @dataProvider refused
     */
    public function testRefuses(array $request, string $error, array $apps = ['claude', 'chatgpt', 'claude_code']): void
    {
        try {
            $this->registration($apps)->register($request);
            $this->fail('accepted');
        } catch (RegistrationException $e) {
            $this->assertSame($error, $e->error);
            $this->assertNull($this->saved);
        }
    }

    public static function refused(): array
    {
        $claude = ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']];

        return [
            'no redirect uris' => [[], 'invalid_redirect_uri'],
            'http non-loopback' => [['redirect_uris' => ['http://claude.ai/api/mcp/auth_callback']], 'invalid_redirect_uri'],
            'fragment' => [['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback#x']], 'invalid_redirect_uri'],
            'unknown app' => [['redirect_uris' => ['https://other.example/cb']], 'invalid_redirect_uri'],
            'app not allowed by store' => [$claude, 'invalid_redirect_uri', ['chatgpt']],
            'confidential client' => [$claude + ['token_endpoint_auth_method' => 'client_secret_basic'], 'invalid_client_metadata'],
            'implicit grant' => [$claude + ['grant_types' => ['implicit']], 'invalid_client_metadata'],
            'token response type' => [$claude + ['response_types' => ['token']], 'invalid_client_metadata'],
        ];
    }
}
