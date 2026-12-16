<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Privacy;

use Beehexa\McpServer\Model\Auth\RequestContext;
use Beehexa\McpServer\Model\Config;

/**
 * Customer personal data goes out only when the store switch is on AND the calling token may see it.
 * No token in context (should not happen on the endpoint) = no personal data.
 */
class PiiPolicy
{
    public function __construct(
        private readonly Config $config,
        private readonly RequestContext $requestContext
    ) {
    }

    public function isExposed(): bool
    {
        return $this->config->isPiiExposed() && ($this->requestContext->getToken()?->allowPii ?? false);
    }
}
