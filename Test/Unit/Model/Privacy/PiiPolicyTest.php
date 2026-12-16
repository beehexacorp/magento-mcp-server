<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Privacy;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Privacy\PiiPolicy;
use PHPUnit\Framework\TestCase;

class PiiPolicyTest extends TestCase
{
    /**
     * @dataProvider cases
     */
    public function testIsExposed(bool $storeSwitch, ?bool $tokenAllows, bool $expected): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isPiiExposed')->willReturn($storeSwitch);
        $context = new RequestContext();
        if ($tokenAllows !== null) {
            $context->setToken(new Token(1, 't', '', '2026-12-16 00:00:00', allowPii: $tokenAllows));
        }

        $this->assertSame($expected, (new PiiPolicy($config, $context))->isExposed());
    }

    public static function cases(): array
    {
        return [
            'switch on, token allowed' => [true, true, true],
            'switch on, token not allowed' => [true, false, false],
            'switch off, token allowed' => [false, true, false],
            'switch off, token not allowed' => [false, false, false],
            'switch on, no token' => [true, null, false],
        ];
    }
}
