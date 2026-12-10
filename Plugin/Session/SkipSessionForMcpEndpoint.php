<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Plugin\Session;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Session\SessionStartChecker;

/**
 * MCP clients are stateless API callers that never send cookies back. Without
 * this, every call would start a PHP session (new PHPSESSID, a session file or
 * Redis key, and the session lock held for the whole request). Same mechanism
 * Magento_Paypal uses for its transparent-redirect URLs.
 */
class SkipSessionForMcpEndpoint
{
    public function __construct(private readonly HttpRequest $request)
    {
    }

    public function afterCheck(SessionStartChecker $subject, bool $result): bool
    {
        if (!$result) {
            return false;
        }

        // Match the route segment anywhere, so a store-code prefix (web/url/use_store) still matches.
        return !preg_match('#(^|/)beehexa-mcp(/|$)#', (string)$this->request->getPathInfo());
    }
}
