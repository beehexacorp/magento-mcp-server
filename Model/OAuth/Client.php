<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

/**
 * One OAuth client (a connector app instance). Public clients only: no secret exists.
 */
final class Client
{
    public const KIND_DCR = 'dcr';
    public const KIND_CIMD = 'cimd';

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $kind,
        public readonly string $app,
        public readonly string $name,
        public readonly array $redirectUris,
        public readonly string $createdAt,
        public readonly ?string $lastUsedAt = null
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $uris = json_decode((string)$row['redirect_uris'], true);

        return new self(
            (string)$row['client_id'],
            (string)$row['kind'],
            (string)$row['app'],
            (string)$row['client_name'],
            is_array($uris) ? array_values(array_map('strval', $uris)) : [],
            (string)$row['created_at'],
            isset($row['last_used_at']) && $row['last_used_at'] !== '' ? (string)$row['last_used_at'] : null
        );
    }

    /**
     * Exact match, except loopback redirects (Claude Code) which may use any port (RFC 8252 §7.3).
     */
    public function acceptsRedirectUri(string $uri): bool
    {
        foreach ($this->redirectUris as $registered) {
            if ($registered === $uri) {
                return true;
            }
            if (AppMatcher::isLoopback($registered) && AppMatcher::isLoopback($uri)
                && AppMatcher::withoutPort($registered) === AppMatcher::withoutPort($uri)) {
                return true;
            }
        }

        return false;
    }
}
