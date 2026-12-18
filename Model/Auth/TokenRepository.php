<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Access tokens in beehexa_mcp_token.
 *
 * Only a SHA-256 hash of each raw token is stored. The raw token is returned once by create()
 * and never stored or logged. Tokens carry 256 bits of randomness, so a fast hash is enough and
 * a lookup by hash is safe (no password stretching, no constant-time compare needed).
 */
class TokenRepository
{
    public const TABLE = 'beehexa_mcp_token';
    public const TOKEN_PREFIX = 'bhxmcp_';
    public const MAX_NAME_LENGTH = 100;

    private const HASH_ALGO = 'sha256';
    private const HINT_LENGTH = 4;
    /** last_used_at is written at most once per this many seconds per token. */
    private const TOUCH_INTERVAL = 60;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public static function hash(string $raw): string
    {
        return self::HASH_ALGO . ':' . hash(self::HASH_ALGO, $raw);
    }

    /**
     * @param string $name
     * @param int|null $expiresInDays
     * @param list<string>|null $allowedTools
     * @param list<string>|null $allowedWebsites
     * @param bool $allowPii
     * @param int|null $rateLimit
     * @param list<string>|null $ipAllowlist normalised IPs / CIDR ranges (IpAllowlist::normalize), null = any address
     * @return array{0: Token, 1: string} the token and its raw secret (show once, cannot be recovered)
     * @throws LocalizedException on an invalid name or expiry
     */
    public function create(
        string $name,
        ?int $expiresInDays = null,
        ?array $allowedTools = null,
        ?array $allowedWebsites = null,
        bool $allowPii = false,
        ?int $rateLimit = null,
        ?array $ipAllowlist = null
    ): array {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new LocalizedException(__('Token name must be 1-%1 characters.', self::MAX_NAME_LENGTH));
        }
        if ($expiresInDays !== null && $expiresInDays < 1) {
            throw new LocalizedException(__('Expiry must be at least 1 day.'));
        }
        if ($rateLimit !== null && $rateLimit < 1) {
            throw new LocalizedException(__('Rate limit must be at least 1 request per minute.'));
        }

        $raw = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
        $now = time();
        $conn = $this->resource->getConnection();
        $conn->insert($this->table(), [
            'name' => $name,
            'token_hash' => self::hash($raw),
            'token_hint' => substr($raw, -self::HINT_LENGTH),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => $expiresInDays === null ? null : gmdate('Y-m-d H:i:s', $now + $expiresInDays * 86400),
            'allowed_tools' => self::encodeList($allowedTools),
            'allowed_websites' => self::encodeList($allowedWebsites),
            'allow_pii' => (int)$allowPii,
            'rate_limit' => $rateLimit,
            'ip_allowlist' => self::encodeList($ipAllowlist),
        ]);

