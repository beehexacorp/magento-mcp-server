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
    /** @var bool whether personal data went into a response of this request */
    private bool $returned = false;

    public function __construct(
        private readonly Config $config,
        private readonly RequestContext $requestContext
    ) {
    }

    public function isExposed(): bool
    {
        return $this->config->isPiiExposed() && ($this->requestContext->getToken()?->allowPii ?? false);
    }

    /** Called by mappers when they put personal data into a response (recorded in the audit log). */
    public function markReturned(): void
    {
        $this->returned = true;
    }

    public function wasReturned(): bool
    {
        return $this->returned;
    }
}
