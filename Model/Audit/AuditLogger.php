<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Audit;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Http\RateLimiter;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Writes beehexa_mcp_audit_log. Never throws: a logging failure must not fail the MCP request.
 *
 * Noise control: `ping` and `notifications/*` are not recorded; failed logins and rate-limited
 * requests are recorded at most once per minute per IP / per token.
 */
class AuditLogger
{
    public const TABLE = 'beehexa_mcp_audit_log';

    public const OK = 'ok';
    public const TOOL_ERROR = 'tool_error';
    public const RPC_ERROR = 'rpc_error';
    public const RATE_LIMITED = 'rate_limited';
    public const UNAUTHORIZED = 'unauthorized';

    private const MAX_ARGUMENTS = 2048;
    private const MAX_MESSAGE = 255;
    private const MAX_USER_AGENT = 255;
    /** Failed-login rows per minute across all IPs. */
    public const MAX_UNAUTHORIZED_PER_MINUTE = 60;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly RateLimiter $rateLimiter,
        private readonly LoggerInterface $logger,
        private readonly RequestContext $requestContext
    ) {
    }

    public function unauthorized(string $ip, ?string $userAgent, int $httpStatus, float $startedAt, string $reason = 'Unauthorized'): void
    {
        // Per IP once a minute, and a global cap so rotating IPs cannot flood the table.
        if ($this->once('unauthorized:' . $ip) && $this->within('unauthorized:*', self::MAX_UNAUTHORIZED_PER_MINUTE)) {
            $this->write(null, $ip, $userAgent, null, null, null, self::UNAUTHORIZED, $httpStatus, $reason, $startedAt, false);
        }
    }

    public function rateLimited(Token $token, string $ip, ?string $userAgent, float $startedAt): void
    {
        if ($this->once('rate_limited:' . $token->id)) {
            $this->write($token, $ip, $userAgent, null, null, null, self::RATE_LIMITED, 429, 'Rate limit exceeded', $startedAt, false);
        }
    }

    /**
     * An authenticated request that reached (or was refused before) the MCP server.
     *
     * @param array<mixed>|null $message decoded JSON-RPC request, null when the body was invalid
     * @param string|null $responseBody JSON or SSE body sent back
     */
    public function request(
        Token $token,
        string $ip,
        ?string $userAgent,
        ?array $message,
        int $httpStatus,
        ?string $responseBody,
        float $startedAt,
        bool $piiReturned,
        ?string $error = null
    ): void {
        $method = is_array($message) && is_string($message['method'] ?? null) ? $message['method'] : null;
        if ($message !== null && ($method === null || $method === 'ping' || str_starts_with($method, 'notifications/'))) {
            return; // client responses, keep-alives and notifications
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $tool = $method === 'tools/call' && is_string($params['name'] ?? null) ? $params['name'] : null;
        $arguments = $tool !== null && array_key_exists('arguments', $params)
            ? $this->truncate((string)json_encode($params['arguments'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), self::MAX_ARGUMENTS)
            : null;

        [$outcome, $detail] = $error !== null ? [self::RPC_ERROR, $error] : self::outcome($httpStatus, $responseBody);

        $this->write($token, $ip, $userAgent, $method, $tool, $arguments, $outcome, $httpStatus, $detail, $startedAt, $piiReturned);
    }

    /**
     * @return array{0: string, 1: string|null} outcome, error message
     */
    public static function outcome(int $httpStatus, ?string $body): array
    {
        $decoded = self::decodeResponse((string)$body);
        if (is_array($decoded['error'] ?? null)) {
            return [self::RPC_ERROR, (string)($decoded['error']['message'] ?? 'Error')];
        }
        if (($decoded['result']['isError'] ?? false) === true) {
            $text = $decoded['result']['content'][0]['text'] ?? null;

            return [self::TOOL_ERROR, is_string($text) ? $text : 'Tool error'];
        }
        if ($httpStatus >= 400) {
            return [self::RPC_ERROR, 'HTTP ' . $httpStatus];
        }

        return [self::OK, null];
    }

    /**
     * JSON body, or the last `data:` event of an SSE body.
     *
     * @return array<mixed>|null
     */
    private static function decodeResponse(string $body): ?array
    {
        $body = trim($body);
        if ($body === '') {
            return null;
        }
        if ($body[0] !== '{' && preg_match_all('/^data:\s?(.*)$/m', $body, $m)) {
            $body = (string)end($m[1]);
        }
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function write(
        ?Token $token,
        string $ip,
        ?string $userAgent,
        ?string $method,
        ?string $tool,
        ?string $arguments,
        string $outcome,
        int $httpStatus,
        ?string $error,
        float $startedAt,
        bool $piiReturned
    ): void {
        try {
            if (!$this->config->isAuditEnabled()) {
                return;
            }
            $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), [
                'created_at' => gmdate('Y-m-d H:i:s', (int)$startedAt),
                'token_id' => $token?->id,
                'token_name' => $token?->name,
                'admin_username' => $this->requestContext->getGrant()?->username,
                'client_name' => $this->requestContext->getGrant()?->clientName,
                'remote_ip' => $this->truncate($ip, 45),
                'user_agent' => $userAgent === null ? null : $this->truncate($userAgent, self::MAX_USER_AGENT),
                'rpc_method' => $method === null ? null : $this->truncate($method, 64),
                'tool_name' => $tool === null ? null : $this->truncate($tool, 64),
                'arguments' => $arguments,
                'outcome' => $outcome,
                'http_status' => $httpStatus,
                'error_message' => $error === null ? null : $this->truncate($error, self::MAX_MESSAGE),
                'duration_ms' => max(0, (int)round((microtime(true) - $startedAt) * 1000)),
                'pii_returned' => (int)$piiReturned,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Beehexa_McpServer: could not write the audit log', ['exception' => $e]);
        }
    }

    /** True the first time in the current minute for this key. */
    private function once(string $key): bool
    {
        return $this->within($key, 1);
    }

    /** True for the first $limit times in the current minute for this key. */
    private function within(string $key, int $limit): bool
    {
        try {
            return $this->rateLimiter->hit('audit:' . $key, $limit) === 0;
        } catch (\Throwable) {
            return true;
        }
    }

    private function truncate(string $value, int $chars): string
    {
        return mb_strlen($value) > $chars ? mb_substr($value, 0, $chars - 1) . '…' : $value;
    }
}
