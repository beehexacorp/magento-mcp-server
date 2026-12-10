<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Auth;

use Magento\Framework\App\Request\Http as HttpRequest;

/**
 * Checks the `Authorization: Bearer <token>` header against the stored token.
 */
class BearerValidator
{
    public function __construct(private readonly TokenManager $tokenManager)
    {
    }

    public function fromRequest(HttpRequest $request): bool
    {
        $header = $request->getHeader('Authorization');
        if (!is_string($header) || !preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m)) {
            return false;
        }

        return $this->tokenManager->verify($m[1]);
    }
}
