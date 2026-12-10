<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Http;

/**
 * Validates the raw POST body before it reaches the MCP transport:
 * bounded size, valid JSON, and a JSON object or batch array (never a scalar).
 */
class JsonRpcBodyParser
{
    /** Read-only tool calls are tiny; anything bigger is rejected without decoding. */
    public const MAX_BYTES = 262144; // 256 KiB

    private const MAX_DEPTH = 64;

    /**
     * @param string $body Raw request body
     * @param string|int|null $contentLength Content-Length header, checked first so we can refuse early
     * @return array<mixed> Decoded JSON-RPC message (object) or batch (list)
     * @throws InvalidBodyException
     */
    public function parse(string $body, string|int|null $contentLength = null): array
    {
        if ($contentLength !== null && $contentLength !== '' && (int)$contentLength > self::MAX_BYTES) {
            throw new InvalidBodyException('Request body too large', InvalidBodyException::INVALID_REQUEST);
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new InvalidBodyException('Request body too large', InvalidBodyException::INVALID_REQUEST);
        }
        if (trim($body) === '') {
            throw new InvalidBodyException('Parse error: empty body', InvalidBodyException::PARSE_ERROR);
        }

        try {
            $decoded = json_decode($body, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidBodyException('Parse error', InvalidBodyException::PARSE_ERROR);
        }

        if (!is_array($decoded) || $decoded === []) {
            throw new InvalidBodyException('Invalid Request', InvalidBodyException::INVALID_REQUEST);
        }

        return $decoded;
    }
}
