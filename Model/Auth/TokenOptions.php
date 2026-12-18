<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Beehexa\McpServer\Model\Tool\ToolPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Validates token restrictions coming from the admin form or the CLI.
 */
class TokenOptions
{
    public function __construct(
        private readonly ToolPool $toolPool,
        private readonly StoreManagerInterface $storeManager,
        private readonly IpAllowlist $ipAllowlist
    ) {
    }

    /**
     * @param list<string>|string|null $tools list, or comma-separated; empty = no restriction
     * @return list<string>|null null = every tool
     * @throws LocalizedException on an unknown tool name
     */
    public function tools(array|string|null $tools): ?array
    {
        $list = $this->toList($tools);
        if ($list === []) {
            return null;
        }
        $known = $this->toolPool->names();
        $unknown = array_diff($list, $known);
        if ($unknown !== []) {
            throw new LocalizedException(__(
                'Unknown tool(s): %1. Known: %2.',
                implode(', ', $unknown),
                implode(', ', $known)
            ));
        }

        return $list;
    }

    /**
     * @param list<string>|string|null $websites website codes, list or comma-separated; empty = no restriction
     * @return list<string>|null null = every website
     * @throws LocalizedException on an unknown website code
     */
    public function websites(array|string|null $websites): ?array
    {
        $list = $this->toList($websites);
        if ($list === []) {
            return null;
        }
        $known = array_keys($this->websiteOptions());
        $unknown = array_diff($list, $known);
        if ($unknown !== []) {
            throw new LocalizedException(__(
                'Unknown website code(s): %1. Known: %2.',
                implode(', ', $unknown),
                implode(', ', $known)
            ));
        }

        return $list;
    }

    /**
     * @return array<string, string> website code => name
     */
    public function websiteOptions(): array
    {
        $out = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $out[(string)$website->getCode()] = (string)$website->getName();
        }

        return $out;
    }

    /**
     * @return int|null requests per minute; null = the global default
     * @throws LocalizedException
     */
    /**
     * @param list<string>|string|null $ips IPs / CIDR ranges, list or comma/space-separated; empty = any address
     * @return list<string>|null null = any address
     * @throws LocalizedException on an unparsable entry
     */
    public function ips(array|string|null $ips): ?array
    {
        return $this->ipAllowlist->normalize($ips);
    }

    public function rateLimit(?string $value): ?int
    {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (!ctype_digit($value) || (int)$value < 1) {
            throw new LocalizedException(__('Rate limit must be a whole number of requests per minute, at least 1.'));
        }

        return (int)$value;
    }

    /**
     * @param list<string>|string|null $value
     * @return list<string>
     */
    private function toList(array|string|null $value): array
    {
        if ($value === null) {
            return [];
        }
        $items = is_array($value) ? $value : explode(',', $value);

        return array_values(array_unique(array_filter(array_map(static fn ($v): string => trim((string)$v), $items), 'strlen')));
    }
}
