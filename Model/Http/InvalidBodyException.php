<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Http;

/**
 * Raised when the raw POST body cannot be accepted as a JSON-RPC message.
 * Carries the JSON-RPC error code to send back (HTTP status is always 400).
 */
class InvalidBodyException extends \RuntimeException
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;

    public function __construct(string $message, private readonly int $jsonRpcCode)
    {
        parent::__construct($message);
    }

    public function getJsonRpcCode(): int
    {
        return $this->jsonRpcCode;
    }
}
