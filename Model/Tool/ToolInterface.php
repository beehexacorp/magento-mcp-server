<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Tool;

/**
 * A read-only MCP tool. Implementations also expose a public `execute(...)` method whose
 * parameter names match the input schema's properties; the SDK maps call arguments by name.
 * Failures the agent should see (unknown SKU, bad input) are thrown as
 * \Mcp\Server\Exception\ToolCallException; anything else becomes a generic internal error.
 *
 * Every tool is registered with readOnlyHint=true — there is no write tool.
 */
interface ToolInterface
{
    public function getName(): string;

    public function getTitle(): string;

    public function getDescription(): string;

    /**
     * @return array<string, mixed> JSON Schema of the arguments object
     */
    public function getInputSchema(): array;
}
