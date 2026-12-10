<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

/**
 * Request-scoped hand-off of a freshly generated raw token from the Regenerate
 * controller to the page block that shows it. Never persisted: no session, no
 * flash message, so the token is displayed exactly once in that POST response.
 */
class IssuedTokenHolder
{
    private ?string $token = null;

    public function set(string $token): void
    {
        $this->token = $token;
    }

    public function get(): ?string
    {
        return $this->token;
    }
}
