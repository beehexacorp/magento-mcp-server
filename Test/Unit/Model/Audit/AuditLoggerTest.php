<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Audit;

use Beehexa\McpServer\Model\Audit\AuditLogger;
use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Http\RateLimiter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AuditLoggerTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $rows = [];
    private bool $insertFails = false;

    private function logger(bool $enabled = true, int $rateLimiterAnswer = 0): AuditLogger
    {
        $conn = $this->createMock(AdapterInterface::class);
        $conn->method('insert')->willReturnCallback(function (string $table, array $row) {
            if ($this->insertFails) {
                throw new \RuntimeException('db down');
            }
            $this->rows[] = $row;
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($conn);
        $resource->method('getTableName')->willReturnArgument(0);
        $config = $this->createMock(Config::class);
        $config->method('isAuditEnabled')->willReturn($enabled);
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willReturn($rateLimiterAnswer);

        return new AuditLogger($resource, $config, $limiter, $this->createMock(LoggerInterface::class), new RequestContext());
    }

    private function token(): Token
    {
        return new Token(5, 'Claude Code', 'ab12', '2026-12-16 00:00:00');
    }

    /**
     * @dataProvider outcomes
     */
    public function testOutcome(int $status, ?string $body, array $expected): void
    {
        $this->assertSame($expected, AuditLogger::outcome($status, $body));
    }

    public static function outcomes(): array
    {
        return [
            'ok' => [200, '{"jsonrpc":"2.0","id":1,"result":{"content":[],"isError":false}}', ['ok', null]],
            'tool error' => [200, '{"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"No order"}],"isError":true}}', ['tool_error', 'No order']],
            'rpc error' => [200, '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"Tool not found"}}', ['rpc_error', 'Tool not found']],
            'sse, last event decides' => [200, "event: message\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/message\"}\n\nevent: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"isError\":true,\"content\":[{\"type\":\"text\",\"text\":\"boom\"}]}}\n\n", ['tool_error', 'boom']],
            'http error, no body' => [403, '', ['rpc_error', 'HTTP 403']],
            'accepted notification' => [202, null, ['ok', null]],
        ];
    }

    public function testToolCallRow(): void
    {
        $this->logger()->request(
            $this->token(),
            '203.0.113.9',
            'claude-code/2.0',
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_inventory', 'arguments' => ['sku' => '24-MB01']]],
            200,
            '{"jsonrpc":"2.0","id":1,"result":{"isError":false}}',
            microtime(true),
            true
        );

        $this->assertCount(1, $this->rows);
        $row = $this->rows[0];
        $this->assertSame(5, $row['token_id']);
        $this->assertSame('Claude Code', $row['token_name']);
        $this->assertSame('tools/call', $row['rpc_method']);
        $this->assertSame('get_inventory', $row['tool_name']);
        $this->assertSame('{"sku":"24-MB01"}', $row['arguments']);
        $this->assertSame('ok', $row['outcome']);
        $this->assertSame(1, $row['pii_returned']);
        $this->assertSame('203.0.113.9', $row['remote_ip']);
    }

    public function testNoiseIsSkipped(): void
    {
        $logger = $this->logger();
        foreach (['ping', 'notifications/initialized'] as $method) {
            $logger->request($this->token(), 'ip', null, ['jsonrpc' => '2.0', 'method' => $method], 200, '{}', microtime(true), false);
        }
        $logger->request($this->token(), 'ip', null, ['jsonrpc' => '2.0', 'id' => 1, 'result' => []], 202, '', microtime(true), false);

        $this->assertSame([], $this->rows);
    }

    public function testInvalidBodyIsRecordedWithError(): void
    {
        $this->logger()->request($this->token(), 'ip', null, null, 400, null, microtime(true), false, 'Parse error');

        $this->assertSame(['rpc_error', 'Parse error', null], [$this->rows[0]['outcome'], $this->rows[0]['error_message'], $this->rows[0]['rpc_method']]);
    }

    public function testLongArgumentsAreTruncated(): void
    {
        $this->logger()->request(
            $this->token(),
            'ip',
            null,
            ['method' => 'tools/call', 'params' => ['name' => 'find_product', 'arguments' => ['query' => str_repeat('x', 5000)]]],
            200,
            '{}',
            microtime(true),
            false
        );

        $this->assertSame(2048, mb_strlen($this->rows[0]['arguments']));
    }

    public function testUnauthorizedHasPerIpAndGlobalCaps(): void
    {
        $conn = $this->createMock(AdapterInterface::class);
        $conn->method('insert')->willReturnCallback(function (string $t, array $row) {
            $this->rows[] = $row;
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($conn);
        $resource->method('getTableName')->willReturnArgument(0);
        $config = $this->createMock(Config::class);
        $config->method('isAuditEnabled')->willReturn(true);
        $counts = [];
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willReturnCallback(function (string $bucket, int $limit) use (&$counts) {
            $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
            return $counts[$bucket] > $limit ? 30 : 0;
        });
        $logger = new AuditLogger($resource, $config, $limiter, $this->createMock(LoggerInterface::class), new RequestContext());

        $logger->unauthorized('198.51.100.1', null, 401, microtime(true));
        $logger->unauthorized('198.51.100.1', null, 401, microtime(true)); // same IP, same minute
        for ($i = 0; $i < 100; $i++) {
            $logger->unauthorized('2001:db8::' . dechex($i + 1), null, 401, microtime(true)); // rotating IPs
        }

        $this->assertCount(AuditLogger::MAX_UNAUTHORIZED_PER_MINUTE, $this->rows);
    }

    public function testThrottledUnauthorizedAndDisabledAndFailingDbWriteNothingAndNeverThrow(): void
    {
        $this->logger(true, 30)->unauthorized('ip', null, 401, microtime(true));
        $this->logger(true, 30)->rateLimited($this->token(), 'ip', null, microtime(true));
        $this->logger(false)->unauthorized('ip', null, 401, microtime(true));
        $this->assertSame([], $this->rows);

        $this->insertFails = true;
        $this->logger()->unauthorized('ip', null, 401, microtime(true));
        $this->assertSame([], $this->rows);
    }
}
