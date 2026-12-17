<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;

/**
 * Per-request permission of an OAuth access token.
 *
 * The token row froze the scopes at issue time; here they are cut again to what the connection is
 * worth right now: grant not revoked, admin account active and still allowed to connect, role ACL and
 * store policy as of this moment. So revoking a role or deactivating an account takes effect on the
 * very next request, not when the token expires. Static (admin-issued) tokens pass through unchanged.
 */
class RequestAuthorizer
{
    public function __construct(
        private readonly GrantRepository $grants,
        private readonly AdminScopes $adminScopes,
        private readonly RequestContext $requestContext
    ) {
    }

    /**
     * @return Token|null the token to use for this request, or null to refuse it (401)
     */
    public function apply(Token $token): ?Token
    {
        if (!$token->isOAuth()) {
            return $token;
        }
        $grant = $token->grantId === null ? null : $this->grants->get($token->grantId);
        if ($grant === null || $grant->isRevoked()) {
            return null;
        }
        if (!$this->adminScopes->mayConnect($grant->adminUserId)) {
            $this->grants->revoke($grant->id); // the person lost the right to connect: end the connection

            return null;
        }
        $scopes = array_values(array_intersect($token->scopes ?? [], $this->adminScopes->effective($grant)));
        $tools = [];
        foreach ($scopes as $scope) {
            foreach (Scope::tools($scope) as $tool) {
                $tools[] = $tool;
            }
        }
        $this->grants->touch($grant);
        $this->requestContext->setGrant($grant);

        return $token->withRestrictions($tools, in_array(Scope::CUSTOMERS_PII, $scopes, true), $scopes);
    }
}
