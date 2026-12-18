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
     * @return list<string> empty = no restriction and no personal data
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
        if ($token->rateLimit !== null) {
            $out[] = sprintf('Limit: %d requests/min', $token->rateLimit);
        }
        if ($token->ipAllowlist !== null) {
            $out[] = 'From: ' . ($token->ipAllowlist === [] ? 'nowhere' : implode(', ', $token->ipAllowlist));
        }
        if ($token->allowPii) {
            $out[] = 'May see personal data';
        }

        return $out;
    }
}
