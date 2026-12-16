<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Config\Source;

use Beehexa\McpServer\Model\Audit\AuditLogger;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Audit log outcomes, for the grid filter.
 */
class AuditOutcome implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => AuditLogger::OK, 'label' => __('OK')],
            ['value' => AuditLogger::TOOL_ERROR, 'label' => __('Tool error')],
            ['value' => AuditLogger::RPC_ERROR, 'label' => __('Protocol error')],
            ['value' => AuditLogger::RATE_LIMITED, 'label' => __('Rate limited')],
            ['value' => AuditLogger::UNAUTHORIZED, 'label' => __('Unauthorized')],
        ];
    }
}
