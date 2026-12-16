<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Config\Source;

use Beehexa\McpServer\Model\Tool\ToolPool;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * The module's MCP tools, for multiselects.
 */
class Tools implements OptionSourceInterface
{
    public function __construct(private readonly ToolPool $toolPool)
    {
    }

    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->toolPool->all() as $name => $tool) {
            $options[] = ['value' => $name, 'label' => sprintf('%s (%s)', $tool->getTitle(), $name)];
        }

        return $options;
    }
}
