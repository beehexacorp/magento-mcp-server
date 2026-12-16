<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

/**
 * Human-readable summary of what a token is limited to (admin page and CLI).
 */
class TokenRestrictions
{
    /**
     * @return list<string> empty = no restriction
     */
    public function describe(Token $token): array
    {
        $out = [];
        if ($token->allowedTools !== null) {
            $out[] = 'Tools: ' . ($token->allowedTools === [] ? 'none' : implode(', ', $token->allowedTools));
        }
        if ($token->allowedWebsites !== null) {
            $out[] = 'Websites: ' . ($token->allowedWebsites === [] ? 'none' : implode(', ', $token->allowedWebsites));
        }

        return $out;
    }
}
