<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

/**
 * The token that authenticated the current MCP request (shared instance, one request per PHP process).
 * Tools and policies read their restrictions from here.
 */
class RequestContext
{
    /** @var Token|null the authenticated token, null before authentication */
    private ?Token $token = null;
    /** @var \Beehexa\McpServer\Model\OAuth\Grant|null the connection behind an OAuth token */
    private ?\Beehexa\McpServer\Model\OAuth\Grant $grant = null;

    public function setToken(?Token $token): void
    {
        $this->token = $token;
    }

    public function getToken(): ?Token
    {
        return $this->token;
    }

    /** The OAuth connection behind the token, when there is one (audit log, connections page). */
    public function setGrant(?\Beehexa\McpServer\Model\OAuth\Grant $grant): void
    {
        $this->grant = $grant;
    }

    public function getGrant(): ?\Beehexa\McpServer\Model\OAuth\Grant
    {
        return $this->grant;
    }
}
