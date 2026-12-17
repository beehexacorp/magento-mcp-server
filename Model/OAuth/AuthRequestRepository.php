<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\OAuth;

use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Framework\App\ResourceConnection;

/**
 * beehexa_mcp_oauth_request: a row per authorize call; consent attaches the grant and a one-time code.
 */
class AuthRequestRepository
{
    public const TABLE = 'beehexa_mcp_oauth_request';
    public const REQUEST_TTL = 600;
    public const CODE_TTL = 60;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @param list<string> $scopes
     */
    public function create(string $issuer, Client $client, string $redirectUri, array $scopes, ?string $state, string $codeChallenge, string $browserSecret = ''): AuthRequest
    {
        $id = bin2hex(random_bytes(24));
        $now = time();
        $this->resource->getConnection()->insert($this->table(), [
            'request_id' => $id,
            'issuer' => $issuer,
            'client_id' => $client->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $scopes),
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'browser_hash' => $browserSecret === '' ? null : TokenRepository::hash($browserSecret),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + self::REQUEST_TTL),
        ]);

        return $this->get($id) ?? throw new \RuntimeException('request not stored');
    }

    public function get(string $id): ?AuthRequest
    {
        if (!preg_match('/^[0-9a-f]{48}$/', $id)) {
            return null;
        }
        $conn = $this->resource->getConnection();
        $row = $conn->fetchRow($conn->select()->from($this->table())->where('request_id = ?', $id));

        return $row ? AuthRequest::fromRow($row) : null;
    }

    /**
     * Records consent: the grant and a fresh authorization code (returned raw, stored hashed).
     */
    public function consent(AuthRequest $request, int $grantId): string
    {
        $code = 'bhxcode_' . bin2hex(random_bytes(32));
        $now = time();
        $updated = $this->resource->getConnection()->update($this->table(), [
            'grant_id' => $grantId,
            'code_hash' => TokenRepository::hash($code),
            'code_expires_at' => gmdate('Y-m-d H:i:s', $now + self::CODE_TTL),
        ], ['request_id = ?' => $request->id, 'grant_id IS NULL']);
        if ($updated !== 1) {
            throw new \RuntimeException('request already consented');
        }

        return $code;
    }

    /**
     * Redeems an authorization code exactly once. Null when unknown, expired or already used.
     */
    public function redeemCode(string $rawCode): ?AuthRequest
    {
        if (!str_starts_with($rawCode, 'bhxcode_')) {
            return null;
        }
        $conn = $this->resource->getConnection();
        $hash = TokenRepository::hash($rawCode);
        $row = $conn->fetchRow($conn->select()->from($this->table())->where('code_hash = ?', $hash));
        if (!$row) {
            return null;
        }
        $request = AuthRequest::fromRow($row);
        // Atomic single use: the UPDATE only succeeds for the first caller.
        $claimed = $conn->update(
            $this->table(),
            ['code_used_at' => gmdate('Y-m-d H:i:s')],
            ['code_hash = ?' => $hash, 'code_used_at IS NULL']
        );
        if ($claimed !== 1 || strtotime((string)$request->codeExpiresAt . ' UTC') <= time()) {
            return null;
        }

        return $request;
    }

    public function delete(string $id): void
    {
        $this->resource->getConnection()->delete($this->table(), ['request_id = ?' => $id]);
    }

    /** Removes requests whose consent window closed more than a day ago. */
    public function deleteExpired(): int
    {
        return (int)$this->resource->getConnection()->delete($this->table(), [
            'expires_at < ?' => gmdate('Y-m-d H:i:s', time() - 86400),
        ]);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
