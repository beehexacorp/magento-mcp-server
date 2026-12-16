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
    private ?Token $token = null;

    public function setToken(?Token $token): void
    {
        $this->token = $token;
    }

    public function getToken(): ?Token
    {
        return $this->token;
    }
}
