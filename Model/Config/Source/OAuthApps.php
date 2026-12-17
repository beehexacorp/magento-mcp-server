<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * AI apps a store may let staff connect (matched by their OAuth redirect URIs / client ids).
 */
class OAuthApps implements OptionSourceInterface
{
    public const CLAUDE = 'claude';
    public const CHATGPT = 'chatgpt';
    public const CLAUDE_CODE = 'claude_code';

    public function toOptionArray(): array
    {
        return [
            ['value' => self::CLAUDE, 'label' => __('Claude (claude.ai, Claude Desktop, mobile)')],
            ['value' => self::CHATGPT, 'label' => __('ChatGPT')],
            ['value' => self::CLAUDE_CODE, 'label' => __('Claude Code')],
        ];
    }
}
