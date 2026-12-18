<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Auth;

use Beehexa\McpServer\Model\Auth\IpAllowlist;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class IpAllowlistTest extends TestCase
{
    private IpAllowlist $allowlist;

    protected function setUp(): void
    {
        $this->allowlist = new IpAllowlist();
    }

    public function testNormalizeAcceptsAddressesAndRangesInAnySeparator(): void
    {
        $this->assertSame(
            ['203.0.113.9', '203.0.113.0/24', '2001:db8::/32', '2001:db8::1'],
            $this->allowlist->normalize("203.0.113.9, 203.0.113.0/24;2001:DB8::/32\n2001:db8:0:0::1 203.0.113.9")
        );
    }

    public function testEmptyMeansNoRestriction(): void
    {
        $this->assertNull($this->allowlist->normalize(''));
        $this->assertNull($this->allowlist->normalize(null));
        $this->assertNull($this->allowlist->normalize([' ', '']));
    }

    public function testFullLengthPrefixIsStoredAsPlainAddress(): void
    {
        $this->assertSame(['10.0.0.1'], $this->allowlist->normalize('10.0.0.1/32'));
    }

    /**
     * @dataProvider badEntries
     */
    public function testRejectsBadEntries(string $entry): void
    {
        $this->expectException(LocalizedException::class);
        $this->allowlist->normalize($entry);
    }

    public static function badEntries(): array
    {
        return [
            ['shop.example'], ['10.0.0.256'], ['10.0.0.0/33'], ['2001:db8::/129'], ['10.0.0.0/x'], ['10.0.0.0/-1'],
        ];
    }

    public function testTooManyEntries(): void
    {
        $this->expectException(LocalizedException::class);
        $this->allowlist->normalize(array_map(static fn (int $i): string => '10.0.' . $i . '.1', range(1, IpAllowlist::MAX_ENTRIES + 1)));
    }

    /**
     * @dataProvider matchCases
     */
    public function testMatches(string $client, array $list, bool $expected): void
    {
        $this->assertSame($expected, $this->allowlist->matches($client, $list));
    }

    public static function matchCases(): array
    {
        return [
            'exact v4' => ['203.0.113.9', ['203.0.113.9'], true],
            'other v4' => ['203.0.113.10', ['203.0.113.9'], false],
            'in /24' => ['203.0.113.200', ['203.0.113.0/24'], true],
            'outside /24' => ['203.0.114.1', ['203.0.113.0/24'], false],
            'odd prefix /20 in' => ['10.0.15.255', ['10.0.0.0/20'], true],
            'odd prefix /20 out' => ['10.0.16.0', ['10.0.0.0/20'], false],
            '/0 matches all v4' => ['8.8.8.8', ['0.0.0.0/0'], true],
            'v6 exact' => ['2001:db8::1', ['2001:db8::1'], true],
            'v6 range' => ['2001:db8:abcd::7', ['2001:db8::/32'], true],
            'v6 outside' => ['2001:db9::7', ['2001:db8::/32'], false],
            'v6 with zone' => ['fe80::1%eth0', ['fe80::/10'], true],
            'v4 client vs v6 list' => ['10.0.0.1', ['::/0'], false],
            'unparsable client' => ['unknown', ['0.0.0.0/0'], false],
            'unparsable stored entry ignored' => ['10.0.0.1', ['garbage', '10.0.0.1'], true],
            'second entry' => ['10.0.0.1', ['192.0.2.1', '10.0.0.0/8'], true],
        ];
    }
}
