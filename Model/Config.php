<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Module settings. The endpoint is global (default scope only).
 */
class Config
{
    public const XML_PATH_ENABLED = 'beehexa_mcp/general/enabled';
    public const XML_PATH_EXPOSE_PII = 'beehexa_mcp/privacy/expose_pii';
    public const XML_PATH_DISABLED_TOOLS = 'beehexa_mcp/tools/disabled';

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    /**
     * Admin opt-in to include customer contact data, addresses and order comments in tool output.
     */
    public function isPiiExposed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_EXPOSE_PII);
    }

    /**
     * Tools switched off for every token.
     *
     * @return list<string>
     */
    public function getDisabledTools(): array
    {
        $value = (string)$this->scopeConfig->getValue(self::XML_PATH_DISABLED_TOOLS);

        return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
    }
}
