<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Input;

use Beehexa\McpServer\Model\Input\DateRange;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;

class DateRangeTest extends TestCase
{
    private function inRange(array $r, string $utc): bool
    {
        return $utc >= $r['from_utc'] && $utc < $r['to_utc_exclusive'];
    }

    public function testOrderAt2330LocalIsInsideTodayInNegativeOffsetZone(): void
    {
        // Chicago is UTC-6 in December: 23:30 local on Dec 10 is 05:30 UTC on Dec 11.
        $now = new \DateTimeImmutable('2026-12-10 23:45:00', new \DateTimeZone('America/Chicago'));
        $r = (new DateRange())->resolve('2026-12-10', '2026-12-10', 'America/Chicago', $now);

        $this->assertSame('2026-12-10 06:00:00', $r['from_utc']);
        $this->assertSame('2026-12-11 06:00:00', $r['to_utc_exclusive']);
        $this->assertTrue($this->inRange($r, '2026-12-11 05:30:00'), '23:30 local Dec 10 belongs to Dec 10');
        $this->assertFalse($this->inRange($r, '2026-12-10 05:30:00'), '23:30 local Dec 9 does not');
    }

    public function testOrderAt0030LocalIsInsideTodayInPositiveOffsetZone(): void
    {
        // Ho Chi Minh is UTC+7: 00:30 local on Dec 10 is 17:30 UTC on Dec 9.
        $now = new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('Asia/Ho_Chi_Minh'));
        $r = (new DateRange())->resolve('2026-12-10', '2026-12-10', 'Asia/Ho_Chi_Minh', $now);

        $this->assertTrue($this->inRange($r, '2026-12-09 17:30:00'));
        $this->assertFalse($this->inRange($r, '2026-12-09 16:30:00'), '23:30 local Dec 9 is yesterday');
    }

    public function testNoDatesDefaultsToLastSevenDaysIncludingToday(): void
    {
        $now = new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('UTC'));
        $r = (new DateRange())->resolve(null, null, 'UTC', $now);

        $this->assertSame('2026-12-04', $r['date_from']);
        $this->assertSame('2026-12-10', $r['date_to']);
        $this->assertSame(7, $r['days']);
    }

    public function testOnlyFromRunsToToday(): void
    {
        $now = new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('UTC'));
        $r = (new DateRange())->resolve('2026-12-01', null, 'UTC', $now);

        $this->assertSame('2026-12-10', $r['date_to']);
    }

    public function testOnlyToCoversSevenDaysEndingThere(): void
    {
        $now = new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('UTC'));
        $r = (new DateRange())->resolve(null, '2026-11-30', 'UTC', $now);

        $this->assertSame('2026-11-24', $r['date_from']);
    }

    public function testNinetyDaysIsAllowed(): void
    {
        $now = new \DateTimeImmutable('2026-12-10', new \DateTimeZone('UTC'));
        $r = (new DateRange())->resolve('2026-09-12', '2026-12-10', 'UTC', $now);

        $this->assertSame(90, $r['days']);
    }

    /**
     * @dataProvider invalidRanges
     */
    public function testInvalidRangesAreToolErrors(?string $from, ?string $to, string $message): void
    {
        $now = new \DateTimeImmutable('2026-12-10', new \DateTimeZone('UTC'));
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage($message);
        (new DateRange())->resolve($from, $to, 'UTC', $now);
    }

    public static function invalidRanges(): array
    {
        return [
            '91 days' => ['2026-09-11', '2026-12-10', '90 days'],
            'from after to' => ['2026-12-10', '2026-12-01', 'after'],
            'not a date' => ['last week', null, 'YYYY-MM-DD'],
            'impossible date' => ['2026-02-30', null, 'YYYY-MM-DD'],
            'from only, too far back' => ['2026-01-01', null, '90 days'],
        ];
    }
}
