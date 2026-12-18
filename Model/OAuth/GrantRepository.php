<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Framework\App\ResourceConnection;

/**
 * beehexa_mcp_oauth_grant. Revoking a grant kills its access and refresh tokens at once.
 */
class GrantRepository
{
    public const TABLE = 'beehexa_mcp_oauth_grant';
    private const TOUCH_INTERVAL = 60;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly TokenRepository $tokens,
        private readonly RefreshTokenRepository $refreshTokens
    ) {
    }

    /**
     * @param list<string> $scopes
     * @param list<string>|null $websiteCodes
     */
    public function create(int $adminUserId, string $username, Client $client, string $issuer, array $scopes, ?array $websiteCodes): Grant
    {
        $conn = $this->resource->getConnection();
        $conn->insert($this->table(), [
            'admin_user_id' => $adminUserId,
            'username' => mb_substr($username, 0, 40),
            'client_id' => $client->clientId,
            'client_name' => mb_substr($client->name, 0, 100),
            'app' => $client->app,
            'issuer' => $issuer,
            'scopes' => json_encode(array_values($scopes), JSON_THROW_ON_ERROR),
            'website_codes' => $websiteCodes === null ? null : json_encode(array_values($websiteCodes), JSON_THROW_ON_ERROR),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return $this->get((int)$conn->lastInsertId($this->table())) ?? throw new \RuntimeException('grant not stored');
    }

    public function get(int $id): ?Grant
    {
        $conn = $this->resource->getConnection();
        $row = $conn->fetchRow($conn->select()->from($this->table())->where('grant_id = ?', $id));

        return $row ? Grant::fromRow($row) : null;
    }

    /**
     * @return list<Grant> active first, newest first
     */
    public function getList(?int $adminUserId = null): array
    {
        $conn = $this->resource->getConnection();
        $select = $conn->select()->from($this->table())
            ->order(new \Zend_Db_Expr('revoked_at IS NULL DESC'))
            ->order('created_at DESC');
        if ($adminUserId !== null) {
            $select->where('admin_user_id = ?', $adminUserId);
        }

        return array_map([Grant::class, 'fromRow'], $conn->fetchAll($select));
    }

    /**
     * @return bool false when already revoked
     */
    public function revoke(int $id): bool
    {
        $revoked = $this->resource->getConnection()->update(
            $this->table(),
            ['revoked_at' => gmdate('Y-m-d H:i:s')],
            ['grant_id = ?' => $id, 'revoked_at IS NULL']
        ) > 0;
        // Always: a grant revoked earlier may still have tokens if a previous call failed half-way.
        $this->tokens->revokeByGrant($id);
        $this->refreshTokens->revokeByGrant($id);

        return $revoked;
    }

    /**
     * Ends every active connection of an admin account (password changed, deactivated, deleted).
     *
     * @return int connections revoked
     */
    public function revokeAllForUser(int $adminUserId): int
    {
        $count = 0;
        foreach ($this->getList($adminUserId) as $grant) {
            if (!$grant->isRevoked() && $this->revoke($grant->id)) {
                $count++;
            }
        }

        return $count;
    }

    /** Records use, at most once a minute. */
    public function touch(Grant $grant): void
    {
        $now = time();
        if ($grant->lastUsedAt !== null && strtotime($grant->lastUsedAt . ' UTC') > $now - self::TOUCH_INTERVAL) {
            return;
        }
        $this->resource->getConnection()->update(
            $this->table(),
            ['last_used_at' => gmdate('Y-m-d H:i:s', $now)],
            ['grant_id = ?' => $grant->id]
        );
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
