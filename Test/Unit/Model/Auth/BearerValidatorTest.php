<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Auth;

use Beehexa\McpServer\Model\Auth\BearerValidator;
use Beehexa\McpServer\Model\Auth\TokenManager;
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
        $tokens = $this->createMock(TokenManager::class);
        $tokens->method('verify')->willReturnCallback(static fn (string $raw): bool => $raw === self::GOOD);

        $request = $this->createMock(HttpRequest::class);
        $request->method('getHeader')->with('Authorization')->willReturn($authorization);

        $this->assertSame($expected, (new BearerValidator($tokens))->fromRequest($request));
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
