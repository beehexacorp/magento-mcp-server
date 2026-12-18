<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Http\RequestHost;
use Magento\Framework\App\Request\Http as HttpRequest;

/**
 * One store = one OAuth issuer: the scheme and store host of the current request, no path.
 *
 * Multi-domain stores get one issuer per domain, each self-consistent (its own metadata, endpoints
 * and resource URL). A request for a host that is not a store host has no issuer: the OAuth and
 * discovery routes then answer 404, like the DNS-rebinding check on the MCP endpoint.
 */
class Issuer
{
    public const MCP_PATH = '/beehexa-mcp';
    public const HEALTH_PATH = '/beehexa-mcp/health';
    public const OAUTH_PATH = '/beehexa-mcp/oauth';
    public const PRM_PATH = '/.well-known/oauth-protected-resource';
    public const AS_METADATA_PATH = '/.well-known/oauth-authorization-server';
    public const OIDC_METADATA_PATH = '/.well-known/openid-configuration';

    public function __construct(private readonly RequestHost $requestHost)
    {
    }

    /** e.g. "https://shop.example", or null for an unknown host. */
    public function fromRequest(HttpRequest $request): ?string
    {
        $host = $this->requestHost->storeHost($request);
        if ($host === null) {
            return null;
        }

        return $this->requestHost->scheme($request) . '://' . strtolower($host);
    }

    public static function resource(string $issuer): string
    {
        return $issuer . self::MCP_PATH;
    }

    /** The resource metadata URL advertised in WWW-Authenticate (path-suffixed form). */
    public static function resourceMetadataUrl(string $issuer): string
    {
        return $issuer . self::PRM_PATH . self::MCP_PATH;
    }
}
