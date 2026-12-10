<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Http;

use Beehexa\McpServer\Model\Http\InvalidBodyException;
use Beehexa\McpServer\Model\Http\JsonRpcBodyParser;
use PHPUnit\Framework\TestCase;

class JsonRpcBodyParserTest extends TestCase
{
    private JsonRpcBodyParser $parser;

    protected function setUp(): void
    {
        $this->parser = new JsonRpcBodyParser();
    }

    public function testParsesSingleMessage(): void
    {
        $msg = $this->parser->parse('{"jsonrpc":"2.0","id":1,"method":"ping"}');
        $this->assertSame('ping', $msg['method']);
    }

    public function testParsesBatch(): void
    {
        $batch = $this->parser->parse('[{"jsonrpc":"2.0","id":1,"method":"ping"}]');
        $this->assertCount(1, $batch);
    }

    /**
     * @dataProvider invalidBodies
     */
    public function testRejectsInvalidBodies(string $body, ?string $contentLength, int $expectedCode): void
    {
        try {
            $this->parser->parse($body, $contentLength);
            $this->fail('Expected InvalidBodyException');
        } catch (InvalidBodyException $e) {
            $this->assertSame($expectedCode, $e->getJsonRpcCode());
        }
    }

    public static function invalidBodies(): array
    {
        $tooBig = str_repeat('a', JsonRpcBodyParser::MAX_BYTES + 1);

        return [
            'not json' => ['not-json', null, InvalidBodyException::PARSE_ERROR],
            'empty' => ['  ', null, InvalidBodyException::PARSE_ERROR],
            'truncated json' => ['{"jsonrpc":"2.0",', null, InvalidBodyException::PARSE_ERROR],
            'scalar' => ['42', null, InvalidBodyException::INVALID_REQUEST],
            'string' => ['"hi"', null, InvalidBodyException::INVALID_REQUEST],
            'empty array' => ['[]', null, InvalidBodyException::INVALID_REQUEST],
            'body over cap' => [$tooBig, null, InvalidBodyException::INVALID_REQUEST],
            'content-length over cap' => ['{}', (string)(JsonRpcBodyParser::MAX_BYTES + 1), InvalidBodyException::INVALID_REQUEST],
            'too deep' => [str_repeat('[', 100) . str_repeat(']', 100), null, InvalidBodyException::PARSE_ERROR],
        ];
    }
}
