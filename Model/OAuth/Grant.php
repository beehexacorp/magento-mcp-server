<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

/**
 * A connection: one admin user's consent for one client, with the scopes and websites they chose.
 */
final class Grant
{
    /**
     * @param list<string> $scopes
     * @param list<string>|null $websiteCodes null = every website
     */
    public function __construct(
        public readonly int $id,
        public readonly int $adminUserId,
        public readonly string $username,
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $app,
        public readonly string $issuer,
        public readonly array $scopes,
        public readonly ?array $websiteCodes,
        public readonly string $createdAt,
        public readonly ?string $lastUsedAt = null,
        public readonly ?string $revokedAt = null
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $scopes = json_decode((string)$row['scopes'], true);
        $websites = isset($row['website_codes']) && $row['website_codes'] !== '' ? json_decode((string)$row['website_codes'], true) : null;

        return new self(
            (int)$row['grant_id'],
            (int)$row['admin_user_id'],
            (string)$row['username'],
            (string)$row['client_id'],
            (string)$row['client_name'],
            (string)$row['app'],
            (string)$row['issuer'],
            is_array($scopes) ? array_values(array_map('strval', $scopes)) : [],
            $websites === null ? null : (is_array($websites) ? array_values(array_map('strval', $websites)) : []),
            (string)$row['created_at'],
            isset($row['last_used_at']) && $row['last_used_at'] !== '' ? (string)$row['last_used_at'] : null,
            isset($row['revoked_at']) && $row['revoked_at'] !== '' ? (string)$row['revoked_at'] : null
        );
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
