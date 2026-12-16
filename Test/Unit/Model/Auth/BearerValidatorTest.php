<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Auth;

use Beehexa\McpServer\Model\Auth\BearerValidator;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Auth\TokenRepository;
use Magento\Framework\App\Request\Http as HttpRequest;
use PHPUnit\Framework\TestCase;

class BearerValidatorTest extends TestCase
{
    private const GOOD = 'bhxmcp_good';

    /**
     * @dataProvider headers
     */
    public function testFromRequest(string|false $authorization, bool $expected): void
    {
        $tokens = $this->createMock(TokenRepository::class);
        $tokens->method('findActiveByRaw')->willReturnCallback(
            static fn (string $raw): ?Token => $raw === self::GOOD ? new Token(7, 'test', 'good', '2026-12-16 00:00:00') : null
        );

        $request = $this->createMock(HttpRequest::class);
        $request->method('getHeader')->with('Authorization')->willReturn($authorization);

        $token = (new BearerValidator($tokens))->authenticate($request);
        $this->assertSame($expected, $token !== null);
        if ($expected) {
            $this->assertSame(7, $token->id);
        }
    }

    public static function headers(): array
    {
        return [
            'valid' => ['Bearer ' . self::GOOD, true],
            'scheme is case-insensitive' => ['bearer ' . self::GOOD, true],
            'extra spaces' => ['Bearer   ' . self::GOOD . '  ', true],
            'missing header' => [false, false],
            'empty header' => ['', false],
            'wrong token' => ['Bearer bhxmcp_bad', false],
            'basic auth' => ['Basic ' . base64_encode('a:b'), false],
            'scheme only' => ['Bearer', false],
            'token without scheme' => [self::GOOD, false],
        ];
    }
}
