<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Config;

/**
 * Discovery documents: protected resource metadata (RFC 9728) for the MCP endpoint and
 * authorization server metadata (RFC 8414) for the embedded authorization server.
 */
class Metadata
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function protectedResource(string $issuer): array
    {
        return [
            'resource' => Issuer::resource($issuer),
            'authorization_servers' => [$issuer],
            'scopes_supported' => $this->scopesSupported(),
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Magento MCP Server',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function authorizationServer(string $issuer): array
    {
        $oauth = $issuer . Issuer::OAUTH_PATH;

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $oauth . '/authorize',
            'token_endpoint' => $oauth . '/token',
            'registration_endpoint' => $oauth . '/register',
            'revocation_endpoint' => $oauth . '/revoke',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            'scopes_supported' => $this->scopesSupported(),
        ];
    }

    /**
     * Data scopes the store allows connectors to ask for, plus offline_access.
     *
     * @return list<string>
     */
    public function scopesSupported(): array
    {
        $allowed = $this->config->getOAuthMaxScopes();
        $scopes = array_values(array_filter(Scope::data(), static fn (string $s): bool => in_array($s, $allowed, true)));
        $scopes[] = Scope::OFFLINE_ACCESS;

        return $scopes;
    }
}
