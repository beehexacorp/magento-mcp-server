<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool;

use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Config;

/**
 * Every MCP tool of the module (declared in di.xml), and the subset a request may use.
 */
class ToolPool
{
    /**
     * @param array<string, ToolInterface> $tools keyed by tool name
     */
    public function __construct(
        private readonly Config $config,
        private readonly array $tools = []
    ) {
    }

    /**
     * @return array<string, ToolInterface> name => tool
     */
    public function all(): array
    {
        $byName = [];
        foreach ($this->tools as $tool) {
            if (!$tool instanceof ToolInterface || !method_exists($tool, 'execute')) {
                throw new \LogicException(sprintf('MCP tool %s must implement %s and execute().', get_debug_type($tool), ToolInterface::class));
            }
            $byName[$tool->getName()] = $tool;
        }
        ksort($byName);

        return $byName;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->all());
    }

    /**
     * Tools for a request: all, minus those disabled in configuration, limited to the token's allowlist.
     *
     * @return array<string, ToolInterface>
     */
    public function forToken(?Token $token): array
    {
        if ($token === null) {
            return []; // unauthenticated: nothing (the endpoint never gets here without a token)
        }
        $disabled = array_flip($this->config->getDisabledTools());
        $allowed = $token->allowedTools === null ? null : array_flip($token->allowedTools);

        return array_filter(
            $this->all(),
            static fn (string $name): bool => !isset($disabled[$name]) && ($allowed === null || isset($allowed[$name])),
            ARRAY_FILTER_USE_KEY
        );
    }
}
