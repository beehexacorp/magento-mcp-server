<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Magento\Framework\App\Cache\Type\Config as ConfigCacheType;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;

/**
 * The single read-only Bearer token for the MCP endpoint.
 *
 * Only a SHA-256 hash is persisted (core_config_data, default scope). The raw
 * token is returned once by generate() and never stored or logged. The token
 * carries 256 bits of randomness, so a fast hash is enough (no password
 * stretching needed) and keeps per-request verification cheap.
 */
class TokenManager
{
    public const XML_PATH_TOKEN_HASH = 'beehexa_mcp/auth/token_hash';
    public const TOKEN_PREFIX = 'bhxmcp_';

    private const HASH_ALGO = 'sha256';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WriterInterface $configWriter,
        private readonly TypeListInterface $cacheTypeList
    ) {
    }

    /**
     * Creates a new token, replacing (and so invalidating) any previous one.
     *
     * @return string the raw token — show it to the admin once, it cannot be recovered
     */
    public function generate(): string
    {
        $raw = self::TOKEN_PREFIX . bin2hex(random_bytes(32));

        $this->configWriter->save(self::XML_PATH_TOKEN_HASH, $this->hash($raw));
        $this->cacheTypeList->cleanType(ConfigCacheType::TYPE_IDENTIFIER);

        return $raw;
    }

    public function verify(string $raw): bool
    {
        $stored = $this->storedHash();
        if ($stored === null || $raw === '') {
            return false;
        }

        return hash_equals($stored, $this->hash($raw));
    }

    public function hasToken(): bool
    {
        return $this->storedHash() !== null;
    }

    private function storedHash(): ?string
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_TOKEN_HASH);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function hash(string $raw): string
    {
        return self::HASH_ALGO . ':' . hash(self::HASH_ALGO, $raw);
    }
}
