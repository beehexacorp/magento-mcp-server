<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Model\Tool;

use Beehexa\McpServer\Model\Auth\Token;
use Beehexa\McpServer\Model\Config;
use Beehexa\McpServer\Model\Tool\ToolInterface;
use Beehexa\McpServer\Model\Tool\ToolPool;
use PHPUnit\Framework\TestCase;

class ToolPoolTest extends TestCase
{
    /**
     * @dataProvider cases
     * @param list<string> $disabled
     * @param list<string>|null $tokenTools
     * @param list<string> $expected
     */
    public function testForToken(array $disabled, ?array $tokenTools, array $expected): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getDisabledTools')->willReturn($disabled);
        $pool = new ToolPool($config, [$this->tool('c_tool'), $this->tool('a_tool'), $this->tool('b_tool')]);
        $token = new Token(1, 't', '', '2026-12-16 00:00:00', allowedTools: $tokenTools);

        $this->assertSame($expected, array_keys($pool->forToken($token)));
    }

    public static function cases(): array
    {
        return [
            'no restriction, sorted by name' => [[], null, ['a_tool', 'b_tool', 'c_tool']],
            'globally disabled' => [['b_tool'], null, ['a_tool', 'c_tool']],
            'token allowlist' => [[], ['c_tool', 'a_tool'], ['a_tool', 'c_tool']],
            'global disable wins over token allowlist' => [['a_tool'], ['a_tool', 'c_tool'], ['c_tool']],
            'empty allowlist = nothing (fail closed)' => [[], [], []],
            'unknown name in allowlist is ignored' => [[], ['gone_tool', 'b_tool'], ['b_tool']],
        ];
    }

    public function testNoTokenGetsNoTools(): void
    {
        $pool = new ToolPool($this->createMock(Config::class), [$this->tool('a_tool')]);

        $this->assertSame([], $pool->forToken(null));
    }

    public function testRejectsNonTool(): void
    {
        $this->expectException(\LogicException::class);
        (new ToolPool($this->createMock(Config::class), [new \stdClass()]))->all();
    }

    private function tool(string $name): ToolInterface
    {
        return new class($name) implements ToolInterface {
            public function __construct(private readonly string $name)
            {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getTitle(): string
            {
                return $this->name;
            }

            public function getDescription(): string
            {
                return '';
            }

            public function getInputSchema(): array
            {
                return ['type' => 'object'];
            }

            public function execute(): array
            {
                return [];
            }
        };
    }
}
