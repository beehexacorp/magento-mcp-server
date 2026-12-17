<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

/**
 * A pending (or consented) authorization request.
 */
final class AuthRequest
{
    /**
     * @param list<string> $scopes requested scopes
     */
    public function __construct(
        public readonly string $id,
        public readonly string $issuer,
        public readonly string $clientId,
        public readonly string $redirectUri,
        public readonly array $scopes,
        public readonly ?string $state,
        public readonly string $codeChallenge,
        public readonly ?string $browserHash,
        public readonly string $createdAt,
        public readonly string $expiresAt,
        public readonly ?int $grantId = null,
        public readonly ?string $codeHash = null,
        public readonly ?string $codeExpiresAt = null,
        public readonly ?string $codeUsedAt = null
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $n = static fn (mixed $v): ?string => $v === null || $v === '' ? null : (string)$v;

        return new self(
            (string)$row['request_id'],
            (string)$row['issuer'],
            (string)$row['client_id'],
            (string)$row['redirect_uri'],
            Scope::parse((string)$row['scope'])[0],
            $n($row['state'] ?? null),
            (string)$row['code_challenge'],
            $n($row['browser_hash'] ?? null),
            (string)$row['created_at'],
            (string)$row['expires_at'],
            isset($row['grant_id']) ? (int)$row['grant_id'] : null,
            $n($row['code_hash'] ?? null),
            $n($row['code_expires_at'] ?? null),
            $n($row['code_used_at'] ?? null)
        );
    }

    public function isExpired(int $now): bool
    {
        return strtotime($this->expiresAt . ' UTC') <= $now;
    }

    /** Whether the given browser cookie value proves this browser started the request. */
    public function startedByBrowser(?string $cookie): bool
    {
        if ($this->browserHash === null || !is_string($cookie) || !str_starts_with($cookie, $this->id . '.')) {
            return false;
        }

        return hash_equals($this->browserHash, \Beehexa\McpServer\Model\Auth\TokenRepository::hash(substr($cookie, strlen($this->id) + 1)));
    }

    public function isConsented(): bool
    {
        return $this->grantId !== null;
    }
}
