<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Magento\Framework\Exception\LocalizedException;

/**
 * Source-address restriction of a static token: a list of IPv4/IPv6 addresses and CIDR ranges.
 *
 * Matched against the client IP Magento sees (REMOTE_ADDR, or the trusted proxy header when the
 * web server / RemoteAddress is set up for it). Behind a CDN that is not configured, every client
 * shares the CDN's address, so the README tells admins to fix that first.
 */
class IpAllowlist
{
    public const MAX_ENTRIES = 50;

    /**
     * Validates and normalises a list (or comma/space/newline-separated string) of entries.
     *
     * @param list<string>|string|null $entries
     * @return list<string>|null null = no restriction
     * @throws LocalizedException on an unparsable entry
     */
    public function normalize(array|string|null $entries): ?array
    {
        $list = is_array($entries) ? $entries : (preg_split('/[\s,;]+/', (string)$entries) ?: []);
        $out = [];
        foreach ($list as $entry) {
            $entry = trim((string)$entry);
            if ($entry === '') {
                continue;
            }
            [$ip, $bits] = self::parse($entry) ?? throw new LocalizedException(__(
                'Not an IP address or CIDR range: "%1". Examples: 203.0.113.9, 203.0.113.0/24, 2001:db8::/32.',
                $entry
            ));
            $out[] = self::format($ip, $bits);
        }
        $out = array_values(array_unique($out));
        if ($out === []) {
            return null;
        }
        if (count($out) > self::MAX_ENTRIES) {
            throw new LocalizedException(__('At most %1 addresses or ranges per token.', self::MAX_ENTRIES));
        }

        return $out;
    }

    /**
     * @param list<string> $allowlist entries as stored (normalised)
     */
    public function matches(string $clientIp, array $allowlist): bool
    {
        $client = self::pack($clientIp);
        if ($client === null) {
            return false;
        }
        foreach ($allowlist as $entry) {
            $parsed = self::parse($entry);
            if ($parsed === null) {
                continue; // an unreadable stored entry never grants access
            }
            [$ip, $bits] = $parsed;
            if (strlen($ip) === strlen($client) && self::prefixEquals($client, $ip, $bits)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: int}|null packed address and prefix length
     */
    private static function parse(string $entry): ?array
    {
        $parts = explode('/', $entry, 2);
        $packed = self::pack($parts[0]);
        if ($packed === null) {
            return null;
        }
        $max = strlen($packed) * 8;
        if (!isset($parts[1])) {
            return [$packed, $max];
        }
        if (!ctype_digit($parts[1]) || (int)$parts[1] > $max) {
            return null;
        }

        return [$packed, (int)$parts[1]];
    }

    private static function format(string $packed, int $bits): string
    {
        $text = inet_ntop($packed);
        $max = strlen($packed) * 8;

        return $bits === $max ? $text : $text . '/' . $bits;
    }

    private static function prefixEquals(string $a, string $b, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return ((ord($a[$bytes]) ^ ord($b[$bytes])) & $mask) === 0;
    }

    /** Packed binary address, or null when the text is not an IP address (no warning raised). */
    private static function pack(string $ip): ?string
    {
        $ip = self::stripZone($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($ip);

        return $packed === false ? null : $packed;
    }

    /** "fe80::1%eth0" → "fe80::1" */
    private static function stripZone(string $ip): string
    {
        return (string)explode('%', trim($ip), 2)[0];
    }
}
