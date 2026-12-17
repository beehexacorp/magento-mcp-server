<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Magento\Framework\App\ResourceConnection;

/**
 * beehexa_mcp_oauth_client.
 */
class ClientRepository
{
    public const TABLE = 'beehexa_mcp_oauth_client';
    public const MAX_CLIENT_ID_LENGTH = 500;
    /** DCR clients unused this long are deleted (claude.ai registers a fresh client per connection). */
    public const UNUSED_DAYS = 30;
    private const TOUCH_INTERVAL = 60;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function find(string $clientId): ?Client
    {
        if ($clientId === '' || strlen($clientId) > self::MAX_CLIENT_ID_LENGTH) {
            return null;
        }
        $conn = $this->resource->getConnection();
        $row = $conn->fetchRow($conn->select()->from($this->table())->where('client_id = ?', $clientId));

        return $row ? Client::fromRow($row) : null;
    }

    /**
     * Inserts, or refreshes name/redirect URIs/app of an existing client id (CIMD re-fetch).
     */
    public function save(Client $client): void
    {
        $this->resource->getConnection()->insertOnDuplicate($this->table(), [
            'client_id' => $client->clientId,
            'kind' => $client->kind,
            'app' => $client->app,
            'client_name' => mb_substr($client->name, 0, 100),
            'redirect_uris' => json_encode($client->redirectUris, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'created_at' => $client->createdAt,
            'last_used_at' => $client->lastUsedAt,
        ], ['app', 'client_name', 'redirect_uris']);
    }

    /** Records an authorization, at most once a minute per client. */
    public function touch(Client $client): void
    {
        $now = time();
        if ($client->lastUsedAt !== null && strtotime($client->lastUsedAt . ' UTC') > $now - self::TOUCH_INTERVAL) {
            return;
        }
        $this->resource->getConnection()->update(
            $this->table(),
            ['last_used_at' => gmdate('Y-m-d H:i:s', $now)],
            ['client_id = ?' => $client->clientId]
        );
    }

    /**
     * Deletes dynamically registered clients never used, or not used, for UNUSED_DAYS.
     *
     * @return int rows deleted
     */
    public function deleteUnusedDcr(): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::UNUSED_DAYS * 86400);

        return (int)$this->resource->getConnection()->delete($this->table(), [
            'kind = ?' => Client::KIND_DCR,
            'COALESCE(last_used_at, created_at) < ?' => $cutoff,
        ]);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
