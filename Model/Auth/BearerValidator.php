<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Magento\Framework\App\Request\Http as HttpRequest;

/**
 * Resolves the `Authorization: Bearer <token>` header to an active token.
 */
class BearerValidator
{
    public function __construct(private readonly TokenRepository $tokens)
    {
    }

    public function authenticate(HttpRequest $request): ?Token
    {
        $header = $request->getHeader('Authorization');
        if (!is_string($header) || !preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m)) {
            return null;
        }

        return $this->tokens->findActiveByRaw($m[1]);
    }
}
