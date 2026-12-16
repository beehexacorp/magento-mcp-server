<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Http;

use Magento\Framework\App\CacheInterface;

/**
 * Fixed 60-second windows counted in the Magento cache.
 *
 * Not atomic (load + save): under concurrency a bucket can overshoot by a few requests. Good enough
 * to stop an agent from flooding PHP-FPM; not an exact quota.
 */
class RateLimiter
{
    public const WINDOW = 60;
    private const KEY_PREFIX = 'BEEHEXA_MCP_RL_';

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private readonly CacheInterface $cache, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Counts one request in the bucket.
     *
     * @param int $limit requests per window; 0 = unlimited
     * @return int 0 when allowed, else seconds until the window resets (the request was refused)
     */
    public function hit(string $bucket, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        [$key, $retryAfter] = $this->window($bucket);
        $count = (int)$this->cache->load($key);
        if ($count >= $limit) {
            return $retryAfter;
        }
        $this->cache->save((string)($count + 1), $key, [], self::WINDOW * 2);

        return 0;
    }

    /**
     * Whether the bucket is already full, without counting.
     *
     * @return int 0 when not full, else seconds until the window resets
     */
    public function exceeded(string $bucket, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        [$key, $retryAfter] = $this->window($bucket);

        return (int)$this->cache->load($key) >= $limit ? $retryAfter : 0;
    }

    /**
     * @return array{0: string, 1: int} cache key, seconds left in the window (≥ 1)
     */
    private function window(string $bucket): array
    {
        $now = ($this->clock)();
        $start = intdiv($now, self::WINDOW) * self::WINDOW;

        return [self::KEY_PREFIX . sha1($bucket) . '_' . $start, max(1, $start + self::WINDOW - $now)];
    }
}
