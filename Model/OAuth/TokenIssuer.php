<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Beehexa\McpServer\Model\Config;

/**
 * Turns a grant into an access token (+ refresh token when offline_access was granted).
 *
 * The access token is a row in beehexa_mcp_token restricted exactly like an admin-issued token
 * (tools from the scopes, websites from the grant, personal data only with customers:pii), so every
 * existing check applies unchanged. Scopes are cut to what the user's role allows right now.
 */
class TokenIssuer
{
    public const ACCESS_TTL = 3600;

    public function __construct(
        private readonly TokenRepository $tokens,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly AdminScopes $adminScopes,
        private readonly Config $config
    ) {
    }

    /**
     * @return array<string, mixed>|null token response (RFC 6749 §5.1), or null when the user may no longer connect
     */
    public function issue(Grant $grant): ?array
    {
        if (!$this->adminScopes->mayConnect($grant->adminUserId)) {
            return null;
        }
        $scopes = $this->adminScopes->effective($grant);
        $tools = [];
        foreach ($scopes as $scope) {
            foreach (Scope::tools($scope) as $tool) {
                $tools[] = $tool;
            }
        }

        [, $access] = $this->tokens->createForGrant(
            $grant->id,
            $grant->clientName . ' — ' . $grant->username,
            $scopes,
            $tools,
            $grant->websiteCodes,
            in_array(Scope::CUSTOMERS_PII, $scopes, true),
            self::ACCESS_TTL
        );

        $response = [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'scope' => implode(' ', $scopes),
        ];
        if ($grant->hasScope(Scope::OFFLINE_ACCESS)) {
            $response['refresh_token'] = $this->refreshTokens->issue($grant->id, $this->config->getOAuthRefreshTokenDays() * 86400);
        }

        return $response;
    }

    /** Ends the connection's current access tokens (on refresh: one live access token per connection). */
    public function revokeAccessTokens(int $grantId): void
    {
        $this->tokens->revokeByGrant($grantId);
    }
}