        return [$this->getById((int)$conn->lastInsertId($this->table())), $raw];
    }

    /**
     * Access token of an OAuth connection: short-lived, restricted by the grant's scopes and websites.
     *
     * @param int $grantId
     * @param string $name
     * @param list<string> $scopes
     * @param list<string> $allowedTools
     * @param list<string>|null $allowedWebsites
     * @param bool $allowPii
     * @param int $ttlSeconds
     * @return array{0: Token, 1: string} token and raw secret
     */
    public function createForGrant(
        int $grantId,
        string $name,
        array $scopes,
        array $allowedTools,
        ?array $allowedWebsites,
        bool $allowPii,
        int $ttlSeconds
    ): array {
        $raw = self::TOKEN_PREFIX . 'at_' . bin2hex(random_bytes(32));
        $now = time();
        $conn = $this->resource->getConnection();
        $conn->insert($this->table(), [
            'name' => mb_substr(trim($name) ?: 'connection', 0, self::MAX_NAME_LENGTH),
            'token_hash' => self::hash($raw),
            'token_hint' => substr($raw, -self::HINT_LENGTH),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $now + $ttlSeconds),
            'allowed_tools' => self::encodeList($allowedTools),
            'allowed_websites' => self::encodeList($allowedWebsites),
            'allow_pii' => (int)$allowPii,
            'kind' => Token::KIND_OAUTH,
            'grant_id' => $grantId,
            'scopes' => self::encodeList($scopes),
        ]);

        return [$this->getById((int)$conn->lastInsertId($this->table())), $raw];
    }

    /** Revokes every access token of a connection. */
    public function revokeByGrant(int $grantId): int
    {
        return (int)$this->resource->getConnection()->update(
            $this->table(),
            ['revoked_at' => gmdate('Y-m-d H:i:s')],
            ['grant_id = ?' => $grantId, 'revoked_at IS NULL']
        );
    }

    /** Deletes expired OAuth access tokens older than a day (static tokens are kept for the audit trail). */
    public function deleteExpiredOAuth(): int
    {
        return (int)$this->resource->getConnection()->delete($this->table(), [
            'kind = ?' => Token::KIND_OAUTH,
            'expires_at < ?' => gmdate('Y-m-d H:i:s', time() - 86400),
        ]);
    }

    /**
     * Active (not revoked, not expired) token for a raw secret, or null.
     */
    public function findActiveByRaw(string $raw): ?Token
    {
        if (!str_starts_with($raw, self::TOKEN_PREFIX)) {
            return null;
        }
        $conn = $this->resource->getConnection();
        $row = $conn->fetchRow(
            $conn->select()->from($this->table())->where('token_hash = ?', self::hash($raw))->limit(1)
        );
        if (!$row) {
            return null;
        }
        $token = Token::fromRow($row);

        return $token->isActive(time()) ? $token : null;
    }

    /**
     * @throws NoSuchEntityException
     */
    public function getById(int $id): Token
    {
        $conn = $this->resource->getConnection();
        $row = $conn->fetchRow($conn->select()->from($this->table())->where('token_id = ?', $id));
        if (!$row) {
            throw new NoSuchEntityException(__('No MCP token with id %1.', $id));
        }

        return Token::fromRow($row);
    }

    /**
     * Admin-issued (static) tokens, active first, then newest first. OAuth access tokens are managed
     * through their connection.
     *
     * @return list<Token>
     */
    public function getList(): array
    {
        $conn = $this->resource->getConnection();
        $rows = $conn->fetchAll(
            $conn->select()->from($this->table())
                ->where('kind = ?', Token::KIND_STATIC)
                ->order(new \Zend_Db_Expr('revoked_at IS NULL DESC'))
                ->order('created_at DESC')
                ->order('token_id DESC')
        );

        return array_map([Token::class, 'fromRow'], $rows);
    }

    /**
     * @return bool false when the token was already revoked
     * @throws NoSuchEntityException
     */
    public function revoke(int $id): bool
    {
        $this->getById($id);

        return $this->resource->getConnection()->update(
            $this->table(),
            ['revoked_at' => gmdate('Y-m-d H:i:s')],
            ['token_id = ?' => $id, 'revoked_at IS NULL']
        ) > 0;
    }

    /**
     * Records use of a token, at most once per minute (avoids a write on every request).
     */
    public function touch(Token $token): void
    {
        $now = time();
        if ($token->lastUsedAt !== null && strtotime($token->lastUsedAt . ' UTC') > $now - self::TOUCH_INTERVAL) {
            return;
        }
        $this->resource->getConnection()->update(
            $this->table(),
            ['last_used_at' => gmdate('Y-m-d H:i:s', $now)],
            ['token_id = ?' => $token->id]
        );
    }

    public function hasActiveToken(): bool
    {
        foreach ($this->getList() as $token) {
            if ($token->isActive(time())) {
                return true;
            }
        }

        return false;
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    /**
     * @param list<string>|null $list
     */
    private static function encodeList(?array $list): ?string
    {
        return $list === null ? null : json_encode(array_values(array_unique(array_map('strval', $list))), JSON_THROW_ON_ERROR);
    }
}
