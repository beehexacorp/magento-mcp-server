<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Http;

use Beehexa\McpServer\Model\Http\RateLimiter;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;

class RateLimiterTest extends TestCase
{
    private int $now = 1797400040; // 20 s into a 60 s window (1797400020 is a window start)
    /** @var array<string, string> */
    private array $store = [];

    private function limiter(): RateLimiter
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn (string $k) => $this->store[$k] ?? false);
        $cache->method('save')->willReturnCallback(function (string $v, string $k) {
            $this->store[$k] = $v;
            return true;
        });

        return new RateLimiter($cache, fn (): int => $this->now);
    }

    public function testRefusesAfterLimitWithRetryAfterUntilWindowEnd(): void
    {
        $rl = $this->limiter();
        $this->assertSame([0, 0, 0], [$rl->hit('t1', 3), $rl->hit('t1', 3), $rl->hit('t1', 3)]);
        $this->assertSame(40, $rl->hit('t1', 3));
        $this->assertSame(40, $rl->exceeded('t1', 3));
    }

    public function testBucketsAreIndependent(): void
    {
        $rl = $this->limiter();
        $rl->hit('t1', 1);
        $this->assertSame(0, $rl->hit('t2', 1));
        $this->assertNotSame(0, $rl->hit('t1', 1));
    }

    public function testNextWindowStartsFresh(): void
    {
        $rl = $this->limiter();
        $rl->hit('t1', 1);
        $this->now += 40;
        $this->assertSame(0, $rl->hit('t1', 1));
    }

    public function testZeroMeansUnlimitedAndExceededDoesNotCount(): void
    {
        $rl = $this->limiter();
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0, $rl->hit('t1', 0));
            $this->assertSame(0, $rl->exceeded('t2', 1));
        }
        $this->assertSame(0, $rl->hit('t2', 1));
    }
}
