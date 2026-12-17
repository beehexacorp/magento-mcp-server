<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\OAuth;

use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Http\RequestHost;
use Beehexa\McpServer\Model\Mcp\AllowedHostsProvider;
use Beehexa\McpServer\Model\OAuth\Issuer;
use Beehexa\McpServer\Model\OAuth\Metadata;
use Beehexa\McpServer\Model\OAuth\Scope;
use Magento\Framework\App\Request\Http as HttpRequest;
use PHPUnit\Framework\TestCase;

class MetadataTest extends TestCase
{
    private function metadata(array $maxScopes): Metadata
    {
        $config = $this->createMock(Config::class);
        $config->method('getOAuthMaxScopes')->willReturn($maxScopes);

        return new Metadata($config);
    }

    public function testProtectedResourceAndAuthorizationServerDocuments(): void
    {
        $m = $this->metadata(Scope::data());
        $prm = $m->protectedResource('https://shop.example');
        $this->assertSame('https://shop.example/beehexa-mcp', $prm['resource']);
        $this->assertSame(['https://shop.example'], $prm['authorization_servers']);
        $this->assertContains('offline_access', $prm['scopes_supported']);

        $as = $m->authorizationServer('https://shop.example');
        $this->assertSame('https://shop.example', $as['issuer']);
        $this->assertSame('https://shop.example/beehexa-mcp/oauth/authorize', $as['authorization_endpoint']);
        $this->assertSame('https://shop.example/beehexa-mcp/oauth/token', $as['token_endpoint']);
        $this->assertSame('https://shop.example/beehexa-mcp/oauth/register', $as['registration_endpoint']);
        $this->assertSame(['S256'], $as['code_challenge_methods_supported']);
        $this->assertSame(['none'], $as['token_endpoint_auth_methods_supported']);
        $this->assertTrue($as['client_id_metadata_document_supported']);
        $this->assertTrue($as['authorization_response_iss_parameter_supported']);
        $this->assertSame($prm['scopes_supported'], $as['scopes_supported']);
    }

    public function testStorePolicyTrimsScopesButKeepsOfflineAccessAndIgnoresUnknown(): void
    {
        $this->assertSame(
            ['orders:read', 'offline_access'],
            $this->metadata(['orders:read', 'bogus'])->scopesSupported()
        );
    }

    public function testIssuerFromRequest(): void
    {
        $hosts = $this->createMock(AllowedHostsProvider::class);
        $hosts->method('isAllowed')->willReturnCallback(static fn (string $h): bool => str_starts_with(strtolower($h), 'shop.example'));
        $issuer = new Issuer(new RequestHost($hosts));

        $request = $this->request(['Host' => 'Shop.Example', 'X-Forwarded-Proto' => 'https'], false);
        $this->assertSame('https://shop.example', $issuer->fromRequest($request));
        $this->assertSame('https://shop.example/.well-known/oauth-protected-resource/beehexa-mcp', Issuer::resourceMetadataUrl('https://shop.example'));

        $proxied = $this->request(['Host' => 'internal-upstream', 'X-Forwarded-Host' => 'shop.example, cdn'], true);
        $this->assertSame('https://shop.example', $issuer->fromRequest($proxied));

        $this->assertNull($issuer->fromRequest($this->request(['Host' => 'evil.example'], true)));
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(array $headers, bool $secure): HttpRequest
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getHeader')->willReturnCallback(static fn (string $name) => $headers[$name] ?? false);
        $request->method('isSecure')->willReturn($secure);

        return $request;
    }
}
