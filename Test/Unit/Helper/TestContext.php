<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Test\Unit\Helper;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Auth\Token;

/**
 * Request contexts for unit tests (no token = nothing is allowed, so tools need one).
 */
final class TestContext
{
    public static function unrestricted(): RequestContext
    {
        $context = new RequestContext();
        $context->setToken(new Token(1, 'test', '', '2026-12-16 00:00:00'));

        return $context;
    }
}
