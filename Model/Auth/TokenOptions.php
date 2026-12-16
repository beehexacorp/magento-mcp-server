<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Beehexa\McpServer\Model\Tool\ToolPool;
use Magento\Framework\Exception\LocalizedException;

/**
 * Validates token restrictions coming from the admin form or the CLI.
 */
class TokenOptions
{
    public function __construct(private readonly ToolPool $toolPool)
    {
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
