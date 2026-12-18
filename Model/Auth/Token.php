<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

/**
 * One access token (never the raw secret). Dates are UTC 'Y-m-d H:i:s' strings.
 */
final class Token
{
    public const KIND_STATIC = 'static';
    public const KIND_OAUTH = 'oauth';

    /**
     * @param list<string>|null $allowedTools null = every tool
     * @param list<string>|null $allowedWebsites website codes, null = every website
     * @param list<string>|null $scopes OAuth scopes (oauth kind only)
     * @param list<string>|null $ipAllowlist client IPs / CIDR ranges (static kind), null = any address
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $hint,
        public readonly string $createdAt,
        public readonly ?string $expiresAt = null,
        public readonly ?string $lastUsedAt = null,
        public readonly ?string $revokedAt = null,
        public readonly ?array $allowedTools = null,
        public readonly ?array $allowedWebsites = null,
        public readonly bool $allowPii = false,
        public readonly ?int $rateLimit = null,
        public readonly string $kind = self::KIND_STATIC,
        public readonly ?int $grantId = null,
        public readonly ?array $scopes = null,
        public readonly ?array $ipAllowlist = null
    ) {
    }

    /**
     * @param array<string, mixed> $row a beehexa_mcp_token row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int)$row['token_id'],
            (string)$row['name'],
            (string)($row['token_hint'] ?? ''),
            (string)$row['created_at'],
            self::nullableString($row['expires_at'] ?? null),
            self::nullableString($row['last_used_at'] ?? null),
            self::nullableString($row['revoked_at'] ?? null),
            self::jsonList($row['allowed_tools'] ?? null),
            self::jsonList($row['allowed_websites'] ?? null),
            (bool)($row['allow_pii'] ?? false),
            isset($row['rate_limit']) ? (int)$row['rate_limit'] : null,
            (string)($row['kind'] ?? self::KIND_STATIC) ?: self::KIND_STATIC,
            isset($row['grant_id']) ? (int)$row['grant_id'] : null,
            self::jsonList($row['scopes'] ?? null),
            self::jsonList($row['ip_allowlist'] ?? null)
        );
    }

    /**
     * The same token with tool / personal-data / scope restrictions replaced (per-request evaluation).
     *
     * @param list<string> $allowedTools
     * @param list<string> $scopes
     */
    public function withRestrictions(array $allowedTools, bool $allowPii, array $scopes): self
    {
        return new self(
            $this->id,
            $this->name,
            $this->hint,
            $this->createdAt,
            $this->expiresAt,
            $this->lastUsedAt,
            $this->revokedAt,
            $allowedTools,
            $this->allowedWebsites,
            $allowPii,
            $this->rateLimit,
            $this->kind,
            $this->grantId,
            $scopes,
            $this->ipAllowlist
        );
    }

    public function isOAuth(): bool
    {
        return $this->kind === self::KIND_OAUTH;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    /**
     * @param int $now unix time
     */
    public function isExpired(int $now): bool
    {
        return $this->expiresAt !== null && strtotime($this->expiresAt . ' UTC') <= $now;
    }

    public function isActive(int $now): bool
    {
        return !$this->isRevoked() && !$this->isExpired($now);
    }

    /**
     * @param int $now unix time
     * @return 'active'|'revoked'|'expired'
     */
    public function status(int $now): string
    {
        return $this->isRevoked() ? 'revoked' : ($this->isExpired($now) ? 'expired' : 'active');
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string)$value;
    }

    /**
     * @return list<string>|null
     */
    private static function jsonList(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        $decoded = json_decode((string)$value, true);
        if (!is_array($decoded)) {
            // Unreadable restriction: fail closed (nothing allowed) rather than open.
            return [];
        }

        return array_values(array_map('strval', $decoded));
    }
}
