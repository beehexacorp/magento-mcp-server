<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Input;

use Mcp\Server\Exception\ToolCallException;

/**
 * Turns store-local calendar dates (inclusive) into a UTC half-open interval for
 * filtering sales_order.created_at, which Magento stores in UTC.
 *
 * Always bounded: no dates → the last 7 days including today; one date → 7 days
 * ending at date_to, or date_from..today; never more than 90 days.
 */
class DateRange
{
    public const MAX_DAYS = 90;
    public const DEFAULT_DAYS = 7;

    private const FORMAT = 'Y-m-d';
    private const DB_FORMAT = 'Y-m-d H:i:s';

    /**
     * @return array{date_from: string, date_to: string, days: int, timezone: string, from_utc: string, to_utc_exclusive: string}
     * @throws ToolCallException
     */
    public function resolve(?string $dateFrom, ?string $dateTo, string $timezone, ?\DateTimeImmutable $now = null): array
    {
        $tz = new \DateTimeZone($timezone);
        $today = ($now ?? new \DateTimeImmutable('now'))->setTimezone($tz)->setTime(0, 0);

        $from = $this->parse($dateFrom, 'date_from', $tz);
        $to = $this->parse($dateTo, 'date_to', $tz);

        if ($from === null && $to === null) {
            $to = $today;
            $from = $today->modify('-' . (self::DEFAULT_DAYS - 1) . ' days');
        } elseif ($from === null) {
            $from = $to->modify('-' . (self::DEFAULT_DAYS - 1) . ' days');
        } elseif ($to === null) {
            $to = max($today, $from);
        }

        if ($from > $to) {
            throw new ToolCallException(sprintf('date_from (%s) is after date_to (%s).', $from->format(self::FORMAT), $to->format(self::FORMAT)));
        }

        // Calendar-day count; DST-safe because both ends are local midnights.
        $days = (int)$from->diff($to)->days + 1;
        if ($days > self::MAX_DAYS) {
            throw new ToolCallException(sprintf(
                'Date range %s..%s is %d days; the maximum is %d days. Narrow the range.',
                $from->format(self::FORMAT),
                $to->format(self::FORMAT),
                $days,
                self::MAX_DAYS
            ));
        }

        $utc = new \DateTimeZone('UTC');

        return [
            'date_from' => $from->format(self::FORMAT),
            'date_to' => $to->format(self::FORMAT),
            'days' => $days,
            'timezone' => $tz->getName(),
            'from_utc' => $from->setTimezone($utc)->format(self::DB_FORMAT),
            'to_utc_exclusive' => $to->modify('+1 day')->setTimezone($utc)->format(self::DB_FORMAT),
        ];
    }

    private function parse(?string $value, string $name, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        $date = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, $tz);
        if ($date === false || $date->format(self::FORMAT) !== $value) {
            throw new ToolCallException(sprintf('%s must be a date in YYYY-MM-DD format, got "%s".', $name, $value));
        }

        return $date;
    }
}
