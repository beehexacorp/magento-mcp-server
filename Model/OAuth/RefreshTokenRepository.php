<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Framework\App\ResourceConnection;

/**
 * Refresh tokens (beehexa_mcp_oauth_refresh), stored hashed. Each use rotates: the presented token is
 * marked used and a new one is issued. A used token presented again means it leaked (or the client
 * lost the rotation) — the whole grant is revoked, as OAuth 2.1 recommends for public clients.
 */
class RefreshTokenRepository
{
    public const TABLE = 'beehexa_mcp_oauth_refresh';
    public const PREFIX = 'bhxmcp_rt_';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @return string the raw refresh token
     */
    public function issue(int $grantId, int $ttlSeconds): string
    {
        $raw = self::PREFIX . bin2hex(random_bytes(32));
        $now = time();
        $this->resource->getConnection()->insert($this->table(), [
            'grant_id' => $grantId,
            'token_hash' => TokenRepository::hash($raw),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + $ttlSeconds),
        ]);

        return $raw;
    }

    /**
     * Consumes a refresh token.
     *
     * @return array{0: 'ok'|'unknown'|'expired'|'reused', 1: int|null} outcome and grant id
     */
    public function consume(string $raw): array
    {
        if (!str_starts_with($raw, self::PREFIX)) {
            return ['unknown', null];
        }
        $conn = $this->resource->getConnection();
        $hash = TokenRepository::hash($raw);
        $row = $conn->fetchRow($conn->select()->from($this->table())->where('token_hash = ?', $hash));
        if (!$row) {
            return ['unknown', null];
        }
        $grantId = (int)$row['grant_id'];
        if ($row['used_at'] !== null && $row['used_at'] !== '') {
            return ['reused', $grantId];
        }
        $claimed = $conn->update($this->table(), ['used_at' => gmdate('Y-m-d H:i:s')], ['token_hash = ?' => $hash, 'used_at IS NULL']);
        if ($claimed !== 1) {
            return ['reused', $grantId]; // lost a race with a concurrent use
        }
        if (strtotime((string)$row['expires_at'] . ' UTC') <= time()) {
            return ['expired', $grantId];
        }

        return ['ok', $grantId];
    }

    /** Marks every live refresh token of a grant as used (revoked). */
    public function revokeByGrant(int $grantId): int
    {
        return (int)$this->resource->getConnection()->update(
            $this->table(),
            ['used_at' => gmdate('Y-m-d H:i:s')],
            ['grant_id = ?' => $grantId, 'used_at IS NULL']
        );
    }

    /** Grant id for a raw refresh token without consuming it (revocation endpoint). */
    public function grantIdOf(string $raw): ?int
    {
        if (!str_starts_with($raw, self::PREFIX)) {
            return null;
        }
        $conn = $this->resource->getConnection();
        $id = $conn->fetchOne($conn->select()->from($this->table(), 'grant_id')->where('token_hash = ?', TokenRepository::hash($raw)));

        return $id === false || $id === null ? null : (int)$id;
    }

    /** Deletes used or expired tokens older than a week. */
    public function deleteStale(): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - 7 * 86400);

        return (int)$this->resource->getConnection()->delete($this->table(), [
            '(used_at IS NOT NULL AND used_at < ?) OR expires_at < ?' => $cutoff,
        ]);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
